<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use CurlHandle;
use RuntimeException;

/**
 * HTTP client for the running platform runtime container. "bin/container-test.sh" starts the container,
 * makes the development certificates, and gives six environment variables: PLATFORM_URL (the API listener),
 * PLATFORM_URL_NODE_B (the API listener of a second node on the same database), PLATFORM_CERTIFICATES
 * (the folder of the certificates), PLATFORM_TRANSPORT (the transport of the event bus),
 * PLATFORM_MERCHANT_URL (the example merchant application "merchant-server") and PLATFORM_RECEIVER_LOG
 * (the folder with the log of the event receiver of the benchmark).
 */
final class Runtime
{
    /** The setting that names the URL of the second platform node, which uses the same database. */
    public const string NODE_B = 'PLATFORM_URL_NODE_B';

    private CurlHandle $connection;

    /** @var array<string, string> the headers of the last response */
    private array $received = [];

    /**
     * @param string|null $client name of the client certificate in the certificate folder; null for a
     *                            connection without a client certificate
     * @param string $node the setting that names the URL of the platform node
     */
    public function __construct(?string $client = 'operator', private readonly string $node = 'PLATFORM_URL')
    {
        $this->connection = curl_init();
        curl_setopt($this->connection, CURLOPT_CAINFO, self::certificateFile('ca.pem'));
        if ($client !== null) {
            curl_setopt($this->connection, CURLOPT_SSLCERT, self::certificateFile($client . '.pem'));
            curl_setopt($this->connection, CURLOPT_SSLKEY, self::certificateFile($client . '.key'));
        }
    }

    /**
     * @param non-empty-string $method
     * @param non-empty-string $path
     * @param array<string, string> $headers
     * @param array<array-key, mixed>|string|null $body an array is sent as JSON, a string as a form
     */
    public function request(
        string $method,
        string $path,
        array $headers = [],
        array|string|null $body = null,
    ): RuntimeResponse {
        $this->prepare($method, $path, $headers, $body);
        $content = curl_exec($this->connection);
        if (!is_string($content)) {
            throw new RuntimeException('The runtime does not answer: ' . curl_error($this->connection));
        }

        return $this->response($content);
    }

    /**
     * Sends a request without a body over each of two connections at the same time.
     *
     * @param non-empty-string $method
     * @param array{non-empty-string, non-empty-string} $paths the path for the first and for the second connection
     * @param array<string, string> $headers
     *
     * @return array{RuntimeResponse, RuntimeResponse} the response of each connection
     */
    public static function atTheSameTime(self $first, self $second, string $method, array $paths, array $headers): array
    {
        $both = curl_multi_init();
        foreach ([$first, $second] as $position => $runtime) {
            $runtime->prepare($method, $paths[$position], $headers, null);
            curl_multi_add_handle($both, $runtime->connection);
        }
        do {
            curl_multi_exec($both, $running);
            curl_multi_select($both, 0.05);
        } while ($running > 0);
        $responses = [];
        foreach ([$first, $second] as $runtime) {
            $responses[] = $runtime->response((string) curl_multi_getcontent($runtime->connection));
            curl_multi_remove_handle($both, $runtime->connection);
        }

        return [$responses[0], $responses[1]];
    }

