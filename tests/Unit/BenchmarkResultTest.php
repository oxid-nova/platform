<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Unit;

use OxidNova\Platform\Tests\Support\BenchmarkResult;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A benchmark writes its result as a file, and CI compares it with the recorded value of the last release
 * (sprint 09, story H-4; requirements review after sprint 05, finding F-11). Owner decision 2026-12-18: a
 * result of more than 125 % of the recorded value fails, and a result above the budget fails always.
 */
final class BenchmarkResultTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/benchmark-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/recorded', 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach ([...self::filesIn($this->directory), ...self::filesIn($this->directory . '/recorded')] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/recorded');
        rmdir($this->directory);
    }

    public function testResultIsWrittenAsAFile(): void
    {
        self::resultOf(1.5)->write($this->directory);

        $file = $this->directory . '/KernelOverheadBench.postgresql.amqp.json';
        self::assertSame(
            [
                'name' => 'KernelOverheadBench',
                'engine' => 'postgresql',
                'transport' => 'amqp',
                'value' => 1.5,
                'unit' => 'ms',
                'budget' => 20.0,
            ],
            json_decode((string) file_get_contents($file), true),
        );
    }

    public function testResultInsideTheToleranceOfTheRecordedValuePasses(): void
    {
        $this->record(2.0);

        self::assertNull(self::resultOf(2.5)->failure($this->directory . '/recorded'));
        self::assertNull(self::resultOf(0.4)->failure($this->directory . '/recorded'));
    }

    public function testResultAboveTheToleranceIsARegression(): void
    {
        $this->record(2.0);

        $failure = self::resultOf(2.51)->failure($this->directory . '/recorded');

        self::assertIsString($failure);
        self::assertStringContainsString('2.51 ms', $failure);
        self::assertStringContainsString('recorded 2.00 ms', $failure);
    }

    public function testResultAboveTheBudgetFailsAlsoWithoutAComparison(): void
    {
        $failure = self::resultOf(20.5)->failure(null);

        self::assertIsString($failure);
        self::assertStringContainsString('budget 20.00 ms', $failure);
    }

    public function testResultInsideTheBudgetPassesWithoutAComparison(): void
    {
        self::assertNull(self::resultOf(19.0)->failure(null));
    }

    /**
     * A comparison without a recorded value is not a pass: a new benchmark records its value first.
     */
    public function testComparisonWithoutARecordedValueFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('KernelOverheadBench.postgresql.amqp.json');

        self::resultOf(1.0)->failure($this->directory . '/recorded');
    }

    /**
     * @return list<string>
     */
    private static function filesIn(string $directory): array
    {
        return glob($directory . '/*.json') ?: [];
    }

    private function record(float $value): void
    {
        self::resultOf($value)->write($this->directory . '/recorded');
    }

    private static function resultOf(float $value): BenchmarkResult
    {
        return new BenchmarkResult('KernelOverheadBench', 'postgresql', 'amqp', $value, 'ms', 20.0);
    }
}
