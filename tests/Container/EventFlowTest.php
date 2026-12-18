<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The event bus of the running image (architecture document, section 17), on the transport that
 * "bin/container-test.sh" selected: "doctrine" (the database of the runtime) or "amqp" (RabbitMQ with the
 * relay worker). The script also reads the event from the transport itself, which HTTP cannot show.
 */
final class EventFlowTest extends TestCase
{
    public function testHealthShowsTheQueueOfTheSelectedTransport(): void
    {
        $response = (new Runtime())->request('GET', '/v1/health');

        self::assertSame('', Contract::responseErrors('getHealth', $response));
        self::assertSame('healthy', $response->json()['status'] ?? null);
        $queue = (new Runtime())->queue();
        self::assertSame(Runtime::transport(), $queue['transport']);
        self::assertGreaterThanOrEqual(0, $queue['lag_seconds']);
        self::assertGreaterThanOrEqual(0, $queue['rate_per_minute']);
    }

    public function testStateChangesAreCountedInTheMessageRate(): void
    {
        $runtime = new Runtime('operator');

        self::changeAState($runtime, 'acme/event-rate');

        self::assertGreaterThanOrEqual(2, $runtime->queue()['rate_per_minute'], 'Registration and enable.');
    }

    /**
     * The workers take the event out of the bus on each transport: the queue lag goes back to 0. With the
     * database transport the delivery worker reads the Messenger table; with RabbitMQ the relay worker
     * publishes the outbox table.
     */
    public function testEventLeavesTheBusOnEachTransport(): void
    {
        $runtime = new Runtime('operator');

        self::changeAState($runtime, 'acme/event-lag');

        self::assertTrue(self::lagBecomesZero($runtime, 10.0), 'The workers did not take the events.');
        self::assertSame('healthy', $runtime->request('GET', '/v1/health')->json()['status'] ?? null);
    }

    private static function changeAState(Runtime $runtime, string $pluginName): void
    {
        $operator = $runtime->bearer('operator');
        $registered = $runtime->request('POST', '/v1/plugins', $operator, [
            'name' => $pluginName,
            'version' => '1.0.0',
            'base_url' => 'https://merchant.internal:8443',
            'manifest' => ['api' => 'v1'],
        ]);
        self::assertSame(201, $registered->status, $registered->body);
        $enabled = $runtime->request('POST', '/v1/plugins/' . $registered->text('id') . '/enable', $operator);
        self::assertSame(200, $enabled->status, $enabled->body);
    }

    private static function lagBecomesZero(Runtime $runtime, float $seconds): bool
    {
        $end = microtime(true) + $seconds;
        do {
            if ($runtime->queue()['lag_seconds'] === 0) {
                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $end);

        return false;
    }
}
