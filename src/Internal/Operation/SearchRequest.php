<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\SearchInputs;
use AlsoAsked\Api\SearchOptions;

/**
 * The arguments of one performSearch() or startSearch() call, checked: constructing it is validating it.
 *
 * It holds the terms, the options without their idempotency key and the key the call sends, either the caller's or one
 * the key seam made.
 *
 * @internal
 */
final readonly class SearchRequest
{
    /**
     * @param list<string> $terms the terms, in order
     * @param null|SearchOptions $options the options of the call without the idempotency key, which the exception
     *                                    carries on its own
     * @param string $key the idempotency key of the call
     */
    private function __construct(public array $terms, public ?SearchOptions $options, public string $key) {}

    /**
     * Check the arguments of a call, in the order of the contract's "Requests" section, and make the call's key.
     *
     * @param array<array-key, mixed>|string $terms
     *
     * @throws InvalidArgumentException
     */
    public static function create(array|string $terms, ?SearchOptions $options, Seams $seams): self
    {
        $values = self::terms($terms);
        $key = Arguments::idempotencyKey($options->idempotencyKey ?? $seams->newKey());
        self::checkCoordinates($options?->coordinates);
        self::checkText($options);

        return new self($values, self::withoutKey($options), $key);
    }

    /**
     * How many terms the call searches.
     */
    public function termCount(): int
    {
        return \count($this->terms);
    }

    /**
     * What the call sent, for the exception that asks for the safe resend.
     */
    public function inputs(): SearchInputs
    {
        return new SearchInputs($this->terms, $this->options);
    }

    /**
     * The JSON body of `POST /search`, which leaves out every option the caller didn't set.
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        $options = $this->options;
        if ($options === null) {
            return ['terms' => $this->terms];
        }
        $fields = [
            'language' => $options->language instanceof \BackedEnum ? $options->language->value : $options->language,
            'region' => $options->region instanceof \BackedEnum ? $options->region->value : $options->region,
            'depth' => $options->depth,
            'fresh' => $options->fresh,
            'notify_webhooks' => $options->notifyWebhooks,
            'latitude' => $options->coordinates?->latitude,
            'longitude' => $options->coordinates?->longitude,
        ];

        return ['terms' => $this->terms] + \array_filter($fields, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The terms of a call as a list of valid UTF-8 strings.
     *
     * @param array<array-key, mixed>|string $terms
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private static function terms(array|string $terms): array
    {
        $values = \is_string($terms) ? [$terms] : $terms;
        if ($values === [] || !\array_is_list($values)) {
            throw new InvalidArgumentException('terms must be a non-empty list of strings.', 'terms');
        }
        $strings = [];
        foreach ($values as $term) {
            if (!\is_string($term)) {
                throw new InvalidArgumentException('terms must be a non-empty list of strings.', 'terms');
            }
            if (\preg_match('//u', $term) !== 1) {
                throw new InvalidArgumentException('terms must be valid UTF-8 text.', 'terms');
            }
            $strings[] = $term;
        }

        return $strings;
    }

    /**
     * Refuse coordinates that aren't two finite numbers.
     *
     * @throws InvalidArgumentException
     */
    private static function checkCoordinates(?Coordinates $coordinates): void
    {
        if ($coordinates !== null && (!\is_finite($coordinates->latitude) || !\is_finite($coordinates->longitude))) {
            throw new InvalidArgumentException('coordinates must hold two finite numbers.', 'coordinates');
        }
    }

    /**
     * Refuse a language or region given as text that isn't valid UTF-8.
     *
     * @throws InvalidArgumentException
     */
    private static function checkText(?SearchOptions $options): void
    {
        foreach (['language' => $options?->language, 'region' => $options?->region] as $name => $value) {
            if (\is_string($value) && \preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException("{$name} must be valid UTF-8 text.", $name);
            }
        }
    }

    /**
     * The options without their idempotency key.
     */
    private static function withoutKey(?SearchOptions $options): ?SearchOptions
    {
        return $options === null ? null : new SearchOptions(
            $options->language,
            $options->region,
            $options->depth,
            $options->fresh,
            $options->notifyWebhooks,
            $options->coordinates,
        );
    }
}