    /**
     * @param non-empty-string $method
     * @param non-empty-string $path
     * @param array<string, string> $headers
     * @param array<array-key, mixed>|string|null $body
     */
    private function prepare(string $method, string $path, array $headers, array|string|null $body): void
    {
        $this->received = [];
        $headers += is_array($body) ? ['Content-Type' => 'application/json'] : [];
        curl_setopt_array($this->connection, [
            CURLOPT_URL => self::setting($this->node) . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_map(
                static fn (string $name, string $value): string => $name . ': ' . $value,
                array_keys($headers),
                $headers,
            ),
            CURLOPT_POSTFIELDS => is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : (string) $body,
            CURLOPT_HEADERFUNCTION => function (CurlHandle $handle, string $line): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $this->received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
    }

    private function response(string $content): RuntimeResponse
    {
        $status = curl_getinfo($this->connection, CURLINFO_RESPONSE_CODE);
        $seconds = curl_getinfo($this->connection, CURLINFO_TOTAL_TIME);

        return new RuntimeResponse($status, $this->received, $content, $seconds * 1000.0);
    }

    /**
     * The token request of the client with the given ID, over this connection.
     */
    public function requestToken(string $clientId): RuntimeResponse
    {
        return $this->request('POST', '/v1/oauth/token', [], 'grant_type=client_credentials&client_id=' . $clientId);
    }

    /**
     * @return array<string, string> the header with a new access token of the client, with all its scopes
     */
    public function bearer(string $clientId): array
    {
        return ['Authorization' => 'Bearer ' . $this->requestToken($clientId)->text('access_token')];
    }

    /**
     * @return non-empty-string the folder with the log of the event receiver of the benchmark
     */
    public static function receiverLog(): string
    {
        return self::setting('PLATFORM_RECEIVER_LOG');
    }

    /**
     * @return non-empty-string the address of the example merchant application for the tests
     */
    public static function merchantUrl(): string
    {
        return self::setting('PLATFORM_MERCHANT_URL');
    }

    /**
     * @return string the transport of the event bus that "bin/container-test.sh" selected: "doctrine" or "amqp"
     */
    public static function transport(): string
    {
        return self::setting('PLATFORM_TRANSPORT');
    }

    /**
     * @return string the database engine that "bin/container-test.sh" selected: "mysql" or "postgresql"
     */
    public static function engine(): string
    {
        return self::setting('PLATFORM_ENGINE');
    }

    /**
     * @return non-empty-string the folder into which each benchmark writes its result
     */
    public static function benchmarkResults(): string
    {
        return self::setting('PLATFORM_BENCHMARK_RESULTS');
    }

    /**
     * @return string|null the folder of the recorded benchmark values; null when the run does not compare
     *                     ("PLATFORM_BENCHMARK_COMPARE" is "1" in CI: the values are those of the CI machines)
     */
    public static function recordedBenchmarks(): ?string
    {
        return self::setting('PLATFORM_BENCHMARK_COMPARE') === '1' ? dirname(__DIR__) . '/Benchmark/recorded' : null;
    }

    /**
     * @return array{lag_seconds: int, dead_events: int} the delivery metrics of the health endpoint
     */
    public function delivery(): array
    {
        $delivery = $this->request('GET', '/v1/health')->json()['delivery'] ?? null;
        $delivery = is_array($delivery) ? $delivery : [];
        [$lag, $dead] = [$delivery['lag_seconds'] ?? null, $delivery['dead_events'] ?? null];
        if (!is_int($lag) || !is_int($dead)) {
            throw new RuntimeException('The health response has no delivery metrics.');
        }

        return ['lag_seconds' => $lag, 'dead_events' => $dead];
    }

    /**
     * Registers a plugin of the event receiver of the benchmark, which subscribes to the state changes
     * of plugins.
     *
     * @param array<string, string> $operator the header with the token
     * @param string $path the path of the receiver for the events
     */
    public function registerSubscriber(array $operator, string $name, string $path): RuntimeResponse
    {
        return $this->request('POST', '/v1/plugins', $operator, [
            'name' => $name,
            'version' => '1.0.0',
            'base_url' => Receiver::BASE_URL,
            'events_endpoint' => $path,
            'manifest' => ['api' => 'v1', 'events' => ['plugin.state_changed@1']],
        ]);
    }

    /**
     * @return array{transport: string, lag_seconds: int, rate_per_minute: int} the queue metrics of the health
     *                                                                          endpoint
     */
    public function queue(): array
    {
        $queue = $this->request('GET', '/v1/health')->json()['queue'] ?? null;
        $queue = is_array($queue) ? $queue : [];
        [$transport, $lag, $rate] = [
            $queue['transport'] ?? null,
            $queue['lag_seconds'] ?? null,
            $queue['rate_per_minute'] ?? null,
        ];
        if (!is_string($transport) || !is_int($lag) || !is_int($rate)) {
            throw new RuntimeException('The health response has no queue metrics.');
        }

        return ['transport' => $transport, 'lag_seconds' => $lag, 'rate_per_minute' => $rate];
    }

    /**
     * @return non-empty-string
     */
    public static function certificateFile(string $name): string
    {
        return self::setting('PLATFORM_CERTIFICATES') . '/' . $name;
    }

    /**
     * @return non-empty-string
     */
    private static function setting(string $name): string
    {
        $value = $_SERVER[$name] ?? null;
        if (!is_string($value) || $value === '') {
            throw new RuntimeException($name . ' is not set. Run the suite with bin/container-test.sh.');
        }

        return $value;
    }
}
