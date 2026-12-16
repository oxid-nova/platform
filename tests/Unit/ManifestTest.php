<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The decisions that hold for every oxid-nova package: proprietary licence, PHP 8.4 as the minimum,
 * and the shared quality gate as a development requirement.
 */
final class ManifestTest extends TestCase
{
    public function testManifestObeysThePackageDecisions(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);

        self::assertIsArray($manifest);
        self::assertSame('oxid-nova/platform', $manifest['name'] ?? null);
        self::assertSame('proprietary', $manifest['license'] ?? null);
        self::assertSame(['php' => '^8.4'], array_intersect_key((array) ($manifest['require'] ?? []), ['php' => '']));
        self::assertArrayHasKey('oxid-nova/quality', (array) ($manifest['require-dev'] ?? []));
    }
}
