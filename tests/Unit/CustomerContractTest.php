<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Unit;

use Composer\InstalledVersions;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use OxidNova\Domain\User\Event\CustomerCreated;
use OxidNova\Domain\User\User;
use OxidNova\Domain\User\UserProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The payload of the event "customer.created@1" that the user module records, against the schema of the
 * contract (sprint 11, story U-4). The module cannot require the contract package: this package has both.
 * The kernel makes the envelope of the event; this test uses the envelope of the schema.
 */
final class CustomerContractTest extends TestCase
{
    private const string BASE_URI = 'https://contracts.test/';

    #[DataProvider('users')]
    public function testPayloadOfTheEventObeysTheContract(User $user): void
    {
        $event = [
            'id' => '0190a6f0-0000-7000-8000-000000000001',
            'type' => CustomerCreated::TYPE,
            'version' => CustomerCreated::VERSION,
            'occurred_at' => '2026-12-21T10:00:00+00:00',
            'source' => 'shop-1',
            'payload' => CustomerCreated::payload($user),
        ];
        $validator = new Validator();
        $contracts = (string) InstalledVersions::getInstallPath('oxid-nova/platform-contracts');
        $validator->resolver()?->registerPrefix(self::BASE_URI, $contracts . '/schemas');

        $json = json_decode(json_encode($event, JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR);
        $error = $validator->validate($json, self::BASE_URI . 'events/customer.created.v1.json')->error();

        self::assertNull($error, $error === null ? '' : (string) json_encode((new ErrorFormatter())->format($error)));
    }

    /**
     * @return iterable<string, array{User}>
     */
    public static function users(): iterable
    {
        $profile = new UserProfile('Ada', 'Miller', null, null, null);
        $id = '0123456789abcdef0123456789abcdef';
        yield 'new user' => [new User($id, null, 'ada@example.com', true, $profile, [], [], null)];
        yield 'user with each value' => [
            new User($id, 'ERP-7', 'ada@example.com', true, $profile, [], ['b2b', 'retail'], 'b2b'),
        ];
    }
}
