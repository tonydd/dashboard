<?php

namespace App\Tests\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\Chat\MetaEngine\ChatMetaEngineInterface;
use App\Service\Chat\MetaEngine\ChatMetaEngineRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Moteur double : rend les sources configurées, ou lève l'exception fournie.
 * Compte ses appels pour vérifier qu'un niveau/exclusion évite le moteur.
 */
final class MoteurFactice implements ChatMetaEngineInterface
{
    public int $nbAppels = 0;

    /** Dernière requête reçue (trim déjà appliqué par le registry). */
    public string $derniereRequete = '';

    /**
     * @param array<int, array{title: string, url: string, content: string}> $sources
     */
    public function __construct(
        private readonly string $identifiant,
        private readonly array $sources = [],
        private readonly ?\Throwable $exception = null,
    ) {
    }

    public function id(): string
    {
        return $this->identifiant;
    }

    public function label(): string
    {
        return 'Moteur de test '.$this->identifiant;
    }

    public function description(): string
    {
        return 'Description de test du moteur '.$this->identifiant;
    }

    public function harvest(string $query, ChatMessageLevel $level, array $priorityEngines): array
    {
        ++$this->nbAppels;
        $this->derniereRequete = $query;
        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->sources;
    }
}

final class ChatMetaEngineRegistryTest extends TestCase
{
    /** Sources de test : des URL uniques par moteur. */
    private static function sources(string $prefixe, int $n): array
    {
        $sources = [];
        for ($i = 1; $i <= $n; ++$i) {
            $sources[] = [
                'title' => $prefixe.' — source '.$i,
                'url' => sprintf('https://%s.example/source-%d', $prefixe, $i),
                'content' => 'Extrait '.$prefixe.' '.$i,
            ];
        }

        return $sources;
    }

    private function keyValues(array $values = []): KeyValueRepository
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(
            static fn (KeyValueKey $key): mixed => $values[$key->name] ?? null,
        );

