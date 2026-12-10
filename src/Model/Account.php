<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

use AlsoAsked\Api\Enum\PlanTypeValue;
use AlsoAsked\Api\Internal\ExcludesMeta;

/**
 * The account the API key belongs to, as getAccount() returns it.
 *
 * Its debug form leaves out `email` and `name`, and its serialised and JSON forms leave out `meta`. The JSON form is
 * the public properties under their own camelCase names, as `json_encode()` writes them.
 */
final readonly class Account implements \JsonSerializable
{
    use ExcludesMeta;

    /**
     * @internal
     */
    public function __construct(
        /** The account ID. */
        public string $id,
        /** The account holder's name. */
        public string $name,
        /** The account's email address. */
        public string $email,
        /** The account's plan; for a team member, the team owner's plan. */
        public PlanTypeValue $planType,
        /** The spendable total: planCredits plus payAsYouGoCredits. On the sandbox, the sandbox credits. */
        public int $credits,
        /** The credits that come with the plan, used first. The wire name is `web_credits`. */
        public int $planCredits,
        /** The credits you bought, which don't expire. The wire name is `api_credits`; 0 on the sandbox. */
        public int $payAsYouGoCredits,
        /** When the plan credits (on the sandbox, the sandbox credits) renew next. */
        public \DateTimeImmutable $creditsResetAt,
        /** When the account was registered. */
        public \DateTimeImmutable $registeredAt,
        /** The response metadata of the call. */
        public ResponseMeta $meta,
    ) {}

    /**
     * The debug form, without `email` and `name`.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'planType' => $this->planType,
            'credits' => $this->credits,
            'planCredits' => $this->planCredits,
            'payAsYouGoCredits' => $this->payAsYouGoCredits,
            'creditsResetAt' => $this->creditsResetAt,
            'registeredAt' => $this->registeredAt,
            'meta' => $this->meta,
        ];
    }
}
