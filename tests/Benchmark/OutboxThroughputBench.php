<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Benchmark;

use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The outbox at the message rate of trigger T-2 (architecture document, section 17.1): 300 events, each
 * one a state change of a plugin with its event and its audit entry in one transaction, from one client,
 * one after the other. "bin/container-test.sh" put 100,000 events into the table of each transport before.
 *
 * Budgets (start values of the triggers T-1 and T-2, provisional until the load test of open item O-02):
 *   - the runtime records 300 events in not more than 60 seconds;
 *   - with RabbitMQ the queue lag is not more than 10 seconds: the relay worker empties the outbox table.
 * With the database transport no worker consumes the events yet, so the lag is the age of the oldest
 * event. It is reported and not judged.
 */
final class OutboxThroughputBench extends TestCase
{
    private const int EVENTS = 300;
    private const float BUDGET_SECONDS = 60.0;
    private const int BUDGET_LAG_SECONDS = 10;
    private const int LAG_SAMPLE_EVERY = 20;

    public function testOutboxKeepsTheMessageRateAndTheQueueLagOfTheSwitchRule(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $start = microtime(true);
        $plugin = '/v1/plugins/' . self::register($runtime, $operator);
        [$durations, $lags] = [[], []];
        for ($event = 1; $event < self::EVENTS; $event++) {
            $response = $runtime->request('POST', $plugin . ($event % 2 === 1 ? '/enable' : '/disable'), $operator);
            self::assertSame(200, $response->status, $response->body);
            $durations[] = $response->milliseconds;
            if ($event % self::LAG_SAMPLE_EVERY === 0) {
                $lags[] = self::queue($runtime)['lag_seconds'];
            }
        }
        $seconds = microtime(true) - $start;
        $rate = self::queue($runtime)['rate_per_minute'];
        $lags[] = self::lagAfter($runtime, 1.0);
        sort($durations);

        $report = sprintf(
            "\nOutboxThroughputBench: %s, %d events in %.1f s; state change p50 %.2f, p95 %.2f ms;"
            . " rate %d per minute; highest lag %d s; budget %d events in %.0f s, lag %d s with RabbitMQ\n",
            Runtime::transport(),
            self::EVENTS,
            $seconds,
            $durations[(int) ceil(count($durations) * 0.5) - 1],
            $durations[(int) ceil(count($durations) * 0.95) - 1],
            $rate,
            max($lags),
            self::EVENTS,
            self::BUDGET_SECONDS,
            self::BUDGET_LAG_SECONDS,
        );
        fwrite(STDERR, $report);
        self::assertLessThanOrEqual(self::BUDGET_SECONDS, $seconds, $report);
        self::assertGreaterThanOrEqual(self::EVENTS, $rate, 'The health endpoint counts each event. ' . $report);
        if (Runtime::transport() === 'amqp') {
            self::assertLessThanOrEqual(self::BUDGET_LAG_SECONDS, max($lags), $report);
            self::assertSame(0, self::lagAfter($runtime, (float) self::BUDGET_LAG_SECONDS), 'The outbox is not empty.');
        }
    }

    /**
     * @param array<string, string> $operator
     *
     * @return string the ID of the plugin; the registration is the first event
     */
    private static function register(Runtime $runtime, array $operator): string
    {
        $response = $runtime->request('POST', '/v1/plugins', $operator, [
            'name' => 'bench/outbox',
            'version' => '1.0.0',
            'base_url' => 'https://merchant.internal:8443',
            'manifest' => ['api' => 'v1'],
        ]);
        self::assertSame(201, $response->status, $response->body);

        return $response->text('id');
    }

    /**
     * @return int the queue lag after the wait, or 0 as soon as the lag is 0
     */
    private static function lagAfter(Runtime $runtime, float $seconds): int
    {
        $end = microtime(true) + $seconds;
        do {
            $lag = self::queue($runtime)['lag_seconds'];
            if ($lag === 0) {
                return 0;
            }
            usleep(200_000);
        } while (microtime(true) < $end);

        return $lag;
    }

    /**
     * @return array{lag_seconds: int, rate_per_minute: int}
     */
    private static function queue(Runtime $runtime): array
    {
        $queue = $runtime->request('GET', '/v1/health')->json()['queue'] ?? null;
        self::assertIsArray($queue);
        [$lag, $rate] = [$queue['lag_seconds'] ?? null, $queue['rate_per_minute'] ?? null];
        self::assertIsInt($lag);
        self::assertIsInt($rate);

        return ['lag_seconds' => $lag, 'rate_per_minute' => $rate];
    }
}
