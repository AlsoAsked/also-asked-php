<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\AuthenticationException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\ServerException;
use AlsoAsked\Api\Exception\UnknownEndpointException;
use AlsoAsked\Api\Exception\ValidationException;
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Error\CallFacts;
use AlsoAsked\Api\Internal\Error\Classification;
use AlsoAsked\Api\Internal\Error\ErrorClassifier;
use AlsoAsked\Api\Internal\Error\Messages;
use AlsoAsked\Api\Internal\Error\Redactor;
use AlsoAsked\Api\Internal\Error\RequestIdentity;
use AlsoAsked\Api\Internal\Error\WaitFacts;
use AlsoAsked\Api\Internal\Http\ErrorBody;
use AlsoAsked\Api\Internal\Http\Headers;
use AlsoAsked\Api\Internal\Http\MetaCopy;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Http\Status;
use AlsoAsked\Api\Model\RateLimit;
use AlsoAsked\Api\Model\ResponseMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What an error response is: its parsed body, its class and retryability, its message and the facts an error carries.
 *
 * @internal
 */
#[CoversClass(CallFacts::class)]
#[CoversClass(ErrorBody::class)]
#[CoversClass(ErrorClassifier::class)]
#[CoversClass(Headers::class)]
#[CoversClass(Messages::class)]
#[CoversClass(MetaCopy::class)]
#[CoversClass(RequestIdentity::class)]
#[CoversClass(Redactor::class)]
#[CoversClass(Response::class)]
#[CoversClass(Status::class)]
#[CoversClass(WaitFacts::class)]
final class ErrorClassificationTest extends TestCase
{
    public function testAnErrorBodyIsParsedOnceAndNeverFails(): void
    {
        $response = new Response(400, [], '{"status":"invalid_body","message":"bad","n":1.5,"ok":true,"list":[1]}');
        $body = $response->errorBody();

        self::assertSame($body, $response->errorBody());
        self::assertTrue($body->isObject());
        self::assertSame('invalid_body', $body->type());
        self::assertSame('bad', $body->string('message'));
        self::assertNull($body->string('n'));
        self::assertSame('1.5', $body->scalarText('n'));
        self::assertSame('1', $body->scalarText('ok'));
        self::assertNull($body->scalarText('list'));
        self::assertFalse($body->hasNumericStatus());
        self::assertFalse((new Response(502, [], '<html>'))->errorBody()->isObject());
        self::assertFalse((new Response(502, [], '[1]'))->errorBody()->isObject());
        self::assertNull((new Response(502, [], '{"status":502}'))->errorBody()->type());
        self::assertTrue((new Response(502, [], '{"status":502}'))->errorBody()->hasNumericStatus());
        self::assertFalse((new Response(502, [], '{}', 0.0, 'br'))->errorBody()->isObject());
    }

    public function testTheTypeOfAnErrorBodyPicksItsClassAndItsRetryability(): void
    {
        $classify = static fn (int $status, string $body, ?string $allow = null) => ErrorClassifier::classify($status, (new Response($status, [], $body))->errorBody(), $allow);

        self::assertSame(AuthenticationException::class, $classify(401, '{"status":"invalid_api_key"}')->class);
        self::assertFalse($classify(401, '{"status":"invalid_api_key"}')->retryable);
        self::assertSame(ServerException::class, $classify(500, '{"status":"internal_server"}')->class);
        self::assertTrue($classify(400, '{"status":"rate_limit_exceeded"}')->retryable);
        self::assertSame(ApiException::class, $classify(503, '{"status":"unheard_of"}')->class);
        self::assertTrue($classify(503, '{"status":"unheard_of"}')->retryable);
        self::assertFalse($classify(404, '{"status":"unheard_of"}')->retryable);
        self::assertSame('GET, POST', $classify(405, '{"status":"method_not_allowed"}', 'GET, POST')->allow);
        self::assertNull($classify(404, '{"status":"not_found"}', 'GET')->allow);
        $validation = $classify(422, '{"status":"validation","message":"m","errors":[{"field":"terms","message":"empty"}]}');
        self::assertSame(ValidationException::class, $validation->class);
        self::assertSame('terms', ($validation->fieldErrors[0] ?? self::fail('No field error'))->field);
        self::assertSame('m', $validation->message);
    }

