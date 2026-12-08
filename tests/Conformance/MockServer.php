<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * Starts the conformance mock server (conformance/mock/server.py) and talks to its control routes.
 */
final class MockServer
{
    private mixed $process = null;
    private int $port = 0;
    private string $portFile = '';

    public function start(): void
    {
        $this->portFile = \sys_get_temp_dir().'/alsoasked-mock-'.\getmypid().'-'.\bin2hex(\random_bytes(4));
        $process = \proc_open(
            ['python3', Support::root().'/mock/server.py', '--port', '0', '--port-file', $this->portFile],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!\is_resource($process)) {
            throw new \RuntimeException("The mock server didn't start");
        }
        $this->process = $process;
        $deadline = \microtime(true) + 10;
        while (\microtime(true) < $deadline) {
            $text = \is_file($this->portFile) ? \trim((string) \file_get_contents($this->portFile)) : '';
            if ($text !== '') {
                $this->port = (int) $text;

                return;
            }
            \usleep(10_000);
        }

        throw new \RuntimeException("The mock server didn't write its port");
    }

    public function stop(): void
    {
        if (\is_resource($this->process)) {
            \proc_terminate($this->process);
            \proc_close($this->process);
            $this->process = null;
        }
        if ($this->portFile !== '' && \is_file($this->portFile)) {
            \unlink($this->portFile);
        }
    }

    public function port(): int
    {
        return $this->port;
    }

    /**
     * @param array<string, mixed> $session
     *
     * @return array<string, mixed>
     */
    public function createSession(array $session): array
    {
        return $this->request('POST', '/_mock/sessions', $session);
    }

    /**
     * @return array<string, mixed>
     */
    public function verdict(string $id): array
    {
        return $this->request('GET', "/_mock/sessions/{$id}");
    }

    /**
     * @param null|array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        $curl = \curl_init("http://127.0.0.1:{$this->port}{$path}");
        if ($curl === false) {
            throw new \RuntimeException("Can't start a request to the mock server");
        }
        \curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Connection: close'],
            CURLOPT_POSTFIELDS => $body === null ? '' : \json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        $text = \curl_exec($curl);
        if (!\is_string($text)) {
            throw new \RuntimeException("The mock server didn't answer {$method} {$path}");
        }
        $data = \json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        return $data;
    }
}
