<?php

namespace App\Tests\Command;

use App\Command\ChatDefaultModeCommand;
use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\DashboardUserRepository;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatDefaultModeService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ChatDefaultModeCommandTest extends TestCase
{
    public function testSetsTheModeForOneUser(): void
    {
        $user = $this->user(7);
        $state = [];

        $tester = new CommandTester(new ChatDefaultModeCommand($this->usersReturning($user), $this->service($state)));
        $exit = $tester->execute(['user' => 'tablet', 'mode' => 'local:deep']);

        self::assertSame(0, $exit);
        // Alias historique « local:deep » : normalisé en « local » à l'écriture.
        self::assertSame([7 => 'local'], $state);
        self::assertStringContainsString('Local', $tester->getDisplay());
        self::assertStringContainsString('prochain chargement', $tester->getDisplay());
    }

    public function testWithoutModeOnlyDisplaysTheCurrentDefault(): void
    {
        $user = $this->user(7);
        $state = [7 => 'local:research'];

        $tester = new CommandTester(new ChatDefaultModeCommand($this->usersReturning($user), $this->service($state)));
        $exit = $tester->execute(['user' => 'tablet']);

        self::assertSame(0, $exit);
        // La valeur historique stockée s'affiche comme le niveau fusionné.
        self::assertStringContainsString('Local (privé, plus lent) (local)', $tester->getDisplay());
        self::assertSame([7 => 'local:research'], $state, 'Sans argument mode, rien n’est écrit.');
    }

    public function testWithoutModeFallsBackToTheCodeDefaultWhenUnset(): void
    {
        $user = $this->user(7);
        $state = [];

        $tester = new CommandTester(new ChatDefaultModeCommand($this->usersReturning($user), $this->service($state)));
        self::assertSame(0, $tester->execute(['user' => 'tablet']));
        self::assertStringContainsString('Local (privé, plus lent) (défaut du code)', $tester->getDisplay());
        self::assertSame([], $state);
    }

    public function testClearKeywordRemovesTheConfiguredModeOfThatUserOnly(): void
    {
        $user = $this->user(7);
        $state = [7 => 'local:deep', 8 => 'pro'];

        $tester = new CommandTester(new ChatDefaultModeCommand($this->usersReturning($user), $this->service($state)));
        self::assertSame(0, $tester->execute(['user' => 'tablet', 'mode' => 'default']));

        self::assertSame([8 => 'pro'], $state, 'Seul le défaut de l’utilisateur visé est supprimé.');
        self::assertStringContainsString('supprimé', $tester->getDisplay());
    }

    public function testUnknownModeIsRejectedWithoutWriting(): void
    {
        $user = $this->user(7);
        $state = [];

        $tester = new CommandTester(new ChatDefaultModeCommand($this->usersReturning($user), $this->service($state)));
        $exit = $tester->execute(['user' => 'tablet', 'mode' => 'local:bogus']);

        self::assertSame(2, $exit, 'Command::INVALID');
        self::assertSame([], $state);
        self::assertStringContainsString('local:bogus', $tester->getDisplay());
        self::assertStringContainsString('local:assistant', $tester->getDisplay());
    }

    public function testUnknownUserFails(): void
    {
        $users = $this->createMock(DashboardUserRepository::class);
        $users->method('findOneBy')->willReturn(null);
        $state = [];

        $tester = new CommandTester(new ChatDefaultModeCommand($users, $this->service($state)));
        $exit = $tester->execute(['user' => 'ghost', 'mode' => 'local:deep']);

        self::assertSame(2, $exit);
        self::assertSame([], $state);
        self::assertStringContainsString('introuvable', $tester->getDisplay());
    }

    /**
     * Service réel adossé à un KeyValueRepository bouchonné : l'état de la clé
     * `chat_default_modes` est tenu par $state, ce qui vérifie le stockage réel
     * (indexé par identifiant d'utilisateur) et pas seulement l'appel au service.
     *
     * @param array<int, string> $state
     */
    private function service(array &$state): ChatDefaultModeService
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')
            ->with(KeyValueKey::ChatDefaultModes)
            ->willReturnCallback(static fn (): array => $state);
        $keyValues->method('setValue')
            ->willReturnCallback(static function (KeyValueKey $key, mixed $value) use (&$state): void {
                $state = is_array($value) ? $value : [];
            });

        return new ChatDefaultModeService($keyValues);
    }

    private function user(int $id): DashboardUser
    {
        $user = new DashboardUser('tablet');
        (new \ReflectionProperty(DashboardUser::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function usersReturning(DashboardUser $user): DashboardUserRepository
    {
        $users = $this->createMock(DashboardUserRepository::class);
        $users->expects(self::once())
            ->method('findOneBy')
            ->with(['username' => $user->getUserIdentifier()])
            ->willReturn($user);

        return $users;
    }
}
