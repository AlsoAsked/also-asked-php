<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\Model\Query;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Result;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\Model\SearchPage;
use AlsoAsked\Api\Model\SearchSummary;
use AlsoAsked\Api\Model\WebhookEvent;
use AlsoAsked\Api\SearchInputs;

/**
 * Turns what a call returned into the normalised dump scenarios compare against (CONTRACT.md, "Normalised values").
 */
final class Normaliser
{
    private function __construct() {}

    public static function rfc3339(\DateTimeInterface $moment): string
    {
        $utc = \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'));
        $text = $utc->format('Y-m-d\TH:i:s');
        // Times compare to the millisecond, without trailing zeros (CONTRACT.md, "Runners").
        $milli = \intdiv((int) $utc->format('u'), 1000);
        if ($milli !== 0) {
            $text .= '.'.\rtrim(\sprintf('%03d', $milli), '0');
        }

        return $text.'Z';
    }

    public static function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Coordinates => ['latitude' => $value->latitude, 'longitude' => $value->longitude],
            $value instanceof Search => [
                ...self::searchFields($value),
                'queries' => \array_map(self::value(...), $value->queries),
                'isComplete' => $value->isComplete(),
                'isDeleted' => $value->isDeleted(),
                'resultsDepthFirst' => self::positions($value->resultsDepthFirst()),
            ],
            $value instanceof SearchSummary => [
                ...self::searchFields($value),
                'terms' => $value->terms,
                'isDeleted' => $value->isDeleted(),
            ],
            $value instanceof SearchPage => [
                'results' => \array_map(self::value(...), $value->results),
                'total' => $value->total,
                'page' => $value->page,
            ],
            $value instanceof Account => [
                'id' => $value->id,
                'name' => $value->name,
                'email' => $value->email,
                'planType' => $value->planType->value,
                'credits' => $value->credits,
                'planCredits' => $value->planCredits,
                'payAsYouGoCredits' => $value->payAsYouGoCredits,
                'creditsResetAt' => self::rfc3339($value->creditsResetAt),
                'registeredAt' => self::rfc3339($value->registeredAt),
            ],
            $value instanceof Query => [
                'term' => $value->term,
                'status' => $value->status->value,
                'languageFallback' => $value->languageFallback,
                'regionFallback' => $value->regionFallback,
                'results' => \array_map(self::value(...), $value->results),
                'isSuccess' => $value->isSuccess(),
                'resultsDepthFirst' => self::positions($value->resultsDepthFirst()),
            ],
            $value instanceof Result => [
                'question' => $value->question,
                'position' => $value->position,
                'answerExcerpt' => $value->answerExcerpt,
                'answerHref' => $value->answerHref,
                'answerPageTitle' => $value->answerPageTitle,
                'aiOverview' => $value->aiOverview,
                'aiOverviewHrefs' => $value->aiOverviewHrefs,
                'aiOverviewPageTitles' => $value->aiOverviewPageTitles,
                'results' => \array_map(self::value(...), $value->results),
                'resultsDepthFirst' => self::positions($value->resultsDepthFirst()),
            ],
            $value instanceof ResponseMeta => [
                'requestId' => $value->requestId,
                'rayId' => $value->rayId,
                'credits' => $value->credits,
                'rateLimit' => $value->rateLimit === null ? null : [
                    'limit' => $value->rateLimit->limit,
                    'remaining' => $value->rateLimit->remaining,
                    'resetAt' => self::rfc3339($value->rateLimit->resetAt),
                ],
                'idempotencyKey' => $value->idempotencyKey,
                'replayed' => $value->replayed,
            ],
            $value instanceof WebhookEvent => [
                'eventId' => $value->eventId,
                'format' => $value->format->value,
                'type' => $value->type?->value,
                'environment' => $value->environment?->value,
                'search' => self::value($value->search),
            ],
            \is_array($value) => \array_map(self::value(...), $value),
            default => $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function error(\Throwable $error): array
    {
        if (!$error instanceof AlsoAskedException) {
            return ['class' => $error::class, 'message' => $error->getMessage()];
        }
        $short = \substr($error::class, (int) \strrpos($error::class, '\\') + 1);
        $class = \preg_replace('/Exception$/', 'Error', $short);
        $out = [
            'class' => $class,
            'message' => $error->getMessage(),
            'retryable' => $error->retryable,
            'requestId' => $error->requestId,
            'rayId' => $error->rayId,
            'credits' => $error->credits,
            'rateLimit' => self::value(new ResponseMeta(null, null, null, $error->rateLimit))['rateLimit'],
            'retryAfter' => $error->retryAfter,
            'searchId' => $error->searchId,
        ];
        foreach (['type', 'statusCode', 'requestIds', 'rayIds', 'attempts', 'idempotencyKey', 'contentType', 'bodyExcerpt', 'fieldErrors', 'page', 'searchInputs', 'firstSentAt', 'retryBefore', 'lastSearch', 'reason', 'allow', 'location', 'argument', 'maxBodyBytes'] as $name) {
            if (!\property_exists($error, $name)) {
                continue;
            }
            $value = (new \ReflectionProperty($error, $name))->getValue($error);
            $out[$name] = match (true) {
                $name === 'fieldErrors' && \is_array($value) => \array_map(
                    static fn (mixed $item): array => ['field' => $item->field, 'message' => $item->message],
                    $value,
                ),
                $value instanceof SearchInputs => [
                    'terms' => $value->terms,
                    'language' => $value->options?->language instanceof \BackedEnum ? $value->options->language->value : $value->options?->language,
                    'region' => $value->options?->region instanceof \BackedEnum ? $value->options->region->value : $value->options?->region,
                    'depth' => $value->options?->depth,
                    'fresh' => $value->options?->fresh,
                    'notifyWebhooks' => $value->options?->notifyWebhooks,
                    'coordinates' => self::value($value->options?->coordinates),
                ],
                $value instanceof \DateTimeInterface => self::rfc3339($value),
                $value instanceof \BackedEnum => $value->value,
                default => self::value($value),
            };
        }
        if ($class === 'IdempotencyKeyMismatchError') {
            $out['fieldErrors'] ??= [];
        }

        return $out;
    }

