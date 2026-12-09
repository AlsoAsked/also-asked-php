<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

use AlsoAsked\Api\Enum\PlanTypeValue;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * Builds an Account from the body of `GET /account`; unknown fields are ignored and a missing one is empty.
 *
 * @internal
 */
final class AccountHydrator
{
    private function __construct() {}

    /**
     * The account of a decoded body.
     *
     * @throws DecodeFailure when the body isn't an object or has no ID
     */
    public static function hydrate(mixed $wire, ResponseMeta $meta): Account
    {
        $data = Json::object($wire, 'body is not a JSON object');
        $id = $data['id'] ?? null;
        if (!\is_string($id)) {
            throw new DecodeFailure('response has no account id');
        }

        return new Account(
            $id,
            Coerce::text($data['name'] ?? null),
            Coerce::text($data['email'] ?? null),
            new PlanTypeValue(Coerce::text($data['plan_type'] ?? null)),
            Coerce::int($data['credits'] ?? null),
            Coerce::int($data['web_credits'] ?? null),
            Coerce::int($data['api_credits'] ?? null),
            Coerce::dateOrEpoch($data['credits_reset_at'] ?? null),
            Coerce::dateOrEpoch($data['registered_at'] ?? null),
            $meta,
        );
    }
}
