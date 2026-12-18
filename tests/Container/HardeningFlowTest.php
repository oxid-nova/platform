<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\Runtime;
use OxidNova\PlatformContracts\Api\MerchantApi;
use PHPUnit\Framework\TestCase;

/**
 * The hardening of sprint 09, through the public API of the running image: the request body limit, one
 * effect for two equal requests at the same time, the disable guard and the export of the audit log.
 */
final class HardeningFlowTest extends TestCase
{
    private const int LIMIT = 1_048_576;

    public function testRequestBodyAboveTheLimitIsRefusedWithProblemDetails(): void
    {
        $runtime = new Runtime('operator');
        $headers = $runtime->bearer('operator') + ['Content-Type' => 'application/json'];

        $response = $runtime->request('POST', '/v1/plugins', $headers, str_repeat('a', self::LIMIT + 1));

        self::assertSame(413, $response->status, substr($response->body, 0, 200));
        self::assertStringStartsWith('application/problem+json', $response->headers['content-type'] ?? '');
        self::assertSame('', Contract::responseErrors('registerPlugin', $response));
    }

    /**
     * A body that is sent in chunks names no length: the platform counts what it reads.
     */
    public function testRequestBodyInChunksAboveTheLimitIsRefused(): void
    {
        $runtime = new Runtime('operator');
        $headers = $runtime->bearer('operator')
            + ['Content-Type' => 'application/json', 'Transfer-Encoding' => 'chunked'];

        $response = $runtime->request('POST', '/v1/plugins', $headers, str_repeat('a', self::LIMIT + 1));

        self::assertSame(413, $response->status, substr($response->body, 0, 200));
    }

    /**
     * A body of the largest permitted size reaches the kernel, which refuses it because it is not JSON.
     */
    public function testRequestBodyOfTheLimitReachesTheKernel(): void
    {
        $runtime = new Runtime('operator');
        $headers = $runtime->bearer('operator') + ['Content-Type' => 'application/json'];

        $response = $runtime->request('POST', '/v1/plugins', $headers, str_repeat('a', self::LIMIT));

        self::assertSame(422, $response->status, substr($response->body, 0, 200));
    }

    /**
     * Without a key the second request is a conflict (LifecycleFlowTest). With one key the second request
     * waits for the first one and gets its result. A race does not show in each run, so the test repeats it.
     */
    public function testTwoNodesWithOneIdempotencyKeyMakeOneChangeAndGiveOneResult(): void
    {
        $nodeA = new Runtime('operator');
        $nodeB = new Runtime('operator', Runtime::NODE_B);
        $operator = $nodeA->bearer('operator');
        for ($round = 1; $round <= 10; $round++) {
            $enable = '/v1/plugins/' . self::register($nodeA, $operator, 'acme/replay-' . $round) . '/enable';
            $headers = $operator + ['Idempotency-Key' => bin2hex(random_bytes(12))];

            $responses = Runtime::atTheSameTime($nodeA, $nodeB, 'POST', [$enable, $enable], $headers);

            self::assertSame([200, 200], [$responses[0]->status, $responses[1]->status], $responses[1]->body);
            self::assertSame($responses[0]->body, $responses[1]->body);
            self::assertSame('', Contract::responseErrors('enablePlugin', $responses[1]));
        }
    }

    public function testOnlyEnabledHandlerOfAClosedHookIsNotDisabled(): void
    {
        $runtime = new Runtime('operator');
        $operator = $runtime->bearer('operator');
        $hooks = [['hook' => 'payment.capture@1', 'endpoint' => '/hooks/payment/capture']];
        $plugin = '/v1/plugins/' . self::register($runtime, $operator, 'acme/capture', $hooks);
        $runtime->request('POST', $plugin . '/enable', $operator);

        $response = $runtime->request('POST', $plugin . '/disable', $operator);

        self::assertSame(409, $response->status, $response->body);
        self::assertSame('', Contract::responseErrors('disablePlugin', $response));
        self::assertSame('enabled', $runtime->request('GET', $plugin, $operator)->json()['state'] ?? null);
    }

    public function testAuditLogIsExportedInPagesAsLinesOfTheContract(): void
    {
        $runtime = new Runtime('auditor');
        $auditor = $runtime->bearer('auditor');

        $first = $runtime->request('GET', '/v1/audit-log?limit=5', $auditor);
        $cursor = $first->headers['x-next-cursor'] ?? '';
        $second = $runtime->request('GET', '/v1/audit-log?limit=5&cursor=' . $cursor, $auditor);

        self::assertSame([200, 200], [$first->status, $second->status], $first->body . $second->body);
        self::assertStringStartsWith('application/x-ndjson', $first->headers['content-type'] ?? '');
        $lines = [...self::linesOf($first->body), ...self::linesOf($second->body)];
        self::assertCount(10, array_unique($lines));
        $contract = MerchantApi::version1();
        foreach ($lines as $line) {
            self::assertSame([], $contract->responseErrors('exportAuditLog', 200, json_decode($line, false)));
        }
    }

    public function testClientWithoutTheScopeGetsNoAuditLog(): void
    {
        $runtime = new Runtime('operator');

        $response = $runtime->request('GET', '/v1/audit-log', $runtime->bearer('operator'));

        self::assertSame(403, $response->status);
        self::assertSame('', Contract::responseErrors('exportAuditLog', $response));
    }

    /**
     * @return list<string>
     */
    private static function linesOf(string $body): array
    {
        return array_values(array_filter(explode("\n", $body), static fn (string $line): bool => $line !== ''));
    }

    /**
     * @param array<string, string> $operator
     * @param list<array<string, string>> $hooks
     *
     * @return string the ID of the new plugin
     */
    private static function register(Runtime $runtime, array $operator, string $name, array $hooks = []): string
    {
        $response = $runtime->request('POST', '/v1/plugins', $operator, [
            'name' => $name,
            'version' => '1.0.0',
            'base_url' => 'https://merchant.internal:8443',
            'manifest' => ['api' => 'v1', 'hooks' => $hooks],
        ]);
        self::assertSame(201, $response->status, $response->body);

        return $response->text('id');
    }
}