    public function testABodyWithoutATypeIsClassifiedByItsStatus(): void
    {
        $classify = static fn (int $status) => ErrorClassifier::classify($status, (new Response($status, [], ''))->errorBody(), null);

        self::assertSame(RateLimitException::class, $classify(429)->class);
        self::assertTrue($classify(429)->retryable);
        self::assertTrue($classify(502)->retryable);
        self::assertFalse($classify(525)->retryable);
        self::assertFalse($classify(600)->retryable);
        self::assertFalse($classify(403)->retryable);
        self::assertNull($classify(403)->message);
    }

    public function testStatusesAreToldApart(): void
    {
        self::assertTrue(ErrorClassifier::provesNoSearch(400, 'invalid_body'));
        self::assertTrue(ErrorClassifier::provesNoSearch(422, 'idempotency_key_mismatch'));
        self::assertFalse(ErrorClassifier::provesNoSearch(400, 'validation'));
        self::assertFalse(ErrorClassifier::provesNoSearch(500, 'invalid_body'));
        self::assertFalse(ErrorClassifier::provesNoSearch(402, null));
        self::assertTrue(Status::isSuccess(204));
        self::assertFalse(Status::isSuccess(300));
        self::assertTrue(Status::isRedirect(302));
        self::assertFalse(Status::isRedirect(404));
        self::assertTrue(Status::isTransientServerError(500));
        self::assertTrue(Status::isTransientServerError(599));
        self::assertFalse(Status::isTransientServerError(600));
        self::assertFalse(Status::isTransientServerError(525));
        self::assertFalse(Status::isTransientServerError(526));
        self::assertFalse(Status::isTransientServerError(404));
    }

    public function testAnUntypedResponseIsWordedByWhatItIs(): void
    {
        $words = static fn (int $status, array $headers, string $body, ?float $retryAfter = null): string => Messages::untyped(new Response($status, $headers, $body), $retryAfter);
        $html = [['Content-Type', 'text/html']];

        self::assertStringContainsString("didn't send this 404", $words(404, [], ''));
        self::assertStringContainsString('blocked before it reached', $words(403, $html, ''));
        self::assertStringContainsString('(403, no content type)', $words(403, [], ''));
        self::assertStringContainsString('with an empty body', $words(502, [], ''));
        self::assertStringContainsString('with a text/html body', $words(502, $html, '<html>'));
        self::assertSame('typed', $words(400, [], '{"message":"typed"}'));
        self::assertStringContainsString("Content-Encoding 'br'", Messages::untyped(new Response(502, [], '', 0.0, 'br'), null));
        self::assertSame('Cloudflare returned error 1015 (429). Ray ID abc. Retry after 3 seconds.', $words(429, [['CF-Ray', 'abc']], '{"status":429,"error_code":1015}', 2.5));
        self::assertSame('Cloudflare returned error unknown (502). Ray ID unknown.', $words(502, [], '{"status":502,"ray_id":["x"]}'));
        self::assertSame('Cloudflare returned error unknown (502). Ray ID unknown.', $words(502, [], '{"status":502,"ray_id":""}'));
        self::assertSame('Cloudflare returned error unknown (502). Ray ID unknown.', $words(502, [], '{"status":502,"ray_id":false}'));
        self::assertSame('Cloudflare returned error unknown (502). Ray ID unknown.', $words(502, [], '{"status":502,"ray_id":"a,b"}'));
        self::assertSame('Cloudflare returned error unknown (502). Ray ID unknown.', $words(502, [], '{"status":502,"ray_id":1.5}'));
        self::assertSame('Cloudflare returned error unknown (502). Ray ID unknown.', $words(502, [], '{"status":502,"ray_id":12345}'));
        self::assertSame('Cloudflare returned error unknown (502). Ray ID r-1.', $words(502, [], '{"status":502,"ray_id":"r-1"}'));
        self::assertSame('Cloudflare returned error unknown (502). Ray ID r-1.', $words(502, [['CF-Ray', 'a,b']], '{"status":502,"ray_id":"r-1"}'));
    }

