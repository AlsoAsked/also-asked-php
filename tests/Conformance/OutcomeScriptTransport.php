<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use AlsoAsked\Api\Internal\Http\Transport\TransportFailure;

/**
 * Answers each POST /search from a script of named outcomes and every other request with the search, and records the
 * POSTs: the action, the idempotency key and the body.
 */
final class OutcomeScriptTransport implements Transport
{
    /** @var list<array{action: string, key: null|string, body: array<array-key, mixed>}> */
    public array $posts = [];

    /**
     * @param list<string> $script the outcome of each POST, in order; `ok` after the script ends
     * @param string $search the body of a successful response
     */
    public function __construct(private array $script, private readonly VirtualClock $clock, private readonly string $search) {}

    #[\Override]
    public function hasKnownTimeout(): bool
    {
        return true;
    }

    #[\Override]
    public function send(Request $request): Reply
    {
        $action = 'ok';
        if ($request->method === 'POST') {
            $action = \array_shift($this->script) ?? 'ok';
            $body = \json_decode((string) $request->body, true);
            $this->posts[] = [
                'action' => $action,
                'key' => $request->headers['Idempotency-Key'] ?? null,
                'body' => \is_array($body) ? $body : [],
            ];
        }

        return $this->reply($action, $request);
    }

    private function reply(string $action, Request $request): Reply
    {
        return match ($action) {
            'reset' => throw new TransportFailure('reset'),
            'timeout' => $this->timeout($request),
            '500', '502', '525', '403-edge' => self::make((int) \substr($action, 0, 3), 'text/html', '<html>oops</html>'),
            '500-internal' => self::typed(500, 'internal_server'),
            '503-invalid-body' => self::typed(503, 'invalid_body'),
            '429' => self::typed(429, 'rate_limit_exceeded', [['Retry-After', '1']]),
            '409' => self::typed(409, 'idempotency_key_in_progress', [['Retry-After', '1']]),
            '400' => self::typed(400, 'invalid_body'),
            '402-credits' => self::typed(402, 'insufficient_credits'),
            '402-plan' => self::typed(402, 'insufficient_plan'),
            '422' => self::typed(422, 'validation'),
            '401' => self::typed(401, 'invalid_api_key'),
            '302' => new Reply(302, [['Location', 'https://elsewhere.example/']], new ScriptedBody([])),
            'cut' => new Reply(200, [['Content-Type', 'application/json']], new ScriptedBody([\substr($this->search, 0, 50)], 'cut')),
            'garbage' => self::make(200, 'application/json', '{not json'),
            default => self::make(200, 'application/json', $this->search),
        };
    }

    private function timeout(Request $request): never
    {
        $this->clock->sleep($request->requestTimeout);

        throw new TransportFailure('timeout', true);
    }

    /**
     * @param list<array{string, string}> $headers
     */
    private static function typed(int $status, string $type, array $headers = []): Reply
    {
        $body = \json_encode(['status' => $type, 'message' => "typed {$type}"], JSON_THROW_ON_ERROR);

        return new Reply($status, [['Content-Type', 'application/json'], ...$headers], new ScriptedBody([$body]));
    }

    private static function make(int $status, string $contentType, string $body): Reply
    {
        return new Reply($status, [['Content-Type', $contentType]], new ScriptedBody([$body]));
    }
}
