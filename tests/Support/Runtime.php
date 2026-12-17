<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use CurlHandle;
use RuntimeException;

/**
 * HTTP client for the running platform runtime container. "bin/container-test.sh" starts the container,
 * makes the development certificates, and gives two environment variables: PLATFORM_URL (the API listener)
 * and PLATFORM_CERTIFICATES (the folder of the certificates).
 */
final class Runtime
{
    private CurlHandle $connection;

    /**
     * @param string|null $client name of the client certificate in the certificate folder; null for a
     *                            connection without a client certificate
     */
    public function __construct(?string $client = 'operator')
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
        $received = [];
        $headers += is_array($body) ? ['Content-Type' => 'application/json'] : [];
        curl_setopt_array($this->connection, [
            CURLOPT_URL => self::setting('PLATFORM_URL') . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_map(
                static fn (string $name, string $value): string => $name . ': ' . $value,
                array_keys($headers),
                $headers,
            ),
            CURLOPT_POSTFIELDS => is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : (string) $body,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        $content = curl_exec($this->connection);
        if (!is_string($content)) {
            throw new RuntimeException('The runtime does not answer: ' . curl_error($this->connection));
        }
        $status = curl_getinfo($this->connection, CURLINFO_RESPONSE_CODE);
        $seconds = curl_getinfo($this->connection, CURLINFO_TOTAL_TIME);

        return new RuntimeResponse($status, $received, $content, $seconds * 1000.0);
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
     * @return non-empty-string a file of the certificate folder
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
