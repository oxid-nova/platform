<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use Composer\InstalledVersions;
use OxidNova\Platform\Tests\Support\Contract;
use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The user module in the running image (sprint 11): the operation "getCustomer" of the public API, against
 * the contract. "bin/container-test.sh" writes the rows of "tests/Container/users.sql" before the suite.
 */
final class UserFlowTest extends TestCase
{
    private const string ADA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaa0001';
    private const string PLAIN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaa0002';

    /**
     * All domain packages of a runtime have one version: it is the "domain_version" of the health answer.
     */
    public function testDomainModulesOfTheImageHaveOneVersion(): void
    {
        $response = (new Runtime())->request('GET', '/v1/health');

        $user = InstalledVersions::getPrettyVersion('oxid-nova/domain-user');
        self::assertSame(InstalledVersions::getPrettyVersion('oxid-nova/domain-catalog'), $user);
        self::assertSame($user, $response->json()['domain_version'] ?? null);
    }

    public function testCustomerObeysTheContractAndHasItsValues(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('GET', '/v1/customers/' . self::ADA, $runtime->bearer('reader'));

        self::assertSame(200, $response->status, $response->body);
        self::assertSame('', Contract::responseErrors('getCustomer', $response));
        $customer = $response->json();
        self::assertSame(
            [self::ADA, 'TEST-ERP-1', 'test.ada@example.com', 'Ada', 'Müller', 'Acme GmbH', 'DE123456789'],
            [
                $customer['id'] ?? null,
                $customer['external_id'] ?? null,
                $customer['email'] ?? null,
                $customer['first_name'] ?? null,
                $customer['last_name'] ?? null,
                $customer['company'] ?? null,
                $customer['vat_id'] ?? null,
            ],
        );
        self::assertSame(
            ['test-b2b', 'wholesale', true],
            [$customer['customer_group'] ?? null, $customer['price_list'] ?? null, $customer['active'] ?? null],
        );
        self::assertSame([
            [
                'first_name' => 'Ada',
                'last_name' => 'Müller',
                'street' => 'Hauptstraße 1',
                'postal_code' => '79098',
                'city' => 'Freiburg',
                'region' => 'BW',
                'country' => 'DE',
                'phone' => '+49 761 1234',
            ],
            [
                'last_name' => 'Müller',
                'company' => 'Acme GmbH',
                'street' => 'Factory Road 5',
                'street_2' => 'Gate 2',
                'postal_code' => '1010',
                'city' => 'Wien',
                'country' => 'AT',
                'vat_id' => 'ATU12345678',
            ],
        ], $customer['addresses'] ?? null);
    }

    /**
     * A value that the customer does not have is left out; "external_id" is null; no address is an empty list.
     */
    public function testCustomerWithoutOptionalValuesObeysTheContract(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('GET', '/v1/customers/' . self::PLAIN, $runtime->bearer('reader'));

        self::assertSame('', Contract::responseErrors('getCustomer', $response));
        self::assertSame([
            'id' => self::PLAIN,
            'external_id' => null,
            'email' => 'test.plain@example.com',
            'last_name' => 'Plain',
            'active' => false,
            'addresses' => [],
        ], $response->json());
    }

    /**
     * No answer of the API shows the hash of a password.
     */
    public function testAnswerHasNoPasswordField(): void
    {
        $runtime = new Runtime('reader');

        $response = $runtime->request('GET', '/v1/customers/' . self::ADA, $runtime->bearer('reader'));

        self::assertStringNotContainsString('password', $response->body);
    }

    public function testUnknownCustomerIsAProblemWithStatus404(): void
    {
        $runtime = new Runtime('reader');
        $reader = $runtime->bearer('reader');

        foreach (['aaaaaaaaaaaaaaaaaaaaaaaaaaaa9999', 'test.ada@example.com', '1'] as $id) {
            $response = $runtime->request('GET', '/v1/customers/' . rawurlencode($id), $reader);

            self::assertSame(404, $response->status, $id);
            self::assertSame('', Contract::problemErrors($response));
        }
    }

    /**
     * The client "auditor" has the scope "audit:read" only.
     */
    public function testClientWithoutTheScopeGetsNoCustomer(): void
    {
        $runtime = new Runtime('auditor');

        $response = $runtime->request('GET', '/v1/customers/' . self::ADA, $runtime->bearer('auditor'));

        self::assertSame(403, $response->status, $response->body);
        self::assertSame('', Contract::problemErrors($response));
        self::assertStringNotContainsString('example.com', $response->body);
    }

    public function testRequestWithoutATokenGetsNoCustomer(): void
    {
        $response = (new Runtime('reader'))->request('GET', '/v1/customers/' . self::ADA);

        self::assertSame(401, $response->status);
    }

    /**
     * The kernel checks the parameters of a request against the contract before the module runs (sprint 11):
     * a SKU has 64 characters at most, and the largest page of the audit export has 500 entries.
     */
    public function testParameterThatTheContractRefusesIsAProblemWithStatus400(): void
    {
        $reader = new Runtime('reader');
        $auditor = new Runtime('auditor');

        $product = $reader->request('GET', '/v1/products/' . str_repeat('S', 65), $reader->bearer('reader'));
        $export = $auditor->request('GET', '/v1/audit-log?limit=501', $auditor->bearer('auditor'));

        self::assertSame([400, 400], [$product->status, $export->status], $product->body . $export->body);
        self::assertSame('', Contract::problemErrors($product));
        self::assertSame('', Contract::problemErrors($export));
        self::assertStringContainsString('sku', $product->body);
        self::assertStringContainsString('limit', $export->body);
    }
}
