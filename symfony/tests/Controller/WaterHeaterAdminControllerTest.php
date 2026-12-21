<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Entity\WaterHeaterStat;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class WaterHeaterAdminControllerTest extends WebTestCase
{
    public function testIndexRendersLoginForAnonymousUsers(): void
    {
        $client = static::createClient();
        $client->request('GET', '/ornithorynque/chauffe-eau');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#dashboard-login');
    }

    public function testIndexRequiresAdminRole(): void
    {
        $client = static::createClient();
        $viewer = $this->persistUser('water-heater-viewer-test', ['ROLE_VIEWER']);
        $client->loginUser($viewer);

        try {
            $client->request('GET', '/ornithorynque/chauffe-eau');

            self::assertResponseStatusCodeSame(403);
        } finally {
            $this->removeUser($viewer);
        }
    }

    public function testIndexRendersCurrentReadingScheduleAndHistory(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('water-heater-admin-test', ['ROLE_ADMIN']);
        $client->loginUser($admin);

        $restoreReading = $this->seedKeyValue(KeyValueKey::Thermor, [
            'id' => 42,
            'ts' => (new \DateTimeImmutable('-2 minutes'))->format(\DateTimeInterface::ATOM),
            'wh' => 1234500,
            'available40Degrees' => 150,
            'heatingState' => true,
            'waterTemperature' => 55.4,
            'targetTemperature' => 60.0,
            'bottomTemperature' => 32.5,
            'heatPercent' => 90,
            'absenceMode' => false,
        ]);
        $restoreBudget = $this->seedKeyValue(KeyValueKey::ThermorApiRateLimit, [
            'tokens' => 7.5,
            'updatedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'backoffUntil' => null,
            'backoffAttempts' => 0,
        ]);
        $stats = [
            $this->persistStat(51.5, 120, 1200000, true, false),
            $this->persistStat(49.0, 100, 1199000, false, true),
        ];

        try {
            $client->request('GET', '/ornithorynque/chauffe-eau');

            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.water-heater-hero-value strong', '55,4 °C');
            self::assertSelectorTextContains('.water-heater-hero-value', 'chauffe ≈ 90 %');
            self::assertSelectorTextContains('.water-heater-hero-value', '150 L à 40 °C (estimation appareil)');
            self::assertSelectorTextContains('.water-heater-flags', 'Mode normal');
            self::assertSelectorTextContains('.water-heater-flags', 'En chauffe');
            self::assertSelectorTextContains('.thermor-facts', '55,4 °C');
            self::assertSelectorTextContains('.thermor-facts', '60,0 °C');
            self::assertSelectorTextContains('.thermor-facts', '32,5 °C');
            self::assertSelectorTextContains('.thermor-facts', '1 234,5 kWh');
            self::assertSelectorExists('.water-heater-actions input[name="enabled"][value="1"]');
            self::assertSelectorTextContains('.water-heater-actions button', 'Activer le mode absence');
            self::assertSelectorTextContains('.water-heater-actions', '7.5 jeton');
            self::assertCount(7, $client->getCrawler()->filter('.schedule-days .schedule-day'));
            self::assertSelectorTextContains('.schedule-days .schedule-day legend', 'Lundi');
            self::assertSelectorTextContains('.water-heater-history', '1 200,0 kWh');
            self::assertSelectorTextContains('.water-heater-history', '51,5 °C');
        } finally {
            foreach ($stats as $stat) {
                $this->removeStat($stat);
            }
            $restoreBudget();
            $restoreReading();
            $this->removeUser($admin);
        }
    }

    public function testAbsenceToggleRejectsForgedCsrfToken(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('water-heater-csrf-test', ['ROLE_ADMIN']);
        $client->loginUser($admin);

        try {
            $client->request('POST', '/ornithorynque/chauffe-eau/absence', [
                '_csrf_token' => 'forged-token',
                'enabled' => '1',
            ]);

            // A forged token is rejected by the security layer, which answers
            // through the API entry point rather than the default 403 page.
            self::assertResponseStatusCodeSame(401);
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testAbsenceToggleReportsExhaustedApiBudget(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('water-heater-budget-test', ['ROLE_ADMIN']);
        $client->loginUser($admin);

        $restoreBudget = $this->seedKeyValue(KeyValueKey::ThermorApiRateLimit, [
            'tokens' => 0,
            'updatedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'backoffUntil' => null,
            'backoffAttempts' => 0,
        ]);

        try {
            $crawler = $client->request('GET', '/ornithorynque/chauffe-eau');
            self::assertResponseIsSuccessful();
            $token = $crawler->filter('.water-heater-actions input[name="_csrf_token"]')->attr('value');

            $client->request('POST', '/ornithorynque/chauffe-eau/absence', [
                '_csrf_token' => $token,
                'enabled' => '1',
            ]);

            self::assertResponseRedirects();
            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-error', 'Budget d’appels Overkiz épuisé');
        } finally {
            $restoreBudget();
            $this->removeUser($admin);
        }
    }

    private function seedKeyValue(KeyValueKey $key, mixed $value): callable
    {
        $repository = static::getContainer()->get(KeyValueRepository::class);
        $previous = $repository->getValue($key);
        $repository->setValue($key, $value);

        return static function () use ($repository, $key, $previous): void {
            if ($previous === null) {
                $repository->removeByKey($key);

                return;
            }

            $repository->setValue($key, $previous);
        };
    }

    private function persistStat(
        float $waterTemperature,
        int $available40Degrees,
        int $wh,
        bool $heatingState,
        bool $absenceMode,
    ): WaterHeaterStat {
        $em = static::getContainer()->get('doctrine')->getManager();

        $stat = new WaterHeaterStat();
        $stat->setTs(new \DateTimeImmutable());
        $stat->setWaterTemperature($waterTemperature);
        $stat->setAvailable40Degrees($available40Degrees);
        $stat->setWh($wh);
        $stat->setHeatingState($heatingState);
        $stat->setAbsenceMode($absenceMode);
        $em->persist($stat);
        $em->flush();

        return $stat;
    }

    private function removeStat(WaterHeaterStat $stat): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $managed = $em->find(WaterHeaterStat::class, $stat->getId());
        if ($managed instanceof WaterHeaterStat) {
            $em->remove($managed);
            $em->flush();
        }
    }

    private function persistUser(string $username, array $roles): DashboardUser
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $existing = $em->getRepository(DashboardUser::class)->findOneBy(['username' => $username]);
        if ($existing instanceof DashboardUser) {
            return $existing;
        }

        $user = new DashboardUser($username);
        $user->setRoles($roles);
        $user->setPassword('unused');
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function removeUser(DashboardUser $user): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $managed = $em->getRepository(DashboardUser::class)->find($user->getId());
        if ($managed instanceof DashboardUser) {
            $em->remove($managed);
            $em->flush();
        }
    }
}
