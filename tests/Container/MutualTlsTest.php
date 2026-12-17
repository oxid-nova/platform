<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Container;

use OxidNova\Platform\Tests\Support\Runtime;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The API listener accepts a connection only with a client certificate that the certificate authority of
 * the deployment signed (architecture, section 16.3.3 rule 4). The refusal is in the TLS handshake: the
 * request does not reach the kernel.
 */
final class MutualTlsTest extends TestCase
{
    public function testConnectionWithoutAClientCertificateIsRefusedInTheHandshake(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/certificate|alert|handshake/i');

        (new Runtime(null))->request('GET', '/v1/health');
    }

    public function testCertificateOfADifferentCertificateAuthorityIsRefusedInTheHandshake(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/certificate|alert|handshake/i');

        (new Runtime('other-ca/intruder'))->request('GET', '/v1/health');
    }

    public function testHealthNeedsACertificateAndNoToken(): void
    {
        self::assertSame(200, (new Runtime('stranger'))->request('GET', '/v1/health')->status);
    }
}
