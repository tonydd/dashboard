<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatDefaultModeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mode Minichat par défaut par utilisateur : réglage depuis l'admin « Chat IA »
 * et présélection à l'ouverture de /chat.
 */
final class ChatAdminControllerTest extends WebTestCase
{
    public function testDefaultModeIsRefusedWithoutValidCsrfToken(): void
    {
        $client = static::createClient();
        $viewer = $this->createUser('chat-default-viewer-');

        try {
            $client->loginUser($viewer);
            $client->request('POST', '/ornithorynque/chat-ia/default-mode', [
                'user' => (string) $viewer->getId(),
                'selection' => 'local:deep',
            ]);

            // Jeton CSRF absent : la route est refusée avant toute écriture.
            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
            self::assertNull($this->defaultModes()->configuredFor($viewer), 'Aucun mode par défaut n’est enregistré.');
        } finally {
            $this->removeUser($viewer);
        }
    }

    public function testDefaultModeIsRefusedToANonAdminAccount(): void
    {
        $client = static::createClient();
        $viewer = $this->createUser('chat-default-non-admin-');

        try {
            $client->loginUser($viewer);
            $client->request('GET', '/ornithorynque/chat-ia');

            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        } finally {
            $this->removeUser($viewer);
        }
    }

    public function testDefaultModeIsSavedPerUserAndRefusesUnknownSelection(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('chat-default-admin-', ['ROLE_ADMIN']);
        $target = $this->createUser('chat-default-target-');
        $other = $this->createUser('chat-default-other-');

        try {
            $client->loginUser($admin);
            $token = $this->csrfToken($client);

            $client->request('POST', '/ornithorynque/chat-ia/default-mode', [
                '_csrf_token' => $token,
                'user' => (string) $target->getId(),
                'selection' => 'local:deep',
            ]);
            self::assertResponseRedirects();
            // Alias historique accepté et normalisé en « local ».
            self::assertSame('local', $this->defaultModes()->configuredFor($target));
            self::assertNull($this->defaultModes()->configuredFor($other), 'Le défaut est propre à l’utilisateur visé.');

            // Valeur hors sélecteur : refusée, le défaut en place reste intact.
            $client->request('POST', '/ornithorynque/chat-ia/default-mode', [
                '_csrf_token' => $token,
                'user' => (string) $target->getId(),
                'selection' => 'local:bogus',
            ]);
            self::assertResponseRedirects();
            self::assertStringContainsString('error=', (string) $client->getResponse()->headers->get('Location'));
            // Alias historique accepté et normalisé en « local ».
            self::assertSame('local', $this->defaultModes()->configuredFor($target));

            // Sélection vide : retour au défaut du code (Recherche), entrée supprimée.
            $client->request('POST', '/ornithorynque/chat-ia/default-mode', [
                '_csrf_token' => $token,
                'user' => (string) $target->getId(),
                'selection' => '',
            ]);
            self::assertResponseRedirects();
            self::assertNull($this->defaultModes()->configuredFor($target));
            self::assertArrayNotHasKey($target->getId(), $this->defaultModes()->all());
        } finally {
            $this->defaultModes()->save($target, null);
            $this->removeUser($admin);
            $this->removeUser($target);
            $this->removeUser($other);
        }
    }

    public function testAdminPageListsEveryAccountWithItsDefaultMode(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('chat-default-page-admin-', ['ROLE_ADMIN']);

        try {
            $this->defaultModes()->save($admin, 'pro');
            $client->loginUser($admin);
            $crawler = $client->request('GET', '/ornithorynque/chat-ia');

            self::assertResponseIsSuccessful();
            $select = $crawler->filter(sprintf('#default-mode-%d', $admin->getId()));
            self::assertCount(1, $select);
            self::assertSame('pro', $select->filter('option[selected]')->attr('value'));
        } finally {
            $this->defaultModes()->save($admin, null);
            $this->removeUser($admin);
        }
    }

    public function testChatPagePreselectsTheConfiguredMode(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-default-page-');

        try {
            $client->loginUser($user);

            // Aucun défaut configuré : Local, et le front garde la main sur le
            // dernier mode mémorisé par le navigateur.
            $crawler = $client->request('GET', '/chat');
            self::assertResponseIsSuccessful();
            self::assertSame('', $crawler->filter('[data-chat-form]')->attr('data-chat-default-mode'));
            self::assertCount(1, $crawler->filter('input[name="chat-mode"][value="local"][checked]'));

            // Un défaut historique (« local:research ») s'affiche comme le
            // niveau fusionné « local ».
            $this->defaultModes()->save($user, 'local:research');
            $crawler = $client->request('GET', '/chat');
            self::assertSame('local', $crawler->filter('[data-chat-form]')->attr('data-chat-default-mode'));
            self::assertCount(1, $crawler->filter('input[name="chat-mode"][value="local"][checked]'));
            self::assertCount(0, $crawler->filter('input[name="chat-mode"][value="local:assistant"][checked]'));
        } finally {
            $this->defaultModes()->save($user, null);
            $this->removeUser($user);
        }
    }

    protected function tearDown(): void
    {
        if (self::$kernel !== null) {
            static::getContainer()->get(KeyValueRepository::class)->removeByKey(KeyValueKey::ChatDefaultModes);
        }

        parent::tearDown();
    }

    private function csrfToken($client): string
    {
        $crawler = $client->request('GET', '/ornithorynque/chat-ia');
        self::assertResponseIsSuccessful();

        return $crawler->filter('form[action$="/ornithorynque/chat-ia/default-mode"] input[name="_csrf_token"]')
            ->first()
            ->attr('value');
    }

    private function defaultModes(): ChatDefaultModeService
    {
        return static::getContainer()->get(ChatDefaultModeService::class);
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(string $prefix, array $roles = ['ROLE_VIEWER']): DashboardUser
    {
        $user = (new DashboardUser($prefix.bin2hex(random_bytes(6))))
            ->setPassword('unused')
            ->setRoles($roles);
        $em = $this->manager();
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function removeUser(DashboardUser $user): void
    {
        $em = $this->manager();
        $em->clear();
        $stored = $em->getRepository(DashboardUser::class)->find($user->getId());
        if ($stored !== null) {
            $em->remove($stored);
            $em->flush();
        }
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
