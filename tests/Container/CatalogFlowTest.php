<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use Composer\InstalledVersions;
use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The first domain module in the running image (sprint 10): the catalog operations of the public API,
 * against the contract. "bin/container-test.sh" writes the rows of "tests/Container/catalog.sql" before
 * the suite.
 */
final class CatalogFlowTest extends TestCase
{
    public function testHealthNamesTheDomainVersionOfTheLockFile(): void
    {
        $response = (new Runtime())->request('GET', '/v1/health');

        self::assertSame('', Contract::responseErrors('getHealth', $response));
        $version = InstalledVersions::getPrettyVersion('oxid-nova/domain-catalog');
        self::assertSame($version, $response->json()['domain_version'] ?? null);
    }

    public function testProductObeysTheContractAndHasItsValues(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('GET', '/v1/products/TEST-SHOE-42', $runtime->bearer('reader'));

        self::assertSame(200, $response->status, $response->body);
        self::assertSame('', Contract::responseErrors('getProduct', $response));
        $product = $response->json();
        self::assertSame('TEST-SHOE', $product['parent_sku'] ?? null);
        self::assertSame(['de' => 'Schuh, Größe 42', 'en' => 'Product TEST-SHOE-42'], $product['name'] ?? null);
        self::assertSame(['test-shoes', 'test-sneakers'], $product['categories'] ?? null);
        self::assertSame(['colors' => ['black', 'white'], 'size' => 42], $product['attributes'] ?? null);
        self::assertSame('2026-12-02T10:00:00+00:00', $product['updated_at'] ?? null);
    }

    /**
     * A product without attributes has an empty JSON object, not an empty list: the contract says "object".
     * A product without a description has no field "description": a localized text has one language or more.
     */
    public function testProductWithoutOptionalValuesObeysTheContract(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('GET', '/v1/products/TEST-SOCK', $runtime->bearer('reader'));

        self::assertSame('', Contract::responseErrors('getProduct', $response));
        self::assertStringContainsString('"attributes":{}', $response->body);
        self::assertArrayNotHasKey('description', $response->json());
        self::assertFalse($response->json()['active'] ?? null);
    }

    public function testUnknownProductIsAProblemWithStatus404(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('GET', '/v1/products/TEST-NO-SUCH-SKU', $runtime->bearer('reader'));

        self::assertSame(404, $response->status);
        self::assertSame('', Contract::responseErrors('getProduct', $response));
    }

    public function testPagesOfACategoryGiveEachProductOneTime(): void
    {
        $runtime = new Runtime('reader');
        $reader = $runtime->bearer('reader');
        $skus = [];
        $path = '/v1/products?category=test-shoes&limit=2';
        $cursor = '';
        $pages = 0;
        while (is_string($cursor) && $pages < 5) {
            $response = $runtime->request('GET', $path . ($cursor === '' ? '' : '&cursor=' . $cursor), $reader);
            self::assertSame(200, $response->status, $response->body);
            self::assertSame('', Contract::responseErrors('listProducts', $response));
            $skus = [...$skus, ...array_column((array) ($response->json()['data'] ?? []), 'sku')];
            $cursor = $response->json()['next_cursor'] ?? null;
            $pages++;
        }

        self::assertSame(['TEST-SHOE', 'TEST-SHOE-42', 'TEST-SHOE-43'], $skus);
        self::assertSame([2, null], [$pages, $cursor], 'Two pages; the last one has no cursor.');
    }

    public function testProductsThatChangedSinceATime(): void
    {
        $runtime = new Runtime('reader');
        $path = '/v1/products?updated_since=' . rawurlencode('2026-12-04T10:00:00+00:00');

        $response = $runtime->request('GET', $path, $runtime->bearer('reader'));

        self::assertSame('', Contract::responseErrors('listProducts', $response));
        $skus = array_column((array) ($response->json()['data'] ?? []), 'sku');
        self::assertSame(['TEST-SOCK', 'TEST-LACES'], array_values(array_filter(
            $skus,
            static fn (mixed $sku): bool => is_string($sku) && str_starts_with($sku, 'TEST-'),
        )));
    }

    public function testRequestThatIsNotValidIsAProblemWithStatus400(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('GET', '/v1/products?limit=501', $runtime->bearer('reader'));

        self::assertSame(400, $response->status);
        self::assertSame('', Contract::responseErrors('listProducts', $response));
        self::assertStringContainsString('limit', $response->body);
    }

    public function testCategoriesObeyTheContract(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('GET', '/v1/categories?limit=500', $runtime->bearer('reader'));

        self::assertSame(200, $response->status, $response->body);
        self::assertSame('', Contract::responseErrors('listCategories', $response));
        $categories = array_column((array) ($response->json()['data'] ?? []), null, 'key');
        self::assertSame([
            'key' => 'test-sneakers',
            'parent_key' => 'test-shoes',
            'name' => ['en' => 'Category test-sneakers'],
            'position' => 2,
        ], $categories['test-sneakers'] ?? null);
    }

    public function testClientWithoutTheScopeGetsNoProduct(): void
    {
        $runtime = new Runtime('auditor');

        $response = $runtime->request('GET', '/v1/products/TEST-SHOE-42', $runtime->bearer('auditor'));

        self::assertSame(403, $response->status);
        self::assertSame('', Contract::responseErrors('getProduct', $response));
    }

    public function testBothNodesGiveTheSameProduct(): void
    {
        $nodeA = new Runtime('reader');
        $nodeB = new Runtime('reader', Runtime::NODE_B);
        $reader = $nodeA->bearer('reader');

        $first = $nodeA->request('GET', '/v1/products/TEST-SHOE-42', $reader);
        $second = $nodeB->request('GET', '/v1/products/TEST-SHOE-42', $reader);

        self::assertSame(200, $second->status, $second->body);
        self::assertSame($first->body, $second->body);
    }
}
