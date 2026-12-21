<?php

/**
 * The module interface "Users" on 5,000,000 users, measured in the runtime container on its database
 * (sprint 11, story U-7). "bin/container-test.sh" gives this script to the PHP of the runtime image.
 * No operation of the API reads a user by its e-mail address or registers one yet: these two paths have no
 * HTTP benchmark.
 *
 * Budgets (provisional): a user by e-mail address p95 not more than 5 ms; a registration with the Argon2id
 * hash p95 not more than 250 ms (owner decision 2026-12-21: the cost of the hash stays the PHP default,
 * and the hash alone takes about 126 ms). The registration is measured without the INSERT of its event:
 * the event recorder of this script only counts.
 */

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use OxidNova\Domain\User\Registration;
use OxidNova\Domain\User\UserModule;
use OxidNova\Domain\User\Users;
use OxidNova\Kernel\Database\ConnectionFactory;
use OxidNova\KernelContracts\EventRecorder;
use Symfony\Component\DependencyInjection\ContainerBuilder;

require 'vendor/autoload.php';

$recorder = new class implements EventRecorder {
    public int $events = 0;

    public function record(string $type, int $version, array $payload): void
    {
        $this->events++;
    }
};
$container = new ContainerBuilder();
$container->register(Connection::class, Connection::class)->setSynthetic(true);
$container->register(EventRecorder::class, EventRecorder::class)->setSynthetic(true);
(new UserModule())->registerServices($container);
$container->getAlias(Users::class)->setPublic(true);
$container->compile();
$container->set(Connection::class, (new ConnectionFactory())->create((string) getenv('DATABASE_URL')));
$container->set(EventRecorder::class, $recorder);
$users = $container->get(Users::class);
if (!$users instanceof Users) {
    fwrite(STDERR, "The module has no service Users.\n");
    exit(2);
}

$report = static function (string $name, string $what, array $durations, float $budget): bool {
    $milliseconds = array_values(array_filter($durations, is_float(...)));
    sort($milliseconds);
    $last = count($milliseconds) - 1;
    if ($last < 0) {
        return false;
    }
    $p95 = $milliseconds[(int) ceil(($last + 1) * 0.95) - 1];
    printf(
        "%s: %d %s, p50 %.2f, p95 %.2f, max %.2f ms; budget p95 %.0f ms\n",
        $name,
        $last + 1,
        $what,
        $milliseconds[(int) ceil(($last + 1) * 0.5) - 1],
        $p95,
        $milliseconds[$last],
        $budget,
    );

    return $p95 <= $budget;
};

mt_srand(11);
$durations = [];
// The first 200 reads warm the database.
for ($read = 0; $read < 1200; $read++) {
    $email = 'bench-' . mt_rand(1, 5_000_000) . '@example.com';
    $start = hrtime(true);
    $user = $users->findByEmail($email);
    $durations[] = (hrtime(true) - $start) / 1_000_000;
    if ($user === null || count($user->addresses) !== 2) {
        fwrite(STDERR, 'The seed has no user ' . $email . " with two addresses.\n");
        exit(2);
    }
}
$inside = $report('UserByEmailBench', 'users by e-mail address of 5000000', array_slice($durations, 200), 5.0);

$durations = [];
$run = bin2hex(random_bytes(6));
// The first 5 registrations warm the hash function and the database.
for ($number = 0; $number < 55; $number++) {
    $registration = new Registration(
        'bench-new-' . $run . '-' . $number . '@example.com',
        bin2hex(random_bytes(12)),
        'New',
        'User ' . $number,
    );
    $start = hrtime(true);
    $users->register($registration);
    $durations[] = (hrtime(true) - $start) / 1_000_000;
}
$inside = $report('UserRegistrationBench', 'registrations into 5000000 users', array_slice($durations, 5), 250.0)
    && $inside;
if ($recorder->events !== 55) {
    fwrite(STDERR, "A registration recorded no event.\n");
    exit(2);
}

exit($inside ? 0 : 1);
