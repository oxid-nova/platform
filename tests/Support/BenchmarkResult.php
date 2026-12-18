<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use RuntimeException;

/**
 * The result of one benchmark on one database engine and one transport of the event bus. A smaller value
 * is better. The result is a file, so that a run can be compared with the recorded value of the last
 * release ("tests/Benchmark/recorded").
 */
final readonly class BenchmarkResult
{
    /** A result of more than this part of the recorded value is a regression (owner decision 2026-12-18). */
    private const float TOLERANCE = 1.25;

    public function __construct(
        public string $name,
        public string $engine,
        public string $transport,
        public float $value,
        public string $unit,
        public float $budget,
    ) {
    }

    /**
     * The result of a benchmark of this run: it is written into the result folder of the run and, in CI,
     * compared with the recorded value.
     *
     * @return string|null why the result is not accepted; null when it is accepted
     */
    public static function record(string $name, float $value, string $unit, float $budget): ?string
    {
        $result = new self($name, Runtime::engine(), Runtime::transport(), $value, $unit, $budget);
        $result->write(Runtime::benchmarkResults());

        return $result->failure(Runtime::recordedBenchmarks());
    }

    public function write(string $directory): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION;
        $content = json_encode(get_object_vars($this), $flags) . "\n";
        if (file_put_contents($directory . '/' . $this->fileName(), $content) === false) {
            throw new RuntimeException('Cannot write the benchmark result into ' . $directory);
        }
    }

    /**
     * @param string|null $recordedDirectory the folder of the recorded values; null: no comparison
     *
     * @return string|null why the result is not accepted; null when it is accepted
     */
    public function failure(?string $recordedDirectory): ?string
    {
        if ($this->value > $this->budget) {
            $text = '%s: %.2f %s is above the budget %.2f %s.';

            return sprintf($text, $this->name, $this->value, $this->unit, $this->budget, $this->unit);
        }
        if ($recordedDirectory === null) {
            return null;
        }
        $recorded = $this->recordedIn($recordedDirectory);
        if ($this->value <= $recorded * self::TOLERANCE) {
            return null;
        }

        return sprintf(
            '%s: %.2f %s is more than %d %% of the recorded %.2f %s (%s).',
            $this->name,
            $this->value,
            $this->unit,
            (int) round(self::TOLERANCE * 100),
            $recorded,
            $this->unit,
            $this->fileName(),
        );
    }

    private function recordedIn(string $directory): float
    {
        $file = $directory . '/' . $this->fileName();
        $recorded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $value = is_array($recorded) ? ($recorded['value'] ?? null) : null;
        if (!is_int($value) && !is_float($value)) {
            throw new RuntimeException('No recorded value: ' . $file . ' is missing or holds no "value".');
        }

        return (float) $value;
    }

    private function fileName(): string
    {
        return sprintf('%s.%s.%s.json', $this->name, $this->engine, $this->transport);
    }
}