        return $keyValues;
    }

    public function testLeBudgetDeSlotsEstRespecteDansLOrdreDesMoteurs(): void
    {
        $moteurA = new MoteurFactice('a', self::sources('a', 2));
        $moteurB = new MoteurFactice('b', self::sources('b', 2));
        $moteurC = new MoteurFactice('c', self::sources('c', 2));
        $registry = new ChatMetaEngineRegistry([$moteurA, $moteurB, $moteurC], $this->keyValues());

        $sources = $registry->harvest(['a' => 'question ?', 'b' => 'question ?', 'c' => 'question ?'], ChatMessageLevel::Standard, [], ['a' => 2, 'b' => 1, 'c' => 1]);

        // Répartition demandée par le LLM : 2 slots pour « a », 1 pour « b » et
        // « c » — chacun est borné à sa part, l'ordre reste un tour par moteur.
        self::assertCount(4, $sources);
        self::assertSame(
            [
                'https://a.example/source-1',
                'https://b.example/source-1',
                'https://c.example/source-1',
                'https://a.example/source-2',
            ],
            array_column($sources, 'url'),
        );
        // Chaque moteur est interrogé une fois : les trois premiers slots sont
        // occupés par les trois moteurs, le quatrième revient au premier.
        self::assertSame(1, $moteurC->nbAppels);
    }

    /** Un moteur ne rend jamais plus de sources que le nombre de slots attribué. */
    public function testUnMoteurEstBorneASesSlots(): void
    {
        $moteurA = new MoteurFactice('a', self::sources('a', 3));
        $registry = new ChatMetaEngineRegistry([$moteurA], $this->keyValues());

        $sources = $registry->harvest(['a' => 'question ?'], ChatMessageLevel::Local, [], ['a' => 1]);

        self::assertSame(['https://a.example/source-1'], array_column($sources, 'url'), 'Un seul slot attribué : une seule source.');
    }

    public function testDeduplicationParUrlEntreMoteurs(): void
    {
        $commun = ['title' => 'Doublon', 'url' => 'https://commun.example/page', 'content' => 'extrait'];
        $moteurA = new MoteurFactice('a', [$commun, self::sources('a', 1)[0]]);
        $moteurB = new MoteurFactice('b', [$commun, ['title' => 'Unique B', 'url' => 'https://b.example/page', 'content' => 'extrait']]);
        $registry = new ChatMetaEngineRegistry([$moteurA, $moteurB], $this->keyValues());

        $sources = $registry->harvest(['a' => 'question ?', 'b' => 'question ?'], ChatMessageLevel::Standard, [], ['a' => 2, 'b' => 2]);

        self::assertCount(3, $sources, 'L’URL dupliquée entre les deux moteurs n’apparaît qu’une fois.');
        self::assertSame(
            ['https://commun.example/page', 'https://a.example/source-1', 'https://b.example/page'],
            array_column($sources, 'url'),
        );
    }

    public function testUnMoteurEnEchecEstIgnoreEtLesSuivantsPassent(): void
    {
        $moteurKo = new MoteurFactice('ko', [], new \RuntimeException('moteur indisponible'));
        $moteurOk = new MoteurFactice('ok', self::sources('ok', 2));
        $registry = new ChatMetaEngineRegistry([$moteurKo, $moteurOk], $this->keyValues());

        $sources = $registry->harvest(['ko' => 'question ?', 'ok' => 'question ?'], ChatMessageLevel::Deep, [], ['ko' => 1, 'ok' => 2]);

        self::assertSame(1, $moteurKo->nbAppels, 'Le moteur en échec a bien été interroge.');
        self::assertSame(1, $moteurOk->nbAppels, 'Le moteur suivant est quand même interrogé.');
        self::assertCount(2, $sources);
        self::assertSame(['https://ok.example/source-1', 'https://ok.example/source-2'], array_column($sources, 'url'));
    }

    public function testSelectionVideNiveauAssistantEtBudgetNulNAppellentAucunMoteur(): void
    {
        $moteur = new MoteurFactice('actif', self::sources('x', 3));
        $registry = new ChatMetaEngineRegistry([$moteur], $this->keyValues());

        self::assertSame([], $registry->harvest(['actif' => 'question ?'], ChatMessageLevel::Assistant, [], ['actif' => 4]), 'Assistant : aucun appel de méta-moteur.');
        self::assertSame([], $registry->harvest([], ChatMessageLevel::Standard, [], ['actif' => 4]), 'Sélection vide : aucun appel.');
        self::assertSame([], $registry->harvest(['actif' => 'question ?'], ChatMessageLevel::Standard, [], []), 'Budget de slots nul : aucun appel.');
        self::assertSame(0, $moteur->nbAppels);
    }

    public function testSettingsParDefautActifSurLesNiveauxWebEtInactifSurAssistant(): void
    {
        $registry = new ChatMetaEngineRegistry(
            [new MoteurFactice('wikipedia'), new MoteurFactice('service-public')],
            $this->keyValues(),
        );

        $settings = $registry->settings();

        foreach (['wikipedia', 'service-public'] as $id) {
            self::assertTrue($settings[$id]['standard']);
            self::assertTrue($settings[$id]['deep']);
            self::assertTrue($settings[$id]['research']);
            self::assertFalse($settings[$id]['assistant'], 'Assistant : boucle d’outils, pas de méta-moteur.');
        }
    }

    public function testSaveSettingsDesactiveUnMoteurPourUnNiveauEtLeRoundTripSeVoit(): void
    {
        $store = [];
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(
            static function (KeyValueKey $key) use (&$store): mixed {
                return $store[$key->name] ?? null;
            },
        );
        $keyValues->expects($this->once())->method('setValue')->with(
            $this->equalTo(KeyValueKey::ChatMetaEngines),
            $this->callback(static function (array $matrix): bool {
                // La matrice écrite désactive « wikipedia » sur le niveau local
                // uniquement ; les niveaux historiques gardent leur réglage
                // (actif par défaut) pour le rejeu de distillation.
                return $matrix['wikipedia'] === [
                    'local' => false, 'assistant' => true,
                    'standard' => true, 'deep' => true, 'research' => true,
                ] && $matrix['service-public'] === [
                    'local' => true, 'assistant' => true,
                    'standard' => true, 'deep' => true, 'research' => true,
                ];
            }),
        );

        $registry = new ChatMetaEngineRegistry(
            [new MoteurFactice('wikipedia'), new MoteurFactice('service-public')],
            $keyValues,
        );

        $registry->saveSettings([
            'wikipedia' => ['local' => false, 'assistant' => true],
            'service-public' => ['local' => true, 'assistant' => true],
        ]);

        // Le round-trip se voit dans settings() : simule la persistance KeyValue
        // (ce que setValue vient d'écrire est relu par getValue).
        $store[KeyValueKey::ChatMetaEngines->name] = ['wikipedia' => ['local' => false]];
        $settings = $registry->settings();
        self::assertFalse($settings['wikipedia']['local']);
        self::assertTrue($settings['wikipedia']['deep'], 'Niveau historique non touché : reste actif.');
        self::assertTrue($settings['service-public']['local'], 'L’autre moteur n’est pas touché.');
    }

    public function testSaveSettingsPuisHarvestExclutLeMoteurDesactive(): void
    {
        $store = [];
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(
            static function (KeyValueKey $key) use (&$store): mixed {
                return $store[$key->name] ?? null;
            },
        );
        $keyValues->method('setValue')->willReturnCallback(
            static function (KeyValueKey $key, mixed $value) use (&$store): void {
                $store[$key->name] = $value;
            },
        );

        $moteur = new MoteurFactice('wikipedia', self::sources('wikipedia', 2));
        $registry = new ChatMetaEngineRegistry([$moteur], $keyValues);

        $registry->saveSettings(['wikipedia' => ['local' => false, 'assistant' => false]]);

        self::assertSame([], $registry->harvest(['wikipedia' => 'question ?'], ChatMessageLevel::Local, [], ['wikipedia' => 2]), 'Moteur désactivé sur local : 0 source.');
        self::assertSame(0, $moteur->nbAppels, 'Le moteur désactivé n’est même pas interrogé.');
        self::assertCount(2, $registry->harvest(['wikipedia' => 'question ?'], ChatMessageLevel::Deep, [], ['wikipedia' => 2]), 'Moteur toujours actif sur un niveau historique rejoué.');
    }

    public function testEnginesRenvoieIdentifiantsEtLibellesDansLOrdre(): void
    {
        $registry = new ChatMetaEngineRegistry(
            [new MoteurFactice('wikipedia'), new MoteurFactice('service-public')],
            $this->keyValues(),
        );

        self::assertSame([
            ['id' => 'wikipedia', 'label' => 'Moteur de test wikipedia'],
            ['id' => 'service-public', 'label' => 'Moteur de test service-public'],
        ], $registry->engines());
    }

    /** available() : catalogue id/label/description dans l'ordre, moteur désactivé pour le niveau exclu. */
    public function testAvailableRenvoieLesMoteursActifsDansLOrdreAvecLeurDescription(): void
    {
        $registry = new ChatMetaEngineRegistry(
            [new MoteurFactice('wikipedia'), new MoteurFactice('service-public'), new MoteurFactice('reddit')],
            $this->keyValues(['ChatMetaEngines' => ['reddit' => ['standard' => false]]]),
        );

        $available = $registry->available(ChatMessageLevel::Standard);

        self::assertSame(['wikipedia', 'service-public'], array_column($available, 'id'), 'Le moteur désactivé pour le niveau est exclu, l’ordre de la liste est conservé.');
        self::assertSame('Moteur de test wikipedia', $available[0]['label']);
        self::assertSame('Description de test du moteur wikipedia', $available[0]['description']);
        self::assertSame(
            ['id', 'label', 'description'],
            array_keys($available[0]),
            'Chaque entrée expose id, label et description.',
        );

        // Niveau assistant : aucun moteur actif par défaut (boucle d'outils).
        self::assertSame([], $registry->available(ChatMessageLevel::Assistant), 'Assistant : aucun méta-moteur autorisé.');
    }

    /** Un identifiant absent de la sélection n'est pas interrogé : rien n'est lancé automatiquement. */
    public function testUnMoteurAbsentDeLaSelectionNestPasInterroge(): void
    {
        $moteurA = new MoteurFactice('a', self::sources('a', 2));
        $moteurB = new MoteurFactice('b', self::sources('b', 2));
        $registry = new ChatMetaEngineRegistry([$moteurA, $moteurB], $this->keyValues());

        $sources = $registry->harvest(['a' => 'question ?'], ChatMessageLevel::Standard, [], ['a' => 2, 'b' => 2]);

        self::assertSame(1, $moteurA->nbAppels, 'Le moteur sélectionné est interrogé.');
        self::assertSame(0, $moteurB->nbAppels, 'Le moteur absent de la sélection n’est pas interrogé.');
        self::assertSame(['https://a.example/source-1', 'https://a.example/source-2'], array_column($sources, 'url'));
    }

    /** Un identifiant inconnu de la sélection est simplement ignoré. */
    public function testUnIdentifiantInconnuDeLaSelectionEstIgnore(): void
    {
        $moteurA = new MoteurFactice('a', self::sources('a', 2));
        $registry = new ChatMetaEngineRegistry([$moteurA], $this->keyValues());

        $sources = $registry->harvest(['inconnu' => 'question ?', 'a' => 'question ?'], ChatMessageLevel::Standard, [], ['inconnu' => 1, 'a' => 2]);

        self::assertSame(1, $moteurA->nbAppels, 'Le moteur connu est quand même lancé.');
        self::assertSame(['https://a.example/source-1', 'https://a.example/source-2'], array_column($sources, 'url'), 'Aucune source pour l’identifiant inconnu.');
    }

    /** La requête dédiée de la sélection (trimmée) est celle transmise au moteur. */
    public function testLaRequeteDedieeDeLaSelectionEstTransmiseAuMoteur(): void
    {
        $moteurA = new MoteurFactice('a', self::sources('a', 1));
        $moteurB = new MoteurFactice('b', self::sources('b', 1));
        $registry = new ChatMetaEngineRegistry([$moteurA, $moteurB], $this->keyValues());

        $registry->harvest(['a' => '  isolants biosourcés France  ', 'b' => '   '], ChatMessageLevel::Standard, [], ['a' => 1, 'b' => 1]);

        self::assertSame('isolants biosourcés France', $moteurA->derniereRequete, 'La requête dédiée du moteur est transmise, trimmée.');
        self::assertSame(0, $moteurB->nbAppels, 'Une requête vide (trim) dans la sélection : le moteur n’est pas interrogé.');
    }
}
