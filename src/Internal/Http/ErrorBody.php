<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\Json;

/**
 * The body of an error response read as JSON: its fields when it is an object, and nothing when it is not.
 *
 * It is parsed once for a response, which keeps it, and never fails.
 *
 * @internal
 */
final readonly class ErrorBody
{
    /**
     * @param null|array<array-key, mixed> $fields the object's fields, or null when the body isn't a JSON object
     */
    private function __construct(private ?array $fields) {}

    /**
     * Read a body: an empty, undecodable or non-object body gives no fields.
     *
     * @param null|string $unsupportedEncoding the `Content-Encoding` the body arrived in when the SDK can't decode it
     */
    public static function parse(string $body, ?string $unsupportedEncoding): self
    {
        try {
            $decoded = Json::parse($body, $unsupportedEncoding);
        } catch (DecodeFailure) {
            return new self(null);
        }

        return new self(Json::isObject($decoded) ? $decoded : null);
    }

    /**
     * Whether the body is a JSON object.
     */
    public function isObject(): bool
    {
        return $this->fields !== null;
    }

    /**
     * The API's `status` of an error: its type, when the body is an object with a string status.
     */
    public function type(): ?string
    {
        $status = $this->value('status');

        return \is_string($status) ? $status : null;
    }

    /**
     * Whether the body's `status` is a number, as the HTTP-style bodies of Cloudflare's errors have.
     */
    public function hasNumericStatus(): bool
    {
        return \is_int($this->value('status'));
    }

    /**
     * A field of the body as it was decoded, or null when the field or the object is missing.
     */
    public function value(string $name): mixed
    {
        return $this->fields[$name] ?? null;
    }

    /**
     * A field of the body when it is a string, and null otherwise.
     */
    public function string(string $name): ?string
    {
        $value = $this->value($name);

        return \is_string($value) ? $value : null;
    }

    /**
     * A field of the body as text when it is a string, number or boolean, and null otherwise.
     */
    public function scalarText(string $name): ?string
    {
        $value = $this->value($name);

        return \is_scalar($value) ? (string) $value : null;
    }
}