    public function testTheSentenceAboutWaitingFollowsARateLimitMessage(): void
    {
        $identity = new RequestIdentity(['r-1'], [], 'GET /account', 1.0, 1.0);
        $classification = static fn (?string $typed): Classification => new Classification(RateLimitException::class, true, null, [], $typed);
        $limited = static fn (?string $typed, ?float $retryAfter, string $body = '') => Messages::forResponse($classification($typed), new Response(429, [], $body), $retryAfter, $identity);

        self::assertSame('Slow down. Retry after 3 seconds. Request IDs: r-1.', $limited('Slow down.', 2.5));
        self::assertSame('Slow down. The response had no Retry-After; wait before retrying. Request IDs: r-1.', $limited('Slow down.', null));
        self::assertStringEndsWith('Retry after 3 seconds. Request IDs: r-1.', $limited(null, 2.5, '{"status":429}'));
        self::assertSame('No such endpoint. Request IDs: r-1.', Messages::forResponse(new Classification(UnknownEndpointException::class, false, null, [], 'No such endpoint.'), new Response(404, [], ''), null, $identity));
    }

    public function testTheMessagesOfTheSdksOwnErrors(): void
    {
        $identity = new RequestIdentity([], [], 'POST /search', null, 1_796_126_400.0);

        self::assertSame('1 attempt', Messages::attempts(1));
        self::assertSame('0 attempts', Messages::attempts(0));
        self::assertSame('2 attempts', Messages::attempts(2));
        self::assertSame('3 attempts', Messages::attempts(3));
        self::assertStringContainsString('redirected to https://x.test/; redirects', Messages::redirect('https://x.test/', $identity));
        self::assertStringContainsString('without a Location header', Messages::redirect(null, $identity));
        self::assertStringContainsString('No response; last attempt sent at 2026-12-01T12:00:00Z, POST /search.', Messages::noResponse($identity));
        self::assertStringStartsWith('The request timed out.', Messages::timeout($identity));
        self::assertStringStartsWith("The call's deadline passed", Messages::deadlineTimeout($identity, 1));
        self::assertStringEndsWith(
            'No request was sent, POST /search.',
            Messages::deadlineTimeout($identity, 0),
        );
        self::assertSame(
            'Search s-1 was created. To keep waiting for it, call waitForSearch("s-1"); '."don't perform it again.",
            Messages::searchKnown('s-1'),
        );
        self::assertStringContainsString('was deleted. Perform a new search with a new idempotencyKey.', Messages::deletedOnStart('s-1', $identity));
        self::assertStringContainsString('was deleted while waiting for it', Messages::deletedWhileWaiting('s-1', $identity));
        self::assertStringContainsString("can't decode its content encoding 'br'", Messages::decodeFailure(200, $identity, null, 'br'));
        self::assertStringContainsString('performSearch($terms, new SearchOptions(idempotencyKey: "k-1"))', Messages::decodeFailure(200, $identity, 'k-1', null));
    }

    public function testARequestIdentityNamesWhatIsKnownOfTheRequest(): void
    {
        $ids = new RequestIdentity(['a', 'b'], [], 'GET /account', 1.0, 1.0);
        $ray = new RequestIdentity([], ['r1', 'r2'], 'GET /account', 1_796_126_400.0, 1.0);
        $answered = new RequestIdentity([], [], 'GET /account', 1_796_126_400.0, 1.0);

        self::assertSame(' Request IDs: a, b.', $ids->suffix());
        self::assertSame(' No request ID; Ray ID r2, last response at 2026-12-01T12:00:00Z, GET /account.', $ray->suffix());
        self::assertSame(' No request ID; last response at 2026-12-01T12:00:00Z, GET /account.', $answered->suffix());
        self::assertSame(['x'], $ids->withRayIds(['x'])->rayIds);
    }

