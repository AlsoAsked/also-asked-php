<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Enum\Language;
use AlsoAsked\Api\Enum\Region;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\Model\SearchPage;
use AlsoAsked\Api\SearchOptions;

/**
 * The client steps that don't touch the network: building bodies and reading responses into models.
 *
 * @internal
 */
final class SearchFlow
{
    public function __construct(private readonly ErrorFactory $errors) {}

    /**
     * The `POST /search` body for the terms and options.
     *
     * @param list<string> $terms
     *
     * @return array<string, mixed>
     */
    public static function body(array $terms, ?SearchOptions $options): array
    {
        $body = ['terms' => $terms];
        if ($options === null) {
            return $body;
        }
        if ($options->language !== null) {
            $body['language'] = $options->language instanceof Language ? $options->language->value : $options->language;
        }
        if ($options->region !== null) {
            $body['region'] = $options->region instanceof Region ? $options->region->value : $options->region;
        }
        if ($options->depth !== null) {
            $body['depth'] = $options->depth;
        }
        if ($options->fresh !== null) {
            $body['fresh'] = $options->fresh;
        }
        if ($options->notifyWebhooks !== null) {
            $body['notify_webhooks'] = $options->notifyWebhooks;
        }
        if ($options->coordinates !== null) {
            $body['latitude'] = $options->coordinates->latitude;
            $body['longitude'] = $options->coordinates->longitude;
        }

        return $body;
    }

    /**
     * Decode a successful `getAccount` or `listSearches` body, turning a malformed 2xx into an UnexpectedResponseException.
     *
     * @throws AlsoAskedException
     */
    public function account(Response $response, ResponseMeta $meta, Call $call): Account
    {
        try {
            return Decoder::account(Decoder::json($response->body, $response->unsupportedEncoding), $meta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($response, $meta, $call->method, $call->path, $failure);
        }
    }

    /**
     * @throws AlsoAskedException
     */
    public function page(Response $response, ResponseMeta $meta, Call $call): SearchPage
    {
        try {
            return Decoder::page(Decoder::json($response->body, $response->unsupportedEncoding), $meta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($response, $meta, $call->method, $call->path, $failure);
        }
    }

    /**
     * @throws AlsoAskedException
     */
    public function search(Response $response, ResponseMeta $meta, Call $call): Search
    {
        try {
            return Decoder::search(Decoder::json($response->body, $response->unsupportedEncoding), $meta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($response, $meta, $call->method, $call->path, $failure);
        }
    }

    /**
     * Read the response of `POST /search` and update the search state.
     *
     * @return array{0: Search, 1: bool} the search, and whether the call is finished so that no wait follows
     *
     * @throws AlsoAskedException
     */
    public function started(Response $response, ResponseMeta $meta, SearchState $state, string $key, bool $wait): array
    {
        $replayed = $response->header('Idempotent-Replayed') === 'true';
        $searchMeta = new ResponseMeta($meta->requestId, $meta->rayId, $meta->credits, $meta->rateLimit, $key, $replayed);

        try {
            $search = Decoder::search(Decoder::json($response->body, $response->unsupportedEncoding), $searchMeta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($response, $meta, 'POST', '/search', $failure, $key, $state->ambiguous ? $key : null);
        }
        if ($search->isDeleted()) {
            if (!$wait) {
                return [$search, true];
            }

            throw $this->errors->deleted(
                $search->id,
                $key,
                $this->identity($response, 'POST', '/search'),
                $meta,
                false,
                $response->attempts,
            );
        }
        $state->searchId = $search->id;
        $state->lastSearch = $search;
        $state->replayed = $replayed;

        return [$search, !$wait || $search->isComplete()];
    }

    /**
     * Read a poll's response and update the search state.
     *
     * @return null|Search the complete search, or null while it is still running
     *
     * @throws AlsoAskedException
     */
    public function polled(Response $response, ResponseMeta $meta, SearchState $state, string $searchId): ?Search
    {
        $path = "/search/{$searchId}";

        try {
            $search = Decoder::search(Decoder::json($response->body, $response->unsupportedEncoding), $meta);
        } catch (DecodeFailure $failure) {
            throw $this->unexpected($response, $meta, 'GET', $path, $failure);
        }
        $state->lastSearch = $search;
        $state->lastMeta = $meta;
        $key = $state->idempotencyKey === '' ? null : $state->idempotencyKey;
        if ($search->isDeleted()) {
            throw $this->errors->deleted($search->id, $key, $this->identity($response, 'GET', $path), $meta, true, $response->attempts);
        }
        if (!$search->isComplete()) {
            return null;
        }
        $completeMeta = $meta;
        if ($key !== null) {
            $completeMeta = new ResponseMeta(
                $meta->requestId,
                $meta->rayId,
                $meta->credits,
                $meta->rateLimit,
                $key,
                $response->header('Idempotent-Replayed') === 'true' || $state->replayed,
            );
        }

        return $search->withMeta($completeMeta);
    }

    public function identity(Response $response, string $method, string $path): RequestIdentity
    {
        return new RequestIdentity($response->requestIds, $response->rayIds, $method, $path, $response->arrivedAt);
    }

    private function unexpected(
        Response $response,
        ResponseMeta $meta,
        string $method,
        string $path,
        \Throwable $cause,
        ?string $key = null,
        ?string $resendKey = null,
    ): AlsoAskedException {
        $identity = $this->identity($response, $method, $path);

        return $this->errors->unexpectedFrom(
            Messages::decodeFailure($response->status, $identity, $resendKey, $response->unsupportedEncoding),
            $response,
            $identity,
            $meta,
            $response->attempts,
            $key,
            cause: $cause,
        );
    }
}
