<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * Enable, disable and uninstall of a plugin on a live system with two platform nodes on one database
 * (architecture document, section 9.6). "bin/container-test.sh" started the second node and created the
 * client "module" with the console command: the client of the plugin "acme/lifecycle" (plugins:read).
 */
final class LifecycleFlowTest extends TestCase
{
    public function testCredentialsOfAModuleFollowTheStateOfItsPluginOnBothNodes(): void
    {
        $operatorA = new Runtime('operator');
        $operatorB = new Runtime('operator', Runtime::NODE_B);
        $moduleA = new Runtime('module');
        $moduleB = new Runtime('module', Runtime::NODE_B);
        $operator = $operatorA->bearer('operator');
        $id = self::register($operatorA, $operator, 'acme/lifecycle');
        $plugin = '/v1/plugins/' . $id;

        self::assertSame(401, $moduleA->requestToken('module')->status, 'installed: issued, not active');

        $enabled = $operatorA->request('POST', $plugin . '/enable', $operator);
        self::assertSame(200, $enabled->status, $enabled->body);
        self::assertSame('', Contract::responseErrors('enablePlugin', $enabled));
        self::assertSame('enabled', $enabled->json()['state']);
        $module = $moduleB->bearer('module');
        self::assertSame([200, 200], self::statusOnBothNodes($moduleA, $moduleB, $module));

        $disabled = $operatorA->request('POST', $plugin . '/disable', $operator);
        self::assertSame(200, $disabled->status, $disabled->body);
        self::assertSame('', Contract::responseErrors('disablePlugin', $disabled));
        self::assertSame([401, 401], self::statusOnBothNodes($moduleA, $moduleB, $module), 'disabled: suspended');

        self::assertSame(200, $operatorB->request('POST', $plugin . '/enable', $operator)->status);
        self::assertSame([200, 200], self::statusOnBothNodes($moduleA, $moduleB, $module), 'enabled again');

        $uninstalled = $operatorB->request('DELETE', $plugin, $operator);
        self::assertSame([204, ''], [$uninstalled->status, $uninstalled->body]);
        self::assertSame([401, 401], self::statusOnBothNodes($moduleA, $moduleB, $module), 'uninstalled: revoked');
        self::assertSame(401, $moduleA->requestToken('module')->status);
        $gone = $operatorA->request('GET', $plugin, $operator);
        self::assertSame(404, $gone->status);
        self::assertSame('', Contract::responseErrors('getPlugin', $gone));
    }

    public function testChangeThatTheStateDoesNotPermitIsAConflict(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $id = self::register($runtime, $operator, 'acme/never-enabled');

        $response = $runtime->request('POST', '/v1/plugins/' . $id . '/disable', $operator);

        self::assertSame(409, $response->status);
        self::assertSame('', Contract::responseErrors('disablePlugin', $response));
    }

    public function testTwoNodesThatEnableAPluginAtTheSameTimeMakeOneChange(): void
    {
        $nodeA = new Runtime('operator');
        $nodeB = new Runtime('operator', Runtime::NODE_B);
        $operator = $nodeA->bearer('operator');
        $id = self::register($nodeA, $operator, 'acme/concurrent');
        // Each connection is open before the two requests start.
        $nodeA->request('GET', '/v1/plugins/' . $id, $operator);
        $nodeB->request('GET', '/v1/plugins/' . $id, $operator);

        $enable = '/v1/plugins/' . $id . '/enable';
        $responses = Runtime::atTheSameTime($nodeA, $nodeB, 'POST', [$enable, $enable], $operator);

        $statuses = [$responses[0]->status, $responses[1]->status];
        sort($statuses);
        self::assertSame([200, 409], $statuses);
        self::assertSame('enabled', $nodeA->request('GET', '/v1/plugins/' . $id, $operator)->json()['state']);
    }