    public function testFactsBecomeTheContextOfAnError(): void
    {
        $identity = new RequestIdentity(['a'], ['r'], 'GET /account', null, 1.0);
        $facts = new CallFacts($identity, 2, 'k', 's-1', 3, null);
        $context = $facts->context(new ResponseMeta('req', 'ray', 7, null), 1.5);

        self::assertSame('req', $context->requestId);
        self::assertSame(7, $context->credits);
        self::assertSame(1.5, $context->retryAfter);
        self::assertSame(['a'], $context->requestIds);
        self::assertSame(2, $context->attempts);
        self::assertSame('k', $context->idempotencyKey);
        self::assertSame('s-1', $context->searchId);
        // Without a response of its own, an error carries the last request ID the call saw, or none.
        self::assertSame('a', $facts->context(null, null)->requestId);
        $unanswered = new CallFacts(new RequestIdentity([], [], 'GET /account', null, 1.0), 1, null, null, null, null);
        self::assertNull($unanswered->context(null, null)->requestId);

        $wait = new WaitFacts('k', null, null, null, null, 0);
        self::assertSame([], $wait->context('s-1')->requestIds);
        self::assertSame('s-1', $wait->context('s-1')->searchId);
        self::assertSame(['a'], (new WaitFacts('k', null, $identity, null, null, 1))->context('s-1')->requestIds);
    }