    public static function match(mixed $actual, mixed $expected): bool
    {
        if ($expected === '$any') {
            return true;
        }
        if ($expected === '$absent') {
            return $actual === null;
        }
        if ($expected === '$uuid4') {
            return \is_string($actual) && \preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $actual) === 1;
        }
        if ($expected instanceof \stdClass) {
            return \is_array($actual) && !\array_is_list($actual);
        }
        if ($expected instanceof BigNumber) {
            $number = (float) $expected->text;

            return \is_finite($number)
                && (\is_int($actual) || \is_float($actual))
                && (float) $actual === $number;
        }
        if (\is_array($expected)) {
            if (!\is_array($actual)) {
                return false;
            }
            if (\array_is_list($expected)) {
                if (!\array_is_list($actual) || \count($actual) !== \count($expected)) {
                    return false;
                }
                foreach ($expected as $index => $item) {
                    if (!self::match($actual[$index], $item)) {
                        return false;
                    }
                }

                return true;
            }
            foreach ($expected as $key => $item) {
                if (!\array_key_exists($key, $actual)) {
                    if ($item !== '$absent') {
                        return false;
                    }

                    continue;
                }
                if (!self::match($actual[$key], $item)) {
                    return false;
                }
            }

            return true;
        }
        if (\is_bool($expected)) {
            return $actual === $expected;
        }
        if (\is_int($expected) || \is_float($expected)) {
            return (\is_int($actual) || \is_float($actual)) && (float) $actual === (float) $expected;
        }

        return $actual === $expected;
    }

    /**
     * @return list<string>
     */
    public static function missing(mixed $actual, mixed $expected, string $path = 'value'): array
    {
        if (\is_array($expected) && \is_array($actual) && \array_key_exists('meta', $actual)) {
            unset($actual['meta']);
        }
        if (self::match($actual, $expected)) {
            return [];
        }
        $out = [];
        if ($expected instanceof \stdClass) {
            return ["{$path} ".\json_encode($actual).' != {}'];
        }
        if (\is_array($expected) && \is_array($actual) && !\array_is_list($expected)) {
            foreach ($expected as $key => $item) {
                if (!\array_key_exists($key, $actual)) {
                    if ($item !== '$absent') {
                        $out[] = "{$path}.{$key} missing";
                    }
                } else {
                    $out = [...$out, ...self::missing($actual[$key], $item, "{$path}.{$key}")];
                }
            }
        } elseif (\is_array($expected) && \is_array($actual)) {
            if (\count($actual) !== \count($expected)) {
                $out[] = "{$path} length ".\count($actual).' != '.\count($expected);
            }
            foreach ($expected as $index => $item) {
                $out = [...$out, ...self::missing($actual[$index] ?? null, $item, "{$path}[{$index}]")];
            }
        } else {
            $out[] = "{$path}: ".\json_encode($actual).' != '.\json_encode($expected);
        }

        return $out;
    }

    /**
     * Compare two decoded JSON values; numbers match by value.
     */
    public static function sameJson(mixed $actual, mixed $expected): bool
    {
        if (\is_array($expected) && \is_array($actual)) {
            if (\count($actual) !== \count($expected)) {
                return false;
            }
            foreach ($expected as $key => $item) {
                if (!\array_key_exists($key, $actual) || !self::sameJson($actual[$key], $item)) {
                    return false;
                }
            }

            return true;
        }
        if ((\is_int($expected) || \is_float($expected)) && (\is_int($actual) || \is_float($actual))) {
            return (float) $expected === (float) $actual;
        }

        return $actual === $expected;
    }

    /**
     * @return array<string, mixed>
     */
    private static function searchFields(Search|SearchSummary $value): array
    {
        return [
            'id' => $value->id,
            'language' => $value->language?->value,
            'region' => $value->region?->value,
            'coordinates' => self::value($value->coordinates),
            'status' => $value->status?->value,
            'deleted' => $value->deleted,
            'depth' => $value->depth,
            'cached' => $value->cached,
            'createdAt' => self::rfc3339($value->createdAt),
            'updatedAt' => self::rfc3339($value->updatedAt),
            'cachedAt' => $value->cachedAt === null ? null : self::rfc3339($value->cachedAt),
        ];
    }

    /**
     * @param iterable<int, Result> $results
     *
     * @return list<list<int>>
     */
    private static function positions(iterable $results): array
    {
        $out = [];
        foreach ($results as $result) {
            $out[] = $result->position;
        }

        return $out;
    }
}
