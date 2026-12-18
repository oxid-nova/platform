<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Benchmark;

use OxidNova\Platform\Tests\Support\BenchmarkResult;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * Kernel overhead of one request in worker mode: routing, container, one database round trip (the health
 * check), JSON response. Measured through HTTP against the running image, one request after the other.
 *
 * Budget: p95 not more than 20 ms. The value is provisional: the architecture document leaves the kernel
 * overhead open (open item O-06). The run also sends more requests than one worker serves before it restarts, so that
 * "bin/container-test.sh" can count the kernel boots in the container log.
 */
final class KernelOverheadBench extends TestCase
{
    private const int WARM_UP_REQUESTS = 200;
    private const int MEASURED_REQUESTS = 1000;
    private const float BUDGET_P95_MILLISECONDS = 20.0;

    public function testKernelOverheadIsInsideTheBudget(): void
    {
        $runtime = new Runtime();
        for ($request = 0; $request < self::WARM_UP_REQUESTS; $request++) {
            $runtime->request('GET', '/v1/health');
        }
        $durations = [];
        for ($request = 0; $request < self::MEASURED_REQUESTS; $request++) {
            $response = $runtime->request('GET', '/v1/health');
            self::assertSame(200, $response->status);
            $durations[] = $response->milliseconds;
        }
        sort($durations);
        $p95 = self::percentile($durations, 95);
        $report = sprintf(
            "\nKernelOverheadBench: %d requests, p50 %.2f, p95 %.2f, p99 %.2f, max %.2f ms; budget p95 %.0f ms\n",
            self::MEASURED_REQUESTS,
            self::percentile($durations, 50),
            $p95,
            self::percentile($durations, 99),
            (float) end($durations),
            self::BUDGET_P95_MILLISECONDS,
        );
        fwrite(STDERR, $report);

        $failure = BenchmarkResult::record('KernelOverheadBench', $p95, 'ms', self::BUDGET_P95_MILLISECONDS);
        self::assertNull($failure, $report);
    }

    /**
     * @param non-empty-list<float> $sorted
     */
    private static function percentile(array $sorted, int $percent): float
    {
        return $sorted[(int) ceil(count($sorted) * $percent / 100) - 1];
    }
}
