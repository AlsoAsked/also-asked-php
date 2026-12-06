<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

/**
 * Why Webhooks::verify() rejected a webhook request.
 */
enum WebhookVerificationReason: string
{
    /** The timestamp or signature header is missing. */
    case MissingHeader = 'missing_header';

    /** The timestamp header isn't 1 to 12 ASCII digits. */
    case InvalidTimestamp = 'invalid_timestamp';

    /** The signature header isn't 96 hexadecimal characters. */
    case InvalidSignatureFormat = 'invalid_signature_format';

    /** The signature doesn't match the body; most often the body was parsed and re-serialised before verifying. */
    case SignatureMismatch = 'signature_mismatch';

    /** The signature is valid but the timestamp is more than 300 seconds from now. */
    case TimestampOutsideTolerance = 'timestamp_outside_tolerance';
}
