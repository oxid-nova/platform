<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use Composer\InstalledVersions;
use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The running runtime image, through its public API. "bin/container-test.sh" checks what HTTP cannot show:
 * the user of the process, the read-only file system, the start order and the shutdown.
 */
final class RuntimeContainerTest extends TestCase
{
    public function testHealthOfTheRunningImageObeysTheContract(): void
    {
        $response = (new Runtime())->request('GET', '/v1/health');

        self::assertSame(200, $response->status, $response->body);
        self::assertSame('', Contract::violationsOfResponse('/v1/health', 'get', $response));
        self::assertSame('healthy', $response->json()['status'] ?? null);
    }

    public function testHealthNamesTheKernelOfTheLockFileAndNoDomainVersionWithoutADomainModule(): void
    {
        $health = (new Runtime())->request('GET', '/v1/health')->json();

        self::assertSame(InstalledVersions::getPrettyVersion('oxid-nova/kernel'), $health['kernel_version'] ?? null);
        self::assertSame(['v1'], $health['api_versions'] ?? null);
        self::assertArrayNotHasKey('domain_version', $health);
    }

    public function testUnknownPathIsAProblemDetailsResponseWithoutInternals(): void
    {
        $response = (new Runtime())->request('GET', '/v1/no-such-resource');

        self::assertSame(404, $response->status);
        self::assertSame('application/problem+json', $response->headers['content-type'] ?? null);
        self::assertSame('', Contract::violationsOfProblem($response));
        self::assertStringNotContainsString('trace', $response->body);
        self::assertStringNotContainsString('vendor', $response->body);
    }

    public function testMethodThatAnOperationDoesNotHaveIsRefusedWithTheAllowedMethods(): void
    {
        $response = (new Runtime())->request('POST', '/v1/health');

        self::assertSame(405, $response->status);
        self::assertSame('GET', $response->headers['allow'] ?? null);
        self::assertSame('', Contract::violationsOfProblem($response));
    }

    public function testImageDoesNotTellItsSoftwareVersions(): void
    {
        $response = (new Runtime())->request('GET', '/v1/health');

        self::assertArrayNotHasKey('x-powered-by', $response->headers);
    }

    public function testSameRequestToOneWorkerGivesTheSameResponseEachTime(): void
    {
        $runtime = new Runtime();
        $bodies = [];
        for ($request = 0; $request < 30; $request++) {
            $bodies[] = $runtime->request('GET', '/v1/health')->body;
        }

        self::assertCount(1, array_unique($bodies));
    }
}
