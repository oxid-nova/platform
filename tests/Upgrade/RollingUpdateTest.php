<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Upgrade;

use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * Rolling update and rollback (architecture document, section 15.2; sprint 09, story H-8). The tests are the
 * steps of "bin/container-test.sh", which runs each one alone and changes the containers between them:
 * the node at PLATFORM_URL has the image of the previous release until the last step, and the node at
 * PLATFORM_URL_NODE_B has the new image.
 */
final class RollingUpdateTest extends TestCase
{
    private const string PLUGIN = 'upgrade/first';
    /** Not a secret: the idempotency key of the registration, the same in each step. */
    private const string REGISTRATION = 'rolling-update-registration';

    public function testPreviousReleaseTakesAPlugin(): void
    {
        $previous = new Runtime('operator');
        $operator = $previous->bearer('operator');

        $id = self::register($previous, $operator, self::PLUGIN, self::REGISTRATION);
        $enabled = $previous->request('POST', '/v1/plugins/' . $id . '/enable', $operator);

        self::assertSame(200, $enabled->status, $enabled->body);
        self::assertSame('healthy', $previous->request('GET', '/v1/health')->json()['status'] ?? null);
    }

    public function testBothReleasesWorkOnOneDatabase(): void
    {
        $previous = new Runtime('operator');
        $new = new Runtime('operator', Runtime::NODE_B);
        $fromPrevious = $previous->bearer('operator');
        $fromNew = $new->bearer('operator');
        $plugin = '/v1/plugins/' . self::idOf($new, $fromNew, self::PLUGIN);

        // A token of one release is valid at the other one.
        self::assertSame(200, $new->request('GET', $plugin, $fromPrevious)->status);
        self::assertSame(200, $previous->request('GET', $plugin, $fromNew)->status);
        // A state change at one release is the state at the other one.
        self::assertSame(200, $new->request('POST', $plugin . '/disable', $fromNew)->status);
        self::assertSame('disabled', $previous->request('GET', $plugin, $fromPrevious)->json()['state'] ?? null);
        self::assertSame(200, $previous->request('POST', $plugin . '/enable', $fromPrevious)->status);
        self::assertSame('enabled', $new->request('GET', $plugin, $fromNew)->json()['state'] ?? null);
        // The new release knows the idempotency key that the previous release stored.
        $again = self::register($new, $fromNew, self::PLUGIN, self::REGISTRATION);
        self::assertSame(self::idOf($new, $fromNew, self::PLUGIN), $again);
        // Each release takes a registration while the other one runs.
        self::register($new, $fromNew, 'upgrade/by-new', 'rolling-update-by-new');
        self::register($previous, $fromPrevious, 'upgrade/by-previous', 'rolling-update-by-previous');
        self::assertSame('healthy', $new->request('GET', '/v1/health')->json()['status'] ?? null);
        self::assertSame(200, $previous->request('GET', '/v1/health')->status);
    }

    public function testPreviousReleaseWorksAfterTheRollback(): void
    {
        $previous = new Runtime('operator');
        $operator = $previous->bearer('operator');
        $plugin = '/v1/plugins/' . self::idOf($previous, $operator, 'upgrade/by-new');

        self::assertSame(200, $previous->request('POST', $plugin . '/enable', $operator)->status);
        self::assertSame(200, $previous->request('POST', $plugin . '/disable', $operator)->status);
        self::assertSame(204, $previous->request('DELETE', $plugin, $operator)->status);
        self::register($previous, $operator, 'upgrade/after-rollback', 'rolling-update-after-rollback');
    }

    public function testNewReleaseWorksWithTheDataOfThePreviousOne(): void
    {
        $new = new Runtime('operator');
        $operator = $new->bearer('operator');
        $plugin = '/v1/plugins/' . self::idOf($new, $operator, self::PLUGIN);
        $withKey = $operator + ['Idempotency-Key' => 'rolling-update-disable'];

        self::assertSame('enabled', $new->request('GET', $plugin, $operator)->json()['state'] ?? null);
        $first = $new->request('POST', $plugin . '/disable', $withKey);
        $second = $new->request('POST', $plugin . '/disable', $withKey);
        self::assertSame([200, 200], [$first->status, $second->status], $second->body);
        self::assertSame('healthy', $new->request('GET', '/v1/health')->json()['status'] ?? null);
    }

    /**
     * @param array<string, string> $operator
     *
     * @return string the ID of the plugin of the response
     */
    private static function register(Runtime $runtime, array $operator, string $name, string $key): string
    {
        $response = $runtime->request('POST', '/v1/plugins', $operator + ['Idempotency-Key' => $key], [
            'name' => $name,
            'version' => '1.0.0',
            'base_url' => 'https://merchant.internal:8443',
            'manifest' => ['api' => 'v1'],
        ]);
        self::assertSame(201, $response->status, $response->body);

        return $response->text('id');
    }

    /**
     * @param array<string, string> $operator
     */
    private static function idOf(Runtime $runtime, array $operator, string $name): string
    {
        foreach ((array) ($runtime->request('GET', '/v1/plugins', $operator)->json()['data'] ?? []) as $plugin) {
            if (is_array($plugin) && ($plugin['name'] ?? null) === $name && is_string($plugin['id'] ?? null)) {
                return $plugin['id'];
            }
        }
        self::fail('No plugin has the name ' . $name . '.');
    }
}
