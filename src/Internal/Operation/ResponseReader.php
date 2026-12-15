<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Internal\Decode\AccountHydrator;
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\Json;
use AlsoAsked\Api\Internal\Decode\SearchHydrator;
use AlsoAsked\Api\Internal\Decode\SearchPageHydrator;
use AlsoAsked\Api\Internal\Error\ErrorFactory;
use AlsoAsked\Api\Internal\Http\MetaCopy;
use AlsoAsked\Api\Internal\Retry\Completed;
use AlsoAsked\Api\Internal\Retry\SearchLedger;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\Model\SearchPage;

/**
 * Reads the body of a completed call into a model, turning a malformed 2xx into an UnexpectedResponseException.
 *
 * It changes no state: the search lifecycle decides what a decoded search means for its call.
 *
 * @internal
 */
final readonly class ResponseReader
{
    public function __construct(private ErrorFactory $errors) {}

    /**
     * The account of a call that read it.
     *
     * @throws AlsoAskedException
     */
    public function account(Completed $done): Account
    {
        return $this->decode($done, static fn (mixed $wire): Account => AccountHydrator::hydrate($wire, $done->meta));
    }

    /**
     * The page of the history of a call that read it.
     *
     * @throws AlsoAskedException
     */
    public function page(Completed $done): SearchPage
    {
        return $this->decode(
            $done,
            static fn (mixed $wire): SearchPage => SearchPageHydrator::hydrate($wire, $done->meta),
        );
    }

    /**
     * The search of a call that read it.
     *
     * @param null|string $searchId the search the call polled, which a body that doesn't decode leaves in the error
     *
     * @throws AlsoAskedException
     */
    public function search(Completed $done, ?string $searchId = null): Search
    {
        return $this->decode(
            $done,
            static fn (mixed $wire): Search => SearchHydrator::hydrate($wire, $done->meta),
            $done->meta->idempotencyKey,
            searchId: $searchId,
        );
    }

    /**
     * The search a `POST /search` answered with, whose metadata carries the key and whether the API replayed it.
     *
     * @throws AlsoAskedException
     */
    public function started(Completed $done, string $key, SearchLedger $ledger): Search
    {
        $replayed = \strcasecmp(\trim($done->response->header('Idempotent-Replayed') ?? '', " \t"), 'true') === 0;
        $meta = MetaCopy::withKey($done->meta, $key, $replayed);

        return $this->decode(
            $done,
            static fn (mixed $wire): Search => SearchHydrator::hydrate($wire, $meta),
            $key,
            $ledger->ambiguous() ? $key : null,
        );
    }

    /**
     * The result of hydrating a call's body, or the error of a body that doesn't decode.
     *
     * @template T
     *
     * @param \Closure(mixed): T $hydrate builds the model from the decoded JSON
     * @param null|string $key the idempotency key the error carries
     * @param null|string $resendKey the key of a search that may exist, which the error asks the caller to resend with
     * @param null|string $searchId the search the call is about, which the error carries
     *
     * @return T
     *
     * @throws AlsoAskedException
     */
    private function decode(
        Completed $done,
        \Closure $hydrate,
        ?string $key = null,
        ?string $resendKey = null,
        ?string $searchId = null,
    ): mixed {
        try {
            return $hydrate($done->response->json());
        } catch (DecodeFailure $failure) {
            throw $this->errors->decodeFailure(
                $done->response,
                $done->facts($key, $searchId),
                $resendKey,
                $failure,
            );
        }
    }
}
