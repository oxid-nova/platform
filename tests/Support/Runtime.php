<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use CurlHandle;
use RuntimeException;

/**
 * HTTP client for the running platform runtime container. "bin/container-test.sh" starts the container and
 * gives its address in the environment variable PLATFORM_URL.
 */
final class Runtime
{
    private CurlHandle $connection;

    public function __construct()
    {
        $this->connection = curl_init();
    }

    /**
     * @param non-empty-string $method
     * @param non-empty-string $path
     */
    public function request(string $method, string $path): RuntimeResponse
    {
        $headers = [];
        curl_setopt_array($this->connection, [
            CURLOPT_URL => self::url() . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        $body = curl_exec($this->connection);
        if (!is_string($body)) {
            throw new RuntimeException('The runtime does not answer: ' . curl_error($this->connection));
        }
        $status = curl_getinfo($this->connection, CURLINFO_RESPONSE_CODE);
        $seconds = curl_getinfo($this->connection, CURLINFO_TOTAL_TIME);

        return new RuntimeResponse($status, $headers, $body, $seconds * 1000.0);
    }

    /**
     * @return non-empty-string the address without a slash at the end
     */
    private static function url(): string
    {
        $url = $_SERVER['PLATFORM_URL'] ?? null;
        if (!is_string($url) || $url === '') {
            throw new RuntimeException('PLATFORM_URL is not set. Run the suite with bin/container-test.sh.');
        }

        return $url;
    }
}
