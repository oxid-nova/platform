<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Benchmark;

use OxidNova\Platform\Tests\Support\BenchmarkResult;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * What authentication adds to a request: the token lookup with the client certificate check, the scope
 * check and the audit log entry. Both requests go over the same mutual TLS connection, one after the other:
 *
 *   GET /v1/health                the contract demands no token; no audit entry
 *   GET /v1/plugins/{unknown}     token with the scope; one registry lookup; one audit entry
 *
 * The difference of the two 95th percentiles is more than authentication alone: it holds the registry
 * lookup too. Budget: not more than 5 ms (provisional, sprint 04). "bin/container-test.sh" puts 10,000
 * clients, 10,000 tokens and 1,000 enabled plugins into the registry before this suite. The caller is the
 * client of one of these plugins, so the token query also reads a plugin state (sprint 05).
 */
final class AuthOverheadBench extends TestCase
{
    private const int WARM_UP_REQUESTS = 200;
    private const int MEASURED_REQUESTS = 1000;
    private const float BUDGET_P95_MILLISECONDS = 5.0;

    public function testAuthenticationOverheadIsInsideTheBudget(): void
    {
        $runtime = new Runtime('bench-module');
        $bearer = $runtime->bearer('bench-module');
        for ($request = 0; $request < self::WARM_UP_REQUESTS; $request++) {
            self::pair($runtime, $bearer);
        }
        [$plain, $authenticated] = [[], []];
        do {
            [$plain[], $authenticated[]] = self::pair($runtime, $bearer);
        } while (count($plain) < self::MEASURED_REQUESTS);
        $added = self::p95($authenticated) - self::p95($plain);
        $report = sprintf(
            "\nAuthOverheadBench: %d pairs, p95 without token %.2f, with token %.2f, added %.2f ms; budget %.0f ms\n",
            self::MEASURED_REQUESTS,
            self::p95($plain),
            self::p95($authenticated),
            $added,
            self::BUDGET_P95_MILLISECONDS,
        );
        fwrite(STDERR, $report);

        // The compared value is the request with a token: the difference of two small numbers changes too
        // much from run to run. Its budget is the request without a token and the budget of the difference.
        $budget = self::p95($plain) + self::BUDGET_P95_MILLISECONDS;
        $failure = BenchmarkResult::record('AuthOverheadBench', self::p95($authenticated), 'ms', $budget);
        self::assertNull($failure, $report);
    }

    /**
     * @param array<string, string> $bearer
     *
     * @return array{float, float} milliseconds of the request without a token and of the request with one
     */
    private static function pair(Runtime $runtime, array $bearer): array
    {
        $health = $runtime->request('GET', '/v1/health');
        $lookup = $runtime->request('GET', '/v1/plugins/no-such-plugin', $bearer);
        self::assertSame([200, 404], [$health->status, $lookup->status]);

        return [$health->milliseconds, $lookup->milliseconds];
    }

    /**
     * @param non-empty-list<float> $durations
     */
    private static function p95(array $durations): float
    {
        sort($durations);

        return $durations[(int) ceil(count($durations) * 0.95) - 1];
    }
}
