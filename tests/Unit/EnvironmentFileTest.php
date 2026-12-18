<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * An ".env.dist" file names every variable that its reader takes from the environment, and no other
 * (engineering requirements, "Secrets"; requirements review after sprint 05, finding F-3).
 */
final class EnvironmentFileTest extends TestCase
{
    public function testDeploymentFileNamesExactlyTheVariablesOfTheComposeFile(): void
    {
        $read = self::found('/\$\{([A-Z][A-Z0-9_]+)[:}]/', 'deploy/compose.yaml');

        self::assertGreaterThan(6, count($read));
        self::assertSame($read, self::named('deploy/.env.dist'));
    }

    /**
     * The scripts take a variable of the caller with a default ("${NAME:-default}"); the test suites read
     * the settings that "bin/container-test.sh" gives them.
     */
    public function testPackageFileNamesExactlyTheVariablesOfTheScriptsAndTheTests(): void
    {
        $read = [
            ...self::found('/\$\{([A-Z][A-Z0-9_]+):-/', 'bin/build-image.sh'),
            ...self::found('/\$\{([A-Z][A-Z0-9_]+):-/', 'bin/pre-commit-check.sh'),
            ...self::found('/\$\{((?:MERCHANT|BENCHMARK)_[A-Z0-9_]+):-/', 'bin/container-test.sh'),
            ...self::found("/'(PLATFORM_[A-Z0-9_]+)'/", 'tests/Support/Runtime.php'),
        ];
        sort($read);

        self::assertGreaterThan(6, count($read));
        self::assertSame($read, self::named('.env.dist'));
    }

    /**
     * @return list<string> the variables that the file names, also in a comment line, in the order of the names
     */
    private static function named(string $file): array
    {
        return self::found('/^#?\s?([A-Z][A-Z0-9_]+)=/m', $file);
    }

    /**
     * @param non-empty-string $pattern
     *
     * @return list<string> the first group of each match in the file, each value one time, in the order of the names
     */
    private static function found(string $pattern, string $file): array
    {
        preg_match_all($pattern, (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file), $matches);
        $values = array_values(array_unique($matches[1]));
        sort($values);

        return $values;
    }
}
