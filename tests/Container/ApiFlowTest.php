<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The calls of a merchant application against the running image, with real certificates.
 * "bin/container-test.sh" created two clients with the console command: "operator" (plugins:read,
 * plugins:write) and "reader" (plugins:read, catalog:read). The certificate "stranger" is signed by the certificate
 * authority, but no client owns it.
 */
final class ApiFlowTest extends TestCase
{
    public function testClientGetsATokenRegistersAPluginAndReadsTheRegistry(): void
    {
        $runtime = new Runtime('operator');
        $plugin = self::plugin();

        $tokenResponse = $runtime->requestToken('operator');
        self::assertSame(200, $tokenResponse->status, $tokenResponse->body);
        self::assertSame('', Contract::responseErrors('createToken', $tokenResponse));
        $bearer = ['Authorization' => 'Bearer ' . $tokenResponse->text('access_token')];

        $created = $runtime->request('POST', '/v1/plugins', $bearer, $plugin);
        self::assertSame(201, $created->status, $created->body);
        self::assertSame('', Contract::responseErrors('registerPlugin', $created));
        self::assertSame('installed', $created->json()['state']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $created->headers['x-request-id'] ?? '');

        $list = $runtime->request('GET', '/v1/plugins', $bearer);
        self::assertSame(200, $list->status);
        self::assertSame('', Contract::responseErrors('listPlugins', $list));
        self::assertContains($plugin['name'], array_column((array) $list->json()['data'], 'name'));

        $one = $runtime->request('GET', '/v1/plugins/' . $created->text('id'), $bearer);
        self::assertSame(200, $one->status);
        self::assertSame('', Contract::responseErrors('getPlugin', $one));
        self::assertSame($created->json() + ['queued_events' => 0], $one->json(), 'And the number of waiting events.');
    }

    public function testClientIdOfADifferentCertificateGetsNoToken(): void
    {
        $response = (new Runtime('reader'))->requestToken('operator');

        self::assertSame(401, $response->status);
        self::assertSame('', Contract::problemErrors($response));
    }

    public function testCertificateThatNoClientOwnsGetsNoToken(): void
    {
        $response = (new Runtime('stranger'))->requestToken('operator');

        self::assertSame(401, $response->status);
    }

    public function testCallWithoutATokenIsNotAuthenticated(): void
    {
        $response = (new Runtime('operator'))->request('GET', '/v1/plugins');

        self::assertSame(401, $response->status);
        self::assertSame('Bearer', $response->headers['www-authenticate'] ?? null);
    }

    public function testTokenWithoutTheScopeIsForbidden(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('POST', '/v1/plugins', $runtime->bearer('reader'), self::plugin());

        self::assertSame(403, $response->status);
        self::assertSame('', Contract::problemErrors($response));
    }

    public function testTokenOfAnotherClientIsNotAcceptedWithADifferentCertificate(): void
    {
        $bearer = (new Runtime('operator'))->bearer('operator');

        $response = (new Runtime('reader'))->request('GET', '/v1/plugins', $bearer);

        self::assertSame(401, $response->status);
    }

    /**
     * The kernel reads the fingerprint from a server variable that the web server sets. A request header
     * with the same name must have no effect.
     */
    public function testRequestHeaderCannotGiveTheFingerprintOfAnotherClient(): void
    {
        $operator = (string) file_get_contents(Runtime::certificateFile('operator.pem'));
        $fingerprint = (string) openssl_x509_fingerprint($operator, 'sha256');
        $spoof = ['TLS_CLIENT_FINGERPRINT' => $fingerprint, 'Tls-Client-Fingerprint' => $fingerprint];

        $response = (new Runtime('stranger'))
            ->request('POST', '/v1/oauth/token', $spoof, 'grant_type=client_credentials&client_id=operator');

        self::assertSame(401, $response->status);
    }

    public function testOperationThatIsNotImplementedIsProtectedAndAnswers501(): void
    {
        $operator = new Runtime('operator');
        $reader = new Runtime('reader');

        $withoutScope = $operator->request('GET', '/v1/products', $operator->bearer('operator'));
        $withScope = $reader->request('GET', '/v1/products', $reader->bearer('reader'));

        self::assertSame(403, $withoutScope->status);
        self::assertSame(501, $withScope->status);
        self::assertSame('', Contract::problemErrors($withScope));
    }

    /**
     * @return array{name: string, version: string, base_url: string, manifest: array<string, mixed>}
     */
    private static function plugin(): array
    {
        return [
            'name' => 'acme/container-test-' . bin2hex(random_bytes(4)),
            'version' => '1.0.0',
            'base_url' => 'https://merchant.internal:8443',
            'events_endpoint' => '/events',
            'manifest' => ['api' => 'v1', 'events' => ['order.created@1']],
        ];
    }
}
