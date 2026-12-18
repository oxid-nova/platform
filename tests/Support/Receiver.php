<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

/**
 * What the event receiver of the benchmark received ("tests/Support/receiver"). It accepts each event at
 * once and writes the time, so that the benchmark measures the delivery of the platform and not the work of
 * a merchant application. It runs as the host "receiver" in the network of the runtime;
 * "bin/container-test.sh" starts it and gives the folder of its log. The functional tests of the delivery
 * use the example merchant application (MerchantServer).
 */
final class Receiver
{
    /** The address of the receiver for the platform. */
    public const string BASE_URL = 'https://receiver:8443';

    /**
     * @return list<ReceivedEvent> the requests that the receiver accepted for the path, oldest first, with the
     *                             events about the plugin with the given ID only
     */
    public static function accepted(string $path, string $pluginId): array
    {
        $events = [];
        foreach (self::lines() as $line) {
            $request = json_decode($line, true);
            if (!is_array($request) || [$request['path'] ?? null, $request['accepted'] ?? null] !== [$path, true]) {
                continue;
            }
            $event = ReceivedEvent::of($request);
            if ($event->pluginId() === $pluginId) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * Waits until the receiver accepted the number of events, or until the time is over.
     *
     * @return list<ReceivedEvent>
     */
    public static function waitFor(int $count, string $path, string $pluginId, float $seconds): array
    {
        $end = microtime(true) + $seconds;
        do {
            $events = self::accepted($path, $pluginId);
            if (count($events) >= $count) {
                return $events;
            }
            usleep(200_000);
        } while (microtime(true) < $end);

        return $events;
    }

    /**
     * @return list<string>
     */
    private static function lines(): array
    {
        $file = Runtime::receiverLog() . '/requests';
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return $lines === false ? [] : $lines;
    }
}