    /**
     * The guard and the removal are one transaction with a lock (requirements review after sprint 05,
     * finding F-5). Without the lock both requests see the other handler and both pass. A race does not
     * show in each run, so the test repeats it.
     */
    public function testTwoNodesCannotUninstallTheTwoLastHandlersOfAClosedHookAtTheSameTime(): void
    {
        $nodeA = new Runtime('operator');
        $nodeB = new Runtime('operator', Runtime::NODE_B);
        $operator = $nodeA->bearer('operator');
        $hooks = [['hook' => 'payment.void@1', 'endpoint' => '/hooks/payment/void']];
        for ($round = 1; $round <= 10; $round++) {
            $first = '/v1/plugins/' . self::register($nodeA, $operator, 'acme/void-a-' . $round, $hooks);
            $second = '/v1/plugins/' . self::register($nodeA, $operator, 'acme/void-b-' . $round, $hooks);
            self::assertSame(200, $nodeA->request('POST', $first . '/enable', $operator)->status);
            self::assertSame(200, $nodeB->request('POST', $second . '/enable', $operator)->status);

            $responses = Runtime::atTheSameTime($nodeA, $nodeB, 'DELETE', [$first, $second], $operator);

            $statuses = [$responses[0]->status, $responses[1]->status];
            sort($statuses);
            self::assertSame([204, 409], $statuses, 'Round ' . $round . ': one handler must stay.');
            // The handler that stayed is disabled and removed, so that the next round starts without one.
            $kept = $responses[0]->status === 409 ? $first : $second;
            self::assertSame(200, $nodeA->request('POST', $kept . '/disable', $operator)->status);
            self::assertSame(204, $nodeA->request('DELETE', $kept, $operator)->status);
        }
    }

    public function testNameThatIsLongerThanTheRegistryHoldsIsRefusedWithTheField(): void
    {
        $runtime = new Runtime('operator');

        $response = $runtime->request('POST', '/v1/plugins', $runtime->bearer('operator'), [
            'name' => str_repeat('a', 191),
            'version' => '1.0.0',
            'base_url' => 'https://merchant.internal:8443',
            'manifest' => ['api' => 'v1'],
        ]);

        self::assertSame(422, $response->status, $response->body);
        self::assertSame('', Contract::problemErrors($response));
        self::assertStringContainsString('"field":"\\/name"', $response->body);
    }

    public function testOnlyEnabledHandlerOfTheClosedPaymentHookIsNotUninstalled(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $hooks = [['hook' => 'checkout.payment.start@1', 'endpoint' => '/hooks/payment/start']];
        $id = self::register($runtime, $operator, 'acme/payment', $hooks);
        $runtime->request('POST', '/v1/plugins/' . $id . '/enable', $operator);

        $response = $runtime->request('DELETE', '/v1/plugins/' . $id, $operator);

        self::assertSame(409, $response->status);
        self::assertSame('', Contract::responseErrors('uninstallPlugin', $response));
    }

    /**
     * @param array<string, string> $operator
     * @param list<array<string, string>> $hooks
     *
     * @return string the ID of the new plugin
     */
    private static function register(Runtime $runtime, array $operator, string $name, array $hooks = []): string
    {
        $response = $runtime->request('POST', '/v1/plugins', $operator, [
            'name' => $name,
            'version' => '1.0.0',
            'base_url' => 'https://merchant.internal:8443',
            'manifest' => ['api' => 'v1', 'hooks' => $hooks],
        ]);
        self::assertSame(201, $response->status, $response->body);

        return $response->text('id');
    }

    /**
     * @param array<string, string> $module the token of the module
     *
     * @return array{int, int} the status of a call of the module at node A and at node B
     */
    private static function statusOnBothNodes(Runtime $nodeA, Runtime $nodeB, array $module): array
    {
        return [
            $nodeA->request('GET', '/v1/plugins', $module)->status,
            $nodeB->request('GET', '/v1/plugins', $module)->status,
        ];
    }
}
