<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\Language;
use AlsoAsked\Api\Enum\WebhookVerificationReason;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ApiConnectionException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Exception\ValidationException;
use AlsoAsked\Api\Exception\WebhookBodyTooLargeException;
use AlsoAsked\Api\Exception\WebhookVerificationException;
use AlsoAsked\Api\Internal\Error\ErrorContext;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\Model\FieldError;
use AlsoAsked\Api\Model\RateLimit;
use AlsoAsked\Api\SearchInputs;
use AlsoAsked\Api\SearchOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The exceptions' serialised form keeps every error field and drops the previous exception and the trace.
 *
 * @internal
 */
#[CoversClass(AlsoAskedException::class)]
#[CoversClass(WebhookBodyTooLargeException::class)]
final class ExceptionSerializationTest extends TestCase
{
    private const string SECRET = 'aa-sandbox-secret-in-the-transport-exception';

    public function testSearchOutcomeUnknownKeepsItsFieldsAndDropsThePreviousException(): void
    {
        $original = new SearchOutcomeUnknownException(
            'The search outcome is unknown.',
            'key-1',
            new SearchInputs(
                ['how to make cold brew', 'cold brew ratio'],
                new SearchOptions(language: Language::En, depth: 3, coordinates: new Coordinates(51.5, -0.12)),
            ),
            new \DateTimeImmutable('2026-12-07T10:00:00Z'),
            new ErrorContext(
                requestId: 'req-2',
                rayId: 'ray-2',
                credits: 41,
                rateLimit: new RateLimit(200, 199, new \DateTimeImmutable('2026-12-07T10:05:00Z')),
                retryAfter: 1.5,
                requestIds: ['req-1', 'req-2'],
                rayIds: ['ray-1', 'ray-2'],
                attempts: 2,
                idempotencyKey: 'key-1',
            ),
            new \RuntimeException(self::SECRET),
        );

        $serialised = \serialize($original);
        self::assertStringNotContainsString(self::SECRET, $serialised);

        $restored = \unserialize($serialised);
        self::assertInstanceOf(SearchOutcomeUnknownException::class, $restored);
        self::assertSame($original->getMessage(), $restored->getMessage());
        self::assertSame($original->getCode(), $restored->getCode());
        self::assertSame($original->getFile(), $restored->getFile());
        self::assertSame($original->getLine(), $restored->getLine());
        self::assertNull($restored->getPrevious());
        self::assertSame([], $restored->getTrace());
        self::assertSame('key-1', $restored->idempotencyKey);
        self::assertSame(['how to make cold brew', 'cold brew ratio'], $restored->searchInputs->terms);
        self::assertSame(Language::En, $restored->searchInputs->options?->language);
        self::assertSame(3, $restored->searchInputs->options->depth);
        self::assertSame(51.5, $restored->searchInputs->options->coordinates?->latitude);
        self::assertSame(-0.12, $restored->searchInputs->options->coordinates->longitude);
        self::assertSame('2026-12-07T10:00:00+00:00', $restored->firstSentAt->format(DATE_ATOM));
        self::assertSame('2026-12-08T10:00:00+00:00', $restored->retryBefore->format(DATE_ATOM));
        self::assertSame(2, $restored->attempts);
        self::assertSame(['req-1', 'req-2'], $restored->requestIds);
        self::assertSame(['ray-1', 'ray-2'], $restored->rayIds);
        self::assertFalse($restored->retryable);
        self::assertSame('req-2', $restored->requestId);
        self::assertSame('ray-2', $restored->rayId);
        self::assertSame(41, $restored->credits);
        self::assertSame(200, $restored->rateLimit?->limit);
        self::assertSame(199, $restored->rateLimit->remaining);
        self::assertSame('2026-12-07T10:05:00+00:00', $restored->rateLimit->resetAt->format(DATE_ATOM));
        self::assertSame(1.5, $restored->retryAfter);
        self::assertNull($restored->searchId);
    }

    public function testAnApiExceptionKeepsItsOwnAndInheritedFields(): void
    {
        $original = new ValidationException(
            'The request was invalid.',
            new ErrorContext(requestId: 'req-1', requestIds: ['req-1'], attempts: 1),
            [new FieldError('depth', 'The depth must be 1 to 3.'), new FieldError(null, 'Something else.')],
        );

        $restored = \unserialize(\serialize($original));

        self::assertInstanceOf(ValidationException::class, $restored);
        self::assertCount(2, $restored->fieldErrors);
        self::assertSame('depth', $restored->fieldErrors[0]->field);
        self::assertSame('The depth must be 1 to 3.', $restored->fieldErrors[0]->message);
        self::assertNull($restored->fieldErrors[1]->field);
        self::assertSame(422, $restored->statusCode);
        self::assertSame('validation', $restored->type);
        self::assertSame(['req-1'], $restored->requestIds);
        self::assertSame(1, $restored->attempts);
        self::assertNull($restored->contentType);
    }

    public function testAnEnumFieldSurvives(): void
    {
        $restored = \unserialize(\serialize(new WebhookVerificationException('Bad signature.', WebhookVerificationReason::SignatureMismatch)));

        self::assertInstanceOf(WebhookVerificationException::class, $restored);
        self::assertSame(WebhookVerificationReason::SignatureMismatch, $restored->reason);
    }

    /**
     * @throws \UnexpectedValueException the exception the test expects
     */
    public function testABadMessageIsRejected(): void
    {
        $data = (new ApiConnectionException('No response.', new ErrorContext()))->__serialize();
        $data['message'] = 5;
        $blank = (new \ReflectionClass(ApiConnectionException::class))->newInstanceWithoutConstructor();

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/no valid message, code, file or line/');
        $blank->__unserialize($data);
    }

    public function testTheBodyLimitExceptionKeepsItsCap(): void
    {
        $restored = \unserialize(\serialize(new WebhookBodyTooLargeException('The body is too large.', 2048)));

        self::assertInstanceOf(WebhookBodyTooLargeException::class, $restored);
        self::assertSame(2048, $restored->maxBodyBytes);
        self::assertFalse($restored->retryable);
    }

    /**
     * @throws \UnexpectedValueException the exception the test expects
     */
    public function testAMissingFieldIsRejected(): void
    {
        $data = (new ApiConnectionException('No response.', new ErrorContext()))->__serialize();
        unset($data['attempts']);
        $blank = (new \ReflectionClass(ApiConnectionException::class))->newInstanceWithoutConstructor();

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/has no attempts/');
        $blank->__unserialize($data);
    }
}
