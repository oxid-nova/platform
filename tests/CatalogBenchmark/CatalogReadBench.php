<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\CatalogBenchmark;

use DateTimeImmutable;
use OxidNova\Platform\Tests\Support\BenchmarkResult;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The read operations of the catalog on a catalog of 2,000,000 products and 20,000 categories (sprint 10,
 * story C-6). Measured through HTTP against the running image, one request after the other, with the
 * authentication of each request.
 *
 * Budgets (provisional; the architecture document gives no number for the read API): one product by SKU
 * p95 not more than 20 ms; a page of 100 products p95 not more than 50 ms, for the first page, a page near
 * the end, the page of a category, and the first page and a page near the end of the products that changed
 * since a time.
 */
final class CatalogReadBench extends TestCase
{
    private const int PRODUCTS = 2_000_000;
    private const float PRODUCT_BUDGET = 20.0;
    private const float PAGE_BUDGET = 50.0;

    public function testOneProductBySkuIsInsideTheBudget(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        mt_srand(10);
        $durations = [];
        // The first 200 requests warm the workers and the database.
        for ($request = 0; $request < 1200; $request++) {
            $response = $runtime->request('GET', '/v1/products/BENCH-' . mt_rand(1, self::PRODUCTS), $operator);
            self::assertSame(200, $response->status, $response->body);
            $durations[] = $response->milliseconds;
        }
        $durations = array_slice($durations, 200);
        self::assertNotEmpty($durations);
        $p95 = self::percentile($durations, 95);
        $report = sprintf(
            "\nCatalogProductBench: 1000 products by SKU of %d, p50 %.2f, p95 %.2f, max %.2f ms;"
                . " budget p95 %.0f ms\n",
            self::PRODUCTS,
            self::percentile($durations, 50),
            $p95,
            max($durations),
            self::PRODUCT_BUDGET,
        );
        fwrite(STDERR, $report);

        self::assertNull(BenchmarkResult::record('CatalogProductBench', $p95, 'ms', self::PRODUCT_BUDGET), $report);
    }

    public function testPageOf100ProductsIsInsideTheBudget(): void
    {
        // A client never makes a cursor. The benchmark does, to measure a page near the end of the list
        // without a walk through 20,000 pages.
        $nearTheEnd = rtrim(strtr(base64_encode('{"id":' . (self::PRODUCTS - 1000) . '}'), '+/', '-_'), '=');
        $pages = [
            'first' => '/v1/products?limit=100',
            'near the end' => '/v1/products?limit=100&cursor=' . $nearTheEnd,
            'category' => '/v1/products?limit=100&category=bench-10000',
            'changed' => '/v1/products?limit=100&updated_since=' . rawurlencode('2026-06-01T00:00:00+00:00'),
            'changed, near the end' => '/v1/products?limit=100&updated_since='
                . rawurlencode('2026-01-01T00:00:00+00:00') . '&cursor=' . self::cursorOfTheChangeList(),
        ];
        $p95 = [];
        foreach ($pages as $kind => $path) {
            $p95[$kind] = self::p95OfThePage($path);
        }
        $report = "\nCatalogPageBench: page of 100 products, p95";
        foreach ($p95 as $kind => $milliseconds) {
            $report .= sprintf(' %s %.2f,', $kind, $milliseconds);
        }
        $report = rtrim($report, ',') . sprintf(' ms; budget p95 %.0f ms' . "\n", self::PAGE_BUDGET);
        fwrite(STDERR, $report);

        self::assertNull(BenchmarkResult::record('CatalogPageBench', max($p95), 'ms', self::PAGE_BUDGET), $report);
    }

    /**
     * The seed gives the products update times that are 10 seconds apart, from 2026-01-01. The cursor is
     * the place of the product 1,000 before the last one.
     */
    private static function cursorOfTheChangeList(): string
    {
        $time = (new DateTimeImmutable('2026-01-01 00:00:00 UTC'))
            ->modify(sprintf('+%d seconds', (self::PRODUCTS - 1000) * 10))
            ->format('Y-m-d H:i:s');

        return rtrim(strtr(base64_encode('{"id":1,"at":"' . $time . '"}'), '+/', '-_'), '=');
    }

    /**
     * @param non-empty-string $path
     */
    private static function p95OfThePage(string $path): float
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $durations = [];
        // The first 20 requests warm the workers and the database.
        for ($request = 0; $request < 220; $request++) {
            $response = $runtime->request('GET', $path, $operator);
            self::assertSame(200, $response->status, $response->body);
            self::assertCount(100, (array) ($response->json()['data'] ?? null), $path);
            $durations[] = $response->milliseconds;
        }
        $durations = array_slice($durations, 20);
        self::assertNotEmpty($durations);

        return self::percentile($durations, 95);
    }

    /**
     * @param non-empty-list<float> $durations
     */
    private static function percentile(array $durations, int $percent): float
    {
        sort($durations);

        return $durations[(int) ceil(count($durations) * $percent / 100) - 1];
    }
}
