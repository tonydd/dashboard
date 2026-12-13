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

    public function testAdminPageDescribesTheCurrentModes(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('chat-admin-modes-', ['ROLE_ADMIN']);

        try {
            $client->loginUser($admin);
            $crawler = $client->request('GET', '/ornithorynque/chat-ia');

            self::assertResponseIsSuccessful();

            // La section des modes est un conteneur identifié, pas une suite de frères h2.
            $sections = $crawler->filter('#modes');
            self::assertCount(1, $sections, 'La page doit contenir exactement une section #modes.');

            $titre = trim($sections->filter('.chat-admin-section-head h2')->text());
            self::assertStringContainsString('Modes du Minichat', $titre);

            // La section des modes présente les trois libellés du sélecteur.
            $texteSection = $sections->text();
            self::assertStringContainsString('Local', $texteSection);
            self::assertStringContainsString('Assistant', $texteSection);
            self::assertStringContainsString('Pro', $texteSection);
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testAdminPageFilesLegacyProfilesApartFromActiveOnes(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('chat-admin-legacy-', ['ROLE_ADMIN']);

        try {
            $client->loginUser($admin);
            $crawler = $client->request('GET', '/ornithorynque/chat-ia');

            self::assertResponseIsSuccessful();

            $codesLegendes = fn ($nodes) => array_values(array_map(
                static fn ($n) => trim($n->textContent),
                iterator_to_array($nodes)
            ));

            // Profils actifs : dans le formulaire des profils LLM, hors de tout
            // details.chat-admin-legacy (la section « Longueur des réponses »
            // réutilise la même classe de fieldset pour local/assistant).
            $formulaireLlm = 'form[action$="/ornithorynque/chat-ia/llm"] ';
            $horsDetails = $crawler->filter($formulaireLlm.'fieldset.chat-admin-profile')->reduce(
                static fn ($n) => $n->closest('details.chat-admin-legacy') === null
            );
            self::assertSame(
                ['fast', 'fast_low', 'local', 'assistant', 'office', 'classify', 'classify_low'],
                $codesLegendes($horsDetails->filter('legend > code'))
            );

            // Profils historiques : dans le details du formulaire, dans cet ordre.
            $details = $crawler->filter($formulaireLlm.'details.chat-admin-legacy');
            self::assertCount(1, $details);
            self::assertStringStartsWith(
                'Profils historiques',
                trim($details->filter('summary')->text())
            );
            self::assertSame(
                ['standard', 'deep', 'research'],
                $codesLegendes($details->filter('fieldset.chat-admin-profile legend > code'))
            );
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testSavingLlmProfilesKeepsEveryDisplayedFieldName(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('chat-admin-fields-', ['ROLE_ADMIN']);

        try {
            $client->loginUser($admin);
            $crawler = $client->request('GET', '/ornithorynque/chat-ia');

            self::assertResponseIsSuccessful();

            // Contrat du formulaire : tout profil affiché est renvoyé au POST,
            // sinon le middleware réapplique ses valeurs par défaut.
            foreach (['local', 'assistant', 'classify', 'classify_low', 'standard'] as $profil) {
                self::assertCount(
                    1,
                    $crawler->filter(sprintf('input[name="p[%s][max_tokens]"]', $profil)),
                    sprintf('L’input p[%s][max_tokens] doit être présent dans le formulaire.', $profil)
                );
            }
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testAdminPageTableOfContentsTargetsEverySection(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('chat-admin-toc-', ['ROLE_ADMIN']);

        try {
            $client->loginUser($admin);
            $crawler = $client->request('GET', '/ornithorynque/chat-ia');

            self::assertResponseIsSuccessful();

            // Les neuf sections attendues par le sommaire.
            $idsAttendus = ['modes', 'contexte', 'thinking', 'profils', 'serveur', 'bureau', 'longueur', 'defaut', 'memoire'];
            foreach ($idsAttendus as $id) {
                self::assertCount(
                    1,
                    $crawler->filter(sprintf('#%s', $id)),
                    sprintf('La section #%s attendue par le sommaire doit exister dans la page.', $id)
                );
            }

            // Chaque lien du sommaire pointe vers un identifiant présent dans la page.
            $sommaire = $crawler->filter('nav.chat-admin-toc');
            self::assertCount(1, $sommaire, 'Le sommaire nav.chat-admin-toc doit être présent une seule fois.');
            self::assertCount(1, $sommaire->filter('ol.chat-admin-toc-list'));

            $liens = $sommaire->filter('a[href^="#"]');
            self::assertGreaterThan(0, $liens->count(), 'Le sommaire doit contenir au moins un lien d’ancrage.');

            foreach ($liens as $lien) {
                \assert($lien instanceof \DOMElement);
                $href = $lien->getAttribute('href');
                $id = substr($href, 1);
                self::assertNotSame(
                    '',
                    $id,
                    sprintf('Le lien du sommaire « %s » a un href d’ancrage vide.', trim($lien->textContent))
                );
                self::assertCount(
                    1,
                    $crawler->filter(sprintf('#%s', $id)),
                    sprintf('Le lien du sommaire « %s » pointe vers l’ancrage %s, absent de la page.', trim($lien->textContent), $href)
                );
            }
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testAdminPageProfilesTableExplainsEachActiveProfile(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('chat-admin-table-', ['ROLE_ADMIN']);

        try {
            $client->loginUser($admin);
            $crawler = $client->request('GET', '/ornithorynque/chat-ia');

            self::assertResponseIsSuccessful();

            $tableaux = $crawler->filter('#profils table.chat-admin-table');
            self::assertCount(1, $tableaux, 'La section #profils doit contenir un tableau de synthèse.');

            $lignes = $tableaux->filter('tbody tr');
            self::assertSame(
                7,
                $lignes->count(),
                'Le tableau de synthèse doit avoir une ligne par profil actif (7 attendus).'
            );

            // Une ligne par profil actif, identifié par le code dans la première colonne.
            // Extraction ligne par ligne : le textContent des nœuds issus d'un
            // filter() global sur ce tableau est vide (quirk DOMXPath du Crawler).
            $lignesDonnees = $lignes->each(static fn ($tr) => [
                'code' => trim($tr->filter('th code')->text()),
                'usage' => trim($tr->filter('td')->first()->text()),
            ]);

            self::assertSame(
                [
                    ['code' => 'fast'], ['code' => 'fast_low'], ['code' => 'local'],
                    ['code' => 'assistant'], ['code' => 'office'], ['code' => 'classify'],
                    ['code' => 'classify_low'],
                ],
                array_map(static fn ($l) => ['code' => $l['code']], $lignesDonnees),
                'Le tableau de synthèse doit lister les profils actifs dans l’ordre.'
            );

            // La colonne « À quoi il sert » n'est jamais vide.
            foreach ($lignesDonnees as $ligne) {
                self::assertNotSame(
                    '',
                    $ligne['usage'],
                    sprintf('La colonne « À quoi il sert » du profil %s ne doit pas être vide.', $ligne['code'])
                );
            }
        } finally {
            $this->removeUser($admin);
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
