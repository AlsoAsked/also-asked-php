<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start custom_http_client option.httpClient
use AlsoAsked\Api\AlsoAskedClient;
use GuzzleHttp\Client;
use Symfony\Component\HttpClient\HttpClient;

// The SDK sets the URL, the timeouts and no redirects on each request it sends through Guzzle or Symfony.
$guzzle = new Client(['allow_redirects' => false]);
$client = AlsoAskedClient::fromEnv(httpClient: $guzzle);
echo "Credits: {$client->getAccount()->credits}\n";

$symfony = HttpClient::create(['max_redirects' => 0]);
$client = AlsoAskedClient::fromEnv(httpClient: $symfony);
echo "Credits: {$client->getAccount()->credits}\n";
// snippet:end
