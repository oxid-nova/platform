<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\Receiver;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The registration of a plugin that gets events (architecture document, sections 9.6 and 17; owner decisions
 * 2026-12-18). The suite "Delivery" enables the plugin that this test registers, after
 * "bin/container-test.sh" read its signing key with the console command.
 */
final class DeliveryRegistrationTest extends TestCase
{
    /** The plugin of the merchant application of the tests; the receiver checks the signature of its events. */
    public const string PLUGIN = 'acme/receiver';

    public function testPluginRegistersThePathForItsEvents(): void
    {
        $runtime = new Runtime('operator');

        $response = $runtime->registerSubscriber($runtime->bearer('operator'), self::PLUGIN, '/verified');

        self::assertSame(201, $response->status, $response->body);
        self::assertSame('', Contract::responseErrors('registerPlugin', $response));
        self::assertSame('/verified', $response->json()['events_endpoint'] ?? null);
        self::assertStringNotContainsString('signing_key', $response->body, 'No response shows the signing key.');
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('refusedRegistrations')]
    public function testRegistrationThatCannotGetItsEventsIsRefused(array $change, string $pointer): void
    {
        $runtime = new Runtime('operator');
        $registration = array_filter($change + [
            'name' => 'acme/refused',
            'version' => '1.0.0',
            'base_url' => Receiver::BASE_URL,
            'events_endpoint' => '/events',
            'manifest' => ['api' => 'v1', 'events' => ['plugin.state_changed@1']],
        ], static fn (mixed $value): bool => $value !== null);

        $response = $runtime->request('POST', '/v1/plugins', $runtime->bearer('operator'), $registration);

        self::assertSame(422, $response->status, $response->body);
        self::assertSame('', Contract::problemErrors($response));
        self::assertStringContainsString('"' . $pointer . '"', str_replace('\\/', '/', $response->body));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedRegistrations(): iterable
    {
        yield 'events and no path for them' => [['events_endpoint' => null], '/events_endpoint'];
        yield 'event that the contract does not have' => [
            ['manifest' => ['api' => 'v1', 'events' => ['plugin.state_changed@7']]],
            '/manifest/events/0',
        ];
        yield 'base URL without TLS' => [['base_url' => 'http://receiver:8080'], '/base_url'];
    }
}