    public function testMetadataCopiesChangeOnlyTheirOwnFields(): void
    {
        $values = [
            'requestId' => 'req',
            'rayId' => 'ray-0',
            'credits' => 5,
            'rateLimit' => new RateLimit(10, 4, new \DateTimeImmutable('2030-01-01T00:00:00Z')),
            'idempotencyKey' => 'k-1',
            'replayed' => true,
        ];
        $parameters = \array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod(ResponseMeta::class, '__construct'))->getParameters(),
        );
        self::assertEqualsCanonicalizing($parameters, \array_keys($values), 'a ResponseMeta field has no value here');
        $meta = new ResponseMeta(...$values);

        self::assertSame(
            \array_replace($values, ['rayId' => 'ray-1']),
            \get_object_vars(MetaCopy::withRayId($meta, 'ray-1')),
        );
        self::assertSame(
            \array_replace($values, ['idempotencyKey' => 'k-2', 'replayed' => false]),
            \get_object_vars(MetaCopy::withKey($meta, 'k-2', false)),
        );
    }

    public function testHeadersAreFoundByNameInPairsAndInMaps(): void
    {
        self::assertSame('b', Headers::single([['A', 'a'], ['B', 'b']], 'b'));
        self::assertNull(Headers::single([['A', 'a']], 'x'));
        self::assertNull(Headers::single([['A', 'a'], ['B', 'b'], ['a', 'a']], 'A'));
        self::assertSame('v', Headers::lookup(['x-name' => [' v ', 'w']], 'X-Name'));
        self::assertSame('v', Headers::lookup([0 => 'ignored', 'X-NAME' => "\tv"], 'x-name'));
        self::assertNull(Headers::lookup(['x-name' => []], 'x-name'));
        self::assertNull(Headers::lookup(['x-name' => 5], 'x-name'));
        self::assertNull(Headers::lookup([], 'x-name'));
        self::assertTrue(Headers::isDigits('0123'));
        self::assertFalse(Headers::isDigits('12a'));
        self::assertFalse(Headers::isDigits(''));
        self::assertSame('abc', Headers::lookup(['HTTP_X_ALSOASKED_SIGNATURE' => 'abc'], 'X-AlsoAsked-Signature'));
    }

    public function testAResponseReadsItsContentTypeAndRateLimit(): void
    {
        $response = new Response(200, [['Content-Type', ''], ['X-RateLimit-Limit', '10'], ['X-RateLimit-Remaining', '9'], ['X-RateLimit-Reset', 'soon']], '');

        self::assertNull($response->contentType());
        self::assertNull($response->meta()->rateLimit);
        self::assertSame('application/json', (new Response(200, [['Content-Type', 'application/json']], ''))->contentType());
        self::assertSame(9, (new Response(200, [['X-RateLimit-Limit', '10'], ['X-RateLimit-Remaining', '9'], ['X-RateLimit-Reset', '1796126400']], ''))->meta()->rateLimit?->remaining);
        self::assertNull((new Response(200, [['X-RateLimit-Limit', '10']], ''))->meta()->rateLimit);
        self::assertNull((new Response(200, [['X-RateLimit-Limit', '10'], ['X-RateLimit-Remaining', '9'], ['X-RateLimit-Reset', '99999999999999999999999']], ''))->meta()->rateLimit);
        self::assertNull((new Response(200, [['Retry-After', 'someday']], ''))->retryAfter(0.0));
        self::assertNull((new Response(200, [['Retry-After', 'Mon, 01 Dec 2026 12:00:30 GMT']], ''))->retryAfter(1_796_126_400.0));
        self::assertNull((new Response(200, [['Retry-After', 'Tue, 31 Feb 2026 12:00:30 GMT']], ''))->retryAfter(1_796_126_400.0));
        self::assertNull((new Response(200, [['Retry-After', 'Tue, 01 Dec 2026 12:00:30 GMT']], ''))->meta()->credits);
    }

    public function testNumbersBeyondWhatEveryLanguageHoldsCountAsMissingHeaders(): void
    {
        $rate = static fn (string $limit, string $reset): Response => new Response(200, [['X-RateLimit-Limit', $limit], ['X-RateLimit-Remaining', '9'], ['X-RateLimit-Reset', $reset]], '');
        $credits = static fn (string $value): ?int => (new Response(200, [['X-AlsoAsked-Credits', $value]], ''))->meta()->credits;

        self::assertSame(9_007_199_254_740_991, $rate('9007199254740991', '1')->meta()->rateLimit?->limit);
        self::assertNull($rate('9007199254740992', '1')->meta()->rateLimit);
        self::assertSame(253_402_300_799, $rate('1', '253402300799')->meta()->rateLimit?->resetAt->getTimestamp());
        self::assertNull($rate('1', '253402300800')->meta()->rateLimit);
        self::assertNull($rate('1', \str_repeat('9', 20))->meta()->rateLimit);
        self::assertSame(1, $rate('0000000000000000000001', '1')->meta()->rateLimit?->limit);
        self::assertSame(9_007_199_254_740_991, $credits('9007199254740991'));
        self::assertNull($credits('9007199254740992'));
        self::assertNull($credits('-1'));
    }

    public function testTheRedactorKeepsAbsentValuesAndWrapsADecodeFailure(): void
    {
        $redactor = new Redactor('aa-sandbox-secret');
        $previous = new \RuntimeException('parser detail');

        self::assertNull($redactor->nullable(null));
        self::assertNull($redactor->meta(null));
        self::assertNull($redactor->cause(null));
        $unchanged = new \RuntimeException('nothing to hide');
        self::assertSame($unchanged, $redactor->cause($unchanged));
        $failure = $redactor->cause(new DecodeFailure('bad aa-sandbox-secret body', $previous));
        self::assertInstanceOf(DecodeFailure::class, $failure);
        self::assertStringContainsString('[redacted]', $failure->getMessage());
        self::assertSame($previous, $failure->getPrevious());
        $plain = new \RuntimeException('bad aa-sandbox-secret body');
        self::assertSame($plain, $redactor->cause($plain));
    }
}
