# Recorded benchmark values

One file for each benchmark, engine and transport. `value` is the highest result of the CI runs of the
release (GitHub Actions, `ubuntu-latest`); a smaller value is better. With `BENCHMARK_COMPARE=1` (CI only) a
result of more than 125 % of the recorded value fails. The budget of a benchmark is in its test, not here.

After a release, or after a wanted change of a result: take the files of the artifact `benchmarks` of the
CI run (`gh run download <run> -n benchmarks`) and record the highest value of at least two runs.
The values of a developer machine are not comparable. Do not record them.
