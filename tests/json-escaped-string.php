<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Internal\Decode\Json;
use AlsoAsked\Api\Internal\Decode\JsonNumber;

require \dirname(__DIR__).'/vendor/autoload.php';

$raw = \str_repeat("\"\\\n123.45 ", 75_000);
$encoded = \json_encode($raw, JSON_THROW_ON_ERROR);
$parsed = Json::parse('{"message":'.$encoded.',"depth":52.5}');
$ok = \is_array($parsed)
    && ($parsed['message'] ?? null) === $raw
    && ($parsed['depth'] ?? null) instanceof JsonNumber
    && $parsed['depth']->text === '52.5';
\fwrite(STDOUT, $ok ? "ok\n" : "bad\n");

exit($ok ? 0 : 1);
