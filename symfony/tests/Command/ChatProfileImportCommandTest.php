<?php

namespace App\Tests\Command;

use App\Command\ChatProfileImportCommand;
use App\Entity\ChatUserProfile;
use App\Entity\DashboardUser;
use App\Repository\ChatUserProfileRepository;
use App\Repository\DashboardUserRepository;
use App\Service\Chat\ChatMemoryService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ChatProfileImportCommandTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];
    }

    public function testImportsFileContentAsProfile(): void
    {
        $user = new DashboardUser('tablet');
        $profile = new ChatUserProfile($user);

        $users = $this->createMock(DashboardUserRepository::class);
        $users->expects(self::once())->method('findOneBy')->with(['username' => 'tablet'])->willReturn($user);

        $stored = null;
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->with($user)->willReturn(null);
        $profiles->expects(self::once())
            ->method('storeProfile')
            ->willReturnCallback(static function (DashboardUser $target, string $content) use (&$stored, $profile): ChatUserProfile {
                $stored = $content;

                return $profile;
            });

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $file = $this->tempFile("# Profil\r\n\r\nAnthony, foyer à la maison. Préfère les réponses courtes.\r\n");

        $tester = new CommandTester(new ChatProfileImportCommand($users, $profiles, $em));
        $exit = $tester->execute(['file' => $file, '--user' => 'tablet']);

        self::assertSame(0, $exit);
        // Fins de ligne normalisées, blancs de bord retirés, le reste intact.
        self::assertSame("# Profil\n\nAnthony, foyer à la maison. Préfère les réponses courtes.", $stored);
        self::assertStringContainsString('remplacé', $tester->getDisplay());
        self::assertStringContainsString('aucun profil précédent', $tester->getDisplay());
    }

    public function testWarnsWhenProfileExceedsInjectionLimit(): void
    {
        $user = new DashboardUser('tablet');
        $profile = new ChatUserProfile($user);

        $users = $this->createMock(DashboardUserRepository::class);
        $users->method('findOneBy')->willReturn($user);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn($profile);
        $profile->setProfile(str_repeat('a', 12));
        $profiles->method('storeProfile')->willReturn($profile);

        $em = $this->createMock(EntityManagerInterface::class);

        $file = $this->tempFile(str_repeat('x', ChatMemoryService::PROFILE_MAX_CHARS + 1));

        $tester = new CommandTester(new ChatProfileImportCommand($users, $profiles, $em));
        $exit = $tester->execute(['file' => $file, '--user' => 'tablet']);

        self::assertSame(0, $exit);
        self::assertStringContainsString('tronqué', $tester->getDisplay());
        self::assertStringContainsString('précédent : 12', $tester->getDisplay());
    }

    public function testUnknownUserFails(): void
    {
        $users = $this->createMock(DashboardUserRepository::class);
        $users->method('findOneBy')->willReturn(null);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->expects(self::never())->method('storeProfile');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        $file = $this->tempFile('profil');

        $tester = new CommandTester(new ChatProfileImportCommand($users, $profiles, $em));
        $exit = $tester->execute(['file' => $file, '--user' => 'inconnu']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('introuvable', $tester->getDisplay());
    }

    public function testMissingUserOptionFails(): void
    {
        $users = $this->createMock(DashboardUserRepository::class);
        $users->expects(self::never())->method('findOneBy');
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $em = $this->createMock(EntityManagerInterface::class);

        $file = $this->tempFile('profil');

        $tester = new CommandTester(new ChatProfileImportCommand($users, $profiles, $em));
        $exit = $tester->execute(['file' => $file]);

        self::assertSame(2, $exit);
        self::assertStringContainsString('--user', $tester->getDisplay());
    }

    public function testEmptyFileFails(): void
    {
        $user = new DashboardUser('tablet');
        $users = $this->createMock(DashboardUserRepository::class);
        $users->method('findOneBy')->willReturn($user);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->expects(self::never())->method('storeProfile');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        $file = $this->tempFile("  \n\n\t");

        $tester = new CommandTester(new ChatProfileImportCommand($users, $profiles, $em));
        $exit = $tester->execute(['file' => $file, '--user' => 'tablet']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('vide', $tester->getDisplay());
    }

    public function testMissingFileFails(): void
    {
        $user = new DashboardUser('tablet');
        $users = $this->createMock(DashboardUserRepository::class);
        $users->method('findOneBy')->willReturn($user);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->expects(self::never())->method('storeProfile');
        $em = $this->createMock(EntityManagerInterface::class);

        $tester = new CommandTester(new ChatProfileImportCommand($users, $profiles, $em));
        $exit = $tester->execute(['file' => '/tmp/inexistant-'.bin2hex(random_bytes(4)).'.md', '--user' => 'tablet']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('illisible', $tester->getDisplay());
    }

    private function tempFile(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-profile-');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
