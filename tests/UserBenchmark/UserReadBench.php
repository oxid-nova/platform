<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\UserBenchmark;

use OxidNova\Platform\Tests\Support\BenchmarkResult;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The operation "getCustomer" on 5,000,000 users with 10,000,000 addresses and 1,000 groups (sprint 11,
 * story U-7). Measured through HTTP against the running image, one request after the other, with the
 * authentication of each request and the check of the parameters against the contract.
 *
 * Budget (provisional; the architecture document gives no number for the read API): one customer by ID
 * p95 not more than 20 ms.
 */
final class UserReadBench extends TestCase
{
    private const int USERS = 5_000_000;
    private const float BUDGET = 20.0;

    public function testOneCustomerByIdIsInsideTheBudget(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        mt_srand(11);
        $durations = [];
        // The first 200 requests warm the workers and the database.
        for ($request = 0; $request < 1200; $request++) {
            // The seed gives the user i the MD5 text of i as its public ID.
            $id = md5((string) mt_rand(1, self::USERS));
            $response = $runtime->request('GET', '/v1/customers/' . $id, $operator);
            self::assertSame(200, $response->status, $response->body);
            self::assertCount(2, (array) ($response->json()['addresses'] ?? null));
            $durations[] = $response->milliseconds;
        }
        $durations = array_slice($durations, 200);
        self::assertNotEmpty($durations);
        sort($durations);
        $p95 = $durations[(int) ceil(count($durations) * 95 / 100) - 1];
        $report = sprintf(
            "\nUserReadBench: 1000 customers by ID of %d, p50 %.2f, p95 %.2f, max %.2f ms; budget p95 %.0f ms\n",
            self::USERS,
            $durations[(int) ceil(count($durations) * 50 / 100) - 1],
            $p95,
            max($durations),
            self::BUDGET,
        );
        fwrite(STDERR, $report);

        self::assertNull(BenchmarkResult::record('UserReadBench', $p95, 'ms', self::BUDGET), $report);
    }
}
