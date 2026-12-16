<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use Composer\InstalledVersions;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks a response of the runtime container against the public contracts of oxid-nova/platform-contracts.
 */
final class Contract
{
    private const string BASE_URI = 'https://contracts.oxid-nova.invalid/';

    /**
     * @return string the violations of the JSON body against the response schema of the operation; empty when valid
     */
    public static function violationsOfResponse(string $path, string $method, RuntimeResponse $response): string
    {
        $status = (string) $response->status;
        $schema = self::openApi();
        foreach (['paths', $path, $method, 'responses', $status, 'content', 'application/json', 'schema'] as $key) {
            $schema = $schema instanceof stdClass ? ($schema->{$key} ?? null) : null;
        }
        if (!$schema instanceof stdClass) {
            throw new RuntimeException(sprintf('The contract has no %s %s with status %s.', $method, $path, $status));
        }

        return self::violations($response, $schema);
    }

    /**
     * @return string the violations of the body against "schemas/common/error.json"; empty when valid
     */
    public static function violationsOfProblem(RuntimeResponse $response): string
    {
        return self::violations($response, self::BASE_URI . 'schemas/common/error.json');
    }

    private static function violations(RuntimeResponse $response, stdClass|string $schema): string
    {
        $validator = new Validator();
        $validator->resolver()?->registerPrefix(self::BASE_URI, self::root());
        $body = json_decode($response->body, false, 512, JSON_THROW_ON_ERROR);
        $error = $validator->validate($body, $schema)->error();

        return $error === null ? '' : (string) json_encode((new ErrorFormatter())->format($error));
    }

    private static function openApi(): stdClass
    {
        $document = Yaml::parseFile(self::root() . '/openapi/merchant-api.v1.yaml', Yaml::PARSE_OBJECT_FOR_MAP);

        return $document instanceof stdClass ? $document : throw new RuntimeException('The OpenAPI file is empty.');
    }

    private static function root(): string
    {
        return (string) InstalledVersions::getInstallPath('oxid-nova/platform-contracts');
    }
}
