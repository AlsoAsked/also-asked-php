<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;

/**
 * The wire policy the transports share: header pairs and the native timeout check.
 *
 * @internal
 */
final class Wire
{
    /**
     * A header map of a PSR-7 or Symfony response as name and value pairs, one for each value.
     *
     * @param iterable<array-key, array<array-key, string>|string> $headers a PSR-7 or Symfony header map
     *
     * @return list<array{string, string}>
     */
    public static function pairs(iterable $headers): array
    {
        $pairs = [];
        foreach ($headers as $name => $values) {
            foreach (\is_array($values) ? $values : [$values] as $value) {
                $pairs[] = [(string) $name, $value];
            }
        }

        return $pairs;
    }

    /**
     * Whether a transport failure carries a native timeout type or cURL timeout code.
     */
    public static function isTimeout(\Throwable $failure): bool
    {
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            if (self::isNativeTimeout($current)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one exception of a failure chain is a timeout by its type or cURL errno.
     */
    private static function isNativeTimeout(\Throwable $failure): bool
    {
        if (\interface_exists(TimeoutExceptionInterface::class)
            && $failure instanceof TimeoutExceptionInterface
        ) {
            return true;
        }
        foreach ([
            ConnectTimeoutException::class,
            NetworkTimeoutException::class,
            ResponseTimeoutException::class,
            TimeoutException::class,
        ] as $class) {
            if (\class_exists($class) && $failure instanceof $class) {
                return true;
            }
        }
        if (\method_exists($failure, 'getHandlerContext')) {
            $context = $failure->getHandlerContext();
            $errno = \is_array($context) ? ($context['errno'] ?? null) : null;
            if ($errno === 28) {
                return true;
            }
        }

        return $failure->getCode() === 28;
    }
}
