<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Delivery;

use OxidNova\Platform\Tests\Container\DeliveryRegistrationTest;
use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\ReceivedEvent;
use OxidNova\Platform\Tests\Support\Receiver;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

/**
 * The delivery of events to a merchant application from the running image, on the transport that
 * "bin/container-test.sh" selected (architecture document, sections 9.6 and 17).
 *
 * The merchant application is the container "receiver" in the network of the runtime. It accepts a
 * connection only with a certificate of the certificate authority, and on the path "/verified" only a
 * request with a valid signature. The script gave it the signing key of the plugin "acme/receiver", which
 * the operator read with "vendor/bin/kernel plugin:signing-key".
 */
final class DeliveryFlowTest extends TestCase
{
    /** Seconds in which the event of a state change must be at the merchant application (trigger T-1). */
    private const float BUDGET = 10.0;

    public function testEnabledPluginGetsItsEventsSignedAndInOrder(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $id = self::idOf($runtime, $operator, DeliveryRegistrationTest::PLUGIN);
        $plugin = '/v1/plugins/' . $id;

        foreach (['/enable', '/disable', '/enable'] as $change) {
            self::assertSame(200, $runtime->request('POST', $plugin . $change, $operator)->status);
        }

        $events = Receiver::waitFor(3, '/verified', $id, self::BUDGET);
        self::assertSame(
            ['enabled', 'disabled', 'enabled'],
            array_map(static fn (ReceivedEvent $event): string => $event->newState(), $events),
            'The plugin gets the events of its own state changes, in the order of the changes.',
        );
        $envelope = $events[0]->envelope();
        self::assertSame(
            ['plugin.state_changed', 1, 'container-test'],
            [$envelope['type'] ?? null, $envelope['version'] ?? null, $envelope['source'] ?? null],
        );
        self::assertMatchesRegularExpression('/^sha256=[0-9a-f]{64}$/', $events[0]->signature);
    }

    #[Depends('testEnabledPluginGetsItsEventsSignedAndInOrder')]
    public function testDisabledPluginGetsItsKeptEventsAfterTheEnable(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $id = self::idOf($runtime, $operator, DeliveryRegistrationTest::PLUGIN);
        $plugin = '/v1/plugins/' . $id;
        self::assertSame(200, $runtime->request('POST', $plugin . '/disable', $operator)->status);
        $other = $runtime->request('POST', '/v1/plugins', $operator, [
            'name' => 'acme/other-' . Runtime::transport(),
            'version' => '1.0.0',
            'base_url' => Receiver::BASE_URL,
            'manifest' => ['api' => 'v1'],
        ])->text('id');

        sleep(2);
        $waiting = $runtime->request('GET', $plugin, $operator);
        self::assertSame('', Contract::responseErrors('getPlugin', $waiting));
        self::assertGreaterThanOrEqual(1, $waiting->json()['queued_events'] ?? null, 'The events wait.');
        self::assertSame([], Receiver::accepted('/verified', $other), 'A disabled plugin gets no event.');

        self::assertSame(200, $runtime->request('POST', $plugin . '/enable', $operator)->status);

        $events = Receiver::waitFor(1, '/verified', $other, self::BUDGET);
        self::assertCount(1, $events, 'The registration of the other plugin, kept while the plugin was disabled.');
        self::assertSame('installed', $events[0]->newState());
        self::assertTrue(self::nothingWaits($runtime, $plugin, $operator), 'Kept events are left.');
    }

    #[Depends('testDisabledPluginGetsItsKeptEventsAfterTheEnable')]
    public function testHealthShowsTheDelivery(): void
    {
        $runtime = new Runtime('operator');

        $response = $runtime->request('GET', '/v1/health');

        self::assertSame('', Contract::responseErrors('getHealth', $response));
        self::assertSame(['lag_seconds' => 0, 'dead_events' => 0], $runtime->delivery());
    }

    /**
     * @param non-empty-string $plugin the path of the plugin
     * @param array<string, string> $operator
     */
    private static function nothingWaits(Runtime $runtime, string $plugin, array $operator): bool
    {
        $end = microtime(true) + self::BUDGET;
        do {
            if (($runtime->request('GET', $plugin, $operator)->json()['queued_events'] ?? null) === 0) {
                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $end);

        return false;
    }

    /**
     * @param array<string, string> $operator
     */
    private static function idOf(Runtime $runtime, array $operator, string $name): string
    {
        $cursor = '';
        do {
            $page = $runtime->request('GET', '/v1/plugins?limit=500' . $cursor, $operator)->json();
            foreach (is_array($page['data'] ?? null) ? $page['data'] : [] as $plugin) {
                if (is_array($plugin) && ($plugin['name'] ?? null) === $name && is_string($plugin['id'] ?? null)) {
                    return $plugin['id'];
                }
            }
            $next = $page['next_cursor'] ?? null;
            $cursor = '&cursor=' . (is_string($next) ? rawurlencode($next) : '');
        } while (is_string($next));

        self::fail('The suite "Container" did not register the plugin ' . $name . '.');
    }
}
