<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use OxidNova\PlatformContracts\Api\MerchantApi;
use OxidNova\PlatformContracts\Api\SchemaError;

/**
 * Checks a response of the runtime container against the public contracts, with the reader of
 * oxid-nova/platform-contracts.
 */
final class Contract
{
    /**
     * @return string the errors of the body against the schema of the operation and the status; empty when valid
     */
    public static function responseErrors(string $operationId, RuntimeResponse $response): string
    {
        $errors = MerchantApi::version1()->responseErrors($operationId, $response->status, $response->document());

        return self::text($errors);
    }

    /**
     * @return string the errors of the body against the problem details schema; empty when valid
     */
    public static function problemErrors(RuntimeResponse $response): string
    {
        if (($response->headers['content-type'] ?? '') !== 'application/problem+json') {
            return 'Content-Type is ' . ($response->headers['content-type'] ?? 'missing');
        }

        return self::text(MerchantApi::version1()->problemErrors($response->document()));
    }

    /**
     * @param list<SchemaError> $errors
     */
    private static function text(array $errors): string
    {
        $lines = array_map(static fn (SchemaError $error): string => $error->pointer . ': ' . $error->message, $errors);

        return implode('; ', $lines);
    }
}
