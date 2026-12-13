<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

$handler = require __DIR__.'/lambda_handler.php';
if (!$handler instanceof Closure) {
    throw new LogicException('lambda_handler.php must return a closure');
}

echo json_encode($handler(['headers' => ['Idempotency-Key' => 'lambda-example-request-1']]), JSON_THROW_ON_ERROR), "\n";
