<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Delivery;

use OxidNova\Platform\Tests\Support\MerchantServer;
use PHPUnit\Framework\TestCase;

/**
 * The merchant application reads the catalog of the platform through the merchant SDK, with the API
 * client of its module (scope "catalog:read"). "bin/container-test.sh" wrote the test catalog.
 */
final class MerchantCatalogTest extends TestCase
{
    public function testMerchantApplicationShowsAProductOfThePlatform(): void
    {
        $product = MerchantServer::product('TEST-SHOE-42');

        self::assertSame([
            'sku' => 'TEST-SHOE-42',
            'active' => true,
            'name' => ['de' => 'Schuh, Größe 42', 'en' => 'Product TEST-SHOE-42'],
            'categories' => ['test-shoes', 'test-sneakers'],
            'updated_at' => '2026-12-02T10:00:00+00:00',
        ], $product);
    }

    public function testProductThatThePlatformDoesNotHaveIsNotFoundInTheApplication(): void
    {
        self::assertNull(MerchantServer::product('TEST-NO-SUCH-SKU'));
    }
}
