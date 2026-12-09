<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Enum\Language;
use AlsoAsked\Api\Enum\Region;
use AlsoAsked\Api\SearchOptions;

/**
 * The `POST /search` body for a set of terms and options.
 *
 * @internal
 */
final class SearchBody
{
    private function __construct() {}

    /**
     * @param list<string> $terms
     *
     * @return array<string, mixed>
     */
    public static function from(array $terms, ?SearchOptions $options): array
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
}
