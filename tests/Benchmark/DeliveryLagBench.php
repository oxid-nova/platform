<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Benchmark;

use OxidNova\Platform\Tests\Support\BenchmarkResult;
use OxidNova\Platform\Tests\Support\ReceivedEvent;
use OxidNova\Platform\Tests\Support\Receiver;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The delivery at the message rate of trigger T-2 (architecture document, section 17.1): 300 events in one
 * minute, 5 in each second, and 10 enabled plugins that subscribe to them. Each event is a state change of
 * one more plugin. That is 3,000 requests to the merchant application of the tests, which answers at once.
 *
 * The delivery lag of one request is the time from the moment of the event ("occurred_at") to the moment
 * when the merchant application has it. Both clocks are the clock of this computer.
 *
 * Budget (start value of trigger T-1, provisional until the load test of open item O-02): 95 of 100
 * requests have a delivery lag of not more than 10 seconds, and no request is lost.
 */
final class DeliveryLagBench extends TestCase
{
    private const int SUBSCRIBERS = 10;
    private const int EVENTS = 300;
    private const float EVENTS_PER_SECOND = 5.0;
    private const float BUDGET_P95_SECONDS = 10.0;

    public function testDeliveryKeepsTheLagOfTheSwitchRuleAtTheMessageRate(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        for ($subscriber = 1; $subscriber <= self::SUBSCRIBERS; $subscriber++) {
            $registered = $runtime->registerSubscriber($operator, 'bench/subscriber-' . $subscriber, '/events');
            self::assertSame(201, $registered->status, $registered->body);
            $enabled = $runtime->request('POST', '/v1/plugins/' . $registered->text('id') . '/enable', $operator);
            self::assertSame(200, $enabled->status, $enabled->body);
        }
        $driver = self::register($runtime, $operator);

        $start = microtime(true);
        for ($event = 1; $event <= self::EVENTS; $event++) {
            $change = $event % 2 === 1 ? '/enable' : '/disable';
            $response = $runtime->request('POST', '/v1/plugins/' . $driver . $change, $operator);
            self::assertSame(200, $response->status, $response->body);
            usleep((int) max(0.0, ($start + $event / self::EVENTS_PER_SECOND - microtime(true)) * 1_000_000));
        }
        $seconds = microtime(true) - $start;
        // Each subscriber was enabled before the registration of the driver: it also gets that event.
        $expected = (self::EVENTS + 1) * self::SUBSCRIBERS;
        $received = Receiver::waitFor($expected, '/events', $driver, 2 * self::BUDGET_P95_SECONDS);
        $lags = array_map(static fn (ReceivedEvent $event): float => $event->lag(), $received);
        sort($lags);

        $report = sprintf(
            "\nDeliveryLagBench: %s, %d events in %.1f s to %d plugins; %d of %d requests; delivery lag p50 %.2f,"
            . " p95 %.2f, highest %.2f s; budget p95 %.0f s; dead events %d\n",
            Runtime::transport(),
            self::EVENTS,
            $seconds,
            self::SUBSCRIBERS,
            count($received),
            $expected,
            $lags[(int) ceil(count($lags) * 0.5) - 1] ?? -1.0,
            $lags[(int) ceil(count($lags) * 0.95) - 1] ?? -1.0,
            $lags[count($lags) - 1] ?? -1.0,
            self::BUDGET_P95_SECONDS,
            $runtime->delivery()['dead_events'],
        );
        fwrite(STDERR, $report);
        self::assertCount($expected, $received, $report);
        $p95 = $lags[(int) ceil(count($lags) * 0.95) - 1];
        self::assertNull(BenchmarkResult::record('DeliveryLagBench', $p95, 's', self::BUDGET_P95_SECONDS), $report);
        self::assertSame($expected, count(array_unique(array_map(self::key(...), $received))), 'A request came twice.');
    }

    /**
     * @param array<string, string> $operator
     *
     * @return string the ID of the plugin whose state changes are the events of the benchmark
     */
    private static function register(Runtime $runtime, array $operator): string
    {
        $response = $runtime->request('POST', '/v1/plugins', $operator, [
            'name' => 'bench/delivery-driver',
            'version' => '1.0.0',
            'base_url' => Receiver::BASE_URL,
            'manifest' => ['api' => 'v1'],
        ]);
        self::assertSame(201, $response->status, $response->body);

        return $response->text('id');
    }

    /**
     * The signature differs for each plugin, because each plugin has its own signing key.
     */
    private static function key(ReceivedEvent $event): string
    {
        return $event->signature . ' ' . $event->body;
    }
}
