<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Delivery;

use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\MerchantServer;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

/**
 * The platform and a merchant application together, from the running images, on the transport that
 * "bin/container-test.sh" selected (architecture document, sections 9, 9.6 and 17).
 *
 * The merchant application is the example "oxid-nova/merchant-server": its own container, its own
 * database, and the merchant SDK as its only platform package. Before this suite the script
 * - registered the module "acme/state-log" with "vendor/bin/merchant-sdk platform:register",
 * - created the API client of the module and gave its signing key to the application.
 * The module writes a state change into its log only when the SDK accepted the signature of the event, and
 * it reads the name of the plugin through the public API. So a line of the log with a name proves the
 * registration, the delivery, the signature and the API call.
 */
final class DeliveryFlowTest extends TestCase
{
    /** Seconds in which the event of a state change must be at the merchant application (trigger T-1). */
    private const float BUDGET = 10.0;

    public function testEnabledModuleGetsTheStateChangesInOrderAndReadsThePluginThroughTheApi(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $id = self::idOf($runtime, $operator, MerchantServer::MODULE);

        self::assertSame(200, $runtime->request('POST', '/v1/plugins/' . $id . '/enable', $operator)->status);
        $own = self::changesTo('enabled', MerchantServer::waitFor(1, $id, self::BUDGET));
        self::assertSame([MerchantServer::MODULE], array_column($own, 'plugin_name'), 'The module got its own enable.');

        $name = 'acme/probe-' . Runtime::transport();
        $probe = self::register($runtime, $operator, $name);
        foreach (['/enable', '/disable', '/enable'] as $change) {
            self::assertSame(200, $runtime->request('POST', '/v1/plugins/' . $probe . $change, $operator)->status);
        }

        $changes = MerchantServer::waitFor(4, $probe, self::BUDGET);
        self::assertSame(
            ['installed', 'enabled', 'disabled', 'enabled'],
            array_column($changes, 'state'),
            'The module gets each state change of a plugin, in the order of the changes.',
        );
        self::assertSame(array_fill(0, 4, $name), array_column($changes, 'plugin_name'), 'Read through the API.');
    }

    /**
     * The merchant application reads the catalog through the merchant SDK, with the API client of its
     * module (scope "catalog:read"). That client works only while the module is enabled: this test is after
     * the enable and before the disable. "bin/container-test.sh" wrote the test catalog.
     */
    public function testEnabledModuleReadsAProductOfTheCatalog(): void
    {
        self::assertSame([
            'sku' => 'TEST-SHOE-42',
            'active' => true,
            'name' => ['de' => 'Schuh, Größe 42', 'en' => 'Product TEST-SHOE-42'],
            'categories' => ['test-shoes', 'test-sneakers'],
            'updated_at' => '2026-12-02T10:00:00+00:00',
        ], MerchantServer::product('TEST-SHOE-42'));
        self::assertNull(MerchantServer::product('TEST-NO-SUCH-SKU'));
    }

    /**
     * The merchant application reads a customer through the merchant SDK (scope "customers:read") and shows
     * it without personal data. "bin/container-test.sh" wrote the test users.
     */
    public function testEnabledModuleReadsACustomer(): void
    {
        self::assertSame([
            'id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaa0001',
            'email_domain' => 'example.com',
            'customer_group' => 'test-b2b',
            'active' => true,
            'addresses' => 2,
        ], MerchantServer::customer('aaaaaaaaaaaaaaaaaaaaaaaaaaaa0001'));
        self::assertNull(MerchantServer::customer('aaaaaaaaaaaaaaaaaaaaaaaaaaaa9999'));
    }

    #[Depends('testEnabledModuleGetsTheStateChangesInOrderAndReadsThePluginThroughTheApi')]
    public function testDisabledModuleGetsItsKeptEventsAfterTheEnable(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $plugin = '/v1/plugins/' . self::idOf($runtime, $operator, MerchantServer::MODULE);
        self::assertSame(200, $runtime->request('POST', $plugin . '/disable', $operator)->status);
        $other = self::register($runtime, $operator, 'acme/other-' . Runtime::transport());

        sleep(2);
        $waiting = $runtime->request('GET', $plugin, $operator);
        self::assertSame('', Contract::responseErrors('getPlugin', $waiting));
        self::assertGreaterThanOrEqual(1, $waiting->json()['queued_events'] ?? null, 'The events wait.');
        self::assertSame([], MerchantServer::changes($other), 'A disabled plugin gets no event.');

        self::assertSame(200, $runtime->request('POST', $plugin . '/enable', $operator)->status);

        $changes = MerchantServer::waitFor(1, $other, self::BUDGET);
        self::assertSame(['installed'], array_column($changes, 'state'), 'Kept while the module was disabled.');
        self::assertTrue(self::nothingWaits($runtime, $plugin, $operator), 'Kept events are left.');
    }

    #[Depends('testDisabledModuleGetsItsKeptEventsAfterTheEnable')]
    public function testHealthShowsTheDelivery(): void
    {
        $runtime = new Runtime('operator');

        $response = $runtime->request('GET', '/v1/health');

        self::assertSame('', Contract::responseErrors('getHealth', $response));
        self::assertSame(['lag_seconds' => 0, 'dead_events' => 0], $runtime->delivery());
    }

    /**
     * The last test of the suite: the benchmark that follows measures the delivery without this module.
     */
    #[Depends('testHealthShowsTheDelivery')]
    public function testUninstalledModuleGetsNoEvent(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $id = self::idOf($runtime, $operator, MerchantServer::MODULE);
        // The module handled its second enable: no request to the module is on its way at the uninstall.
        // With RabbitMQ that event comes after the kept events, when the queue was empty for a moment.
        self::assertTrue(self::handledItsEnables(2, $id), 'The module got its second enable.');
        $probe = self::idOf($runtime, $operator, 'acme/probe-' . Runtime::transport());
        self::assertCount(4, MerchantServer::changes($probe), 'No event came two times.');

        self::assertSame(204, $runtime->request('DELETE', '/v1/plugins/' . $id, $operator)->status);
        $later = self::register($runtime, $operator, 'acme/later-' . Runtime::transport());

        sleep(2);
        self::assertSame([], MerchantServer::changes($later));
        $module = new Runtime('state-log');
        self::assertSame(401, $module->requestToken('state-log')->status, 'The client of the module is removed.');
    }

    /**
     * @param list<array<array-key, mixed>> $changes
     *
     * @return list<array<array-key, mixed>> the changes to the state
     */
    private static function changesTo(string $state, array $changes): array
    {
        return array_values(array_filter(
            $changes,
            static fn (array $change): bool => ($change['state'] ?? null) === $state,
        ));
    }

    /**
     * @param array<string, string> $operator
     *
     * @return string the ID of the new plugin, which has no events of its own
     */
    private static function register(Runtime $runtime, array $operator, string $name): string
    {
        return $runtime->request('POST', '/v1/plugins', $operator, [
            'name' => $name,
            'version' => '1.0.0',
            'base_url' => 'https://merchant-server:8443',
            'manifest' => ['api' => 'v1'],
        ])->text('id');
    }

    private static function handledItsEnables(int $number, string $id): bool
    {
        $end = microtime(true) + self::BUDGET;
        do {
            if (count(self::changesTo('enabled', MerchantServer::changes($id))) >= $number) {
                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $end);

        return false;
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

        self::fail('The plugin ' . $name . ' is not registered.');
    }
}
