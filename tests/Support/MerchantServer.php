<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use RuntimeException;

/**
 * The example merchant application "oxid-nova/merchant-server" (tier 3) of the container tests. It runs in
 * its own container with its own database, as the host "merchant-server" in the network of the runtime.
 * Its module "acme/state-log" receives the events through the merchant SDK, reads the name of the plugin
 * through the public API and writes each state change into its log. "bin/container-test.sh" starts it.
 */
final class MerchantServer
{
    /** The merchant module of the application; "vendor/bin/merchant-sdk platform:register" registered it. */
    public const string MODULE = 'acme/state-log';

    /**
     * @return list<array<array-key, mixed>> the state changes of the plugin in the log of the module, in the
     *                                       order in which they occurred
     */
    public static function changes(string $pluginId): array
    {
        [$status, $body] = self::get('/state-changes');
        if ($status !== 200) {
            throw new RuntimeException('The merchant application does not show its log: status ' . $status);
        }
        $log = json_decode($body, true);
        $changes = is_array($log) && is_array($log['data'] ?? null) ? $log['data'] : [];

        return array_values(array_filter(
            $changes,
            static fn (mixed $change): bool => is_array($change) && ($change['plugin_id'] ?? null) === $pluginId,
        ));
    }

    /**
     * Waits until the log has the number of state changes of the plugin, or until the time is over.
     *
     * @return list<array<array-key, mixed>>
     */
    public static function waitFor(int $count, string $pluginId, float $seconds): array
    {
        $end = microtime(true) + $seconds;
        do {
            $changes = self::changes($pluginId);
            if (count($changes) >= $count) {
                return $changes;
            }
            usleep(200_000);
        } while (microtime(true) < $end);

        return $changes;
    }

    /**
     * @return array<array-key, mixed>|null the product as the application shows it; null when it answers 404
     */
    public static function product(string $sku): ?array
    {
        return self::view('/products/' . rawurlencode($sku));
    }

    /**
     * @return array<array-key, mixed>|null the customer as the application shows it; null when it answers 404
     */
    public static function customer(string $id): ?array
    {
        return self::view('/customers/' . rawurlencode($id));
    }

    /**
     * @return array<array-key, mixed>|null what the application shows of the platform; null when it answers 404
     */
    private static function view(string $path): ?array
    {
        [$status, $body] = self::get($path);
        $view = json_decode($body, true);
        if ($status === 404) {
            return null;
        }
        if ($status !== 200 || !is_array($view)) {
            throw new RuntimeException('The merchant application does not show ' . $path . ': status ' . $status);
        }

        return $view;
    }

    /**
     * @return array{int, string} status and body
     */
    private static function get(string $path): array
    {
        $address = Runtime::merchantUrl();
        $host = (string) parse_url($address, PHP_URL_HOST);
        $port = (int) parse_url($address, PHP_URL_PORT);
        $connection = curl_init($address . $path);
        curl_setopt_array($connection, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            // The certificate of the application names its host in the network of the runtime.
            CURLOPT_RESOLVE => [$host . ':' . $port . ':127.0.0.1'],
            CURLOPT_CAINFO => Runtime::certificateFile('ca.pem'),
            CURLOPT_SSLCERT => Runtime::certificateFile('operator.pem'),
            CURLOPT_SSLKEY => Runtime::certificateFile('operator.key'),
        ]);
        $body = curl_exec($connection);
        if (!is_string($body)) {
            throw new RuntimeException('The merchant application does not answer: ' . curl_error($connection));
        }

        return [(int) curl_getinfo($connection, CURLINFO_RESPONSE_CODE), $body];
    }
}
