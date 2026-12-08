<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;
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
     * @throws AlsoAskedException
     */
    public function account(Completed $done): Account
    {
        try {
            return Decoder::account(Decoder::json($done->response->body, $done->response->unsupportedEncoding), $done->meta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($done, $done->meta, $failure);
        }
    }

    /**
     * @throws AlsoAskedException
     */
    public function page(Completed $done): SearchPage
    {
        try {
            return Decoder::page(Decoder::json($done->response->body, $done->response->unsupportedEncoding), $done->meta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($done, $done->meta, $failure);
        }
    }

    /**
     * @throws AlsoAskedException
     */
    public function search(Completed $done): Search
    {
        try {
            return Decoder::search(Decoder::json($done->response->body, $done->response->unsupportedEncoding), $done->meta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($done, $done->meta, $failure);
        }
    }

    /**
     * The search a `POST /search` answered with, whose metadata carries the key and whether the API replayed it.
     *
     * @throws AlsoAskedException
     */
    public function started(Completed $done, SearchState $state): Search
    {
        $key = $state->idempotencyKey;
        $replayed = $done->response->header('Idempotent-Replayed') === 'true';
        $meta = $done->meta;
        $searchMeta = new ResponseMeta($meta->requestId, $meta->rayId, $meta->credits, $meta->rateLimit, $key, $replayed);

        try {
            return Decoder::search(Decoder::json($done->response->body, $done->response->unsupportedEncoding), $searchMeta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($done, $meta, $failure, $key, $state->ambiguousKey());
        }
    }

    private function unexpected(
        Completed $done,
        ResponseMeta $meta,
        \Throwable $cause,
        ?string $key = null,
        ?string $resendKey = null,
    ): AlsoAskedException {
        $response = $done->response;

        return $this->errors->unexpectedFrom(
            Messages::decodeFailure($response->status, $done->identity, $resendKey, $response->unsupportedEncoding),
            $response,
            $done->identity,
            $meta,
            $done->attempts,
            $key,
            cause: $cause,
        );
    }
}
