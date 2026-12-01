<?php

use App\Entity\DashboardUser;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;

require dirname(__DIR__, 2).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$environment = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV');
if ($environment !== 'test') {
    fwrite(STDERR, "E2E seeding is permitted only in the test environment.\n");
    exit(1);
}

$databaseUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
$databaseName = is_string($databaseUrl) ? ltrim((string) parse_url($databaseUrl, PHP_URL_PATH), '/') : '';
if ($databaseName !== 'dashboard_e2e') {
    fwrite(STDERR, "E2E seeding requires the dedicated dashboard_e2e database.\n");
    exit(1);
}

final class E2ESeeder extends KernelTestCase
{
    public static function seed(): void
    {
        static::bootKernel();

        try {
            $container = static::getContainer();
            $entityManager = $container->get('doctrine')->getManager();
            $repository = $entityManager->getRepository(DashboardUser::class);
            $hasher = (new PasswordHasherFactory([
                DashboardUser::class => [
                    'algorithm' => 'auto',
                    'cost' => 4,
                    'time_cost' => 3,
                    'memory_cost' => 10,
                ],
            ]))->getPasswordHasher(DashboardUser::class);

            foreach ([
                'e2e-admin' => ['ROLE_ADMIN', 'e2e-test-password'],
                'e2e-viewer' => ['ROLE_VIEWER', 'e2e-test-password'],
            ] as $username => [$role, $password]) {
                $user = $repository->findOneBy(['username' => $username]) ?? new DashboardUser($username);
                $user->setRoles([$role]);
                $user->setPassword($hasher->hash($password));
                $entityManager->persist($user);
            }

            $entityManager->flush();
        } finally {
            static::ensureKernelShutdown();
        }
    }
}

E2ESeeder::seed();
