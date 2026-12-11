<?php

namespace App\Service\Distill;

/**
 * Générateur de tâches synthétiques du mode « fill » : exploiter le quota
 * quotidien du modèle enseignant même quand aucun tour de chat n'est à
 * distiller.
 *
 * Chaque tâche est entièrement déterministe (sujet, variante, graine) et
 * dérivée de ce fichier : AUCUNE donnée utilisateur n'est lue ni transmise.
 * Les sujets couvrent les compétences attendues du LLM local : planification
 * de requêtes de recherche web, croisement des sources, rédaction française,
 * classification, résumé, détection d'entités.
 *
 * @phpstan-type SyntheticTask array{topic: string, seed: int, messages: array<int, array{role: string, content: string}>}
 */
final readonly class SyntheticTaskGenerator
{
    /** Constante de système : constante par sujet (règle PROMPT_CACHE.md), sans donnée variable. */
    private const SYSTEMS = [
        'recherche_web' => 'Tu es un agent de recherche web francophone. Tu planifies des requêtes, tu choisis et pondères des sources, tu réponds de façon concise et factuelle, en français.',
        'croisement_sources' => 'Tu croises plusieurs extraits de sources. Tu détectes les contradictions, tu cites les sources entre crochets sous la forme [S1]..[Sn] et tu signales explicitement les désaccords au lieu de les lisser.',
        'redaction_fr' => 'Tu es un rédacteur francophone. Tu reformules, adaptes le registre et synthétises en français correct et naturel, sans anglicisme inutile.',
        'classification' => 'Tu classifies des textes courts en français. Tu réponds par le nom de la classe demandé, puis une justification d\'une phrase.',
        'resume' => 'Tu résumes des textes en français, en gardant les faits, les chiffres et les entités nommées, sans inventer.',
        'entites' => 'Tu détectes les entités nommées d\'un texte en français (personnes, organisations, lieux, dates, produits) et tu les listes ligne par ligne, au format « TYPE : entité ».',
    ];

    /**
     * Variantes de tâches par sujet : chaque entrée est le gabarit du message
     * utilisateur, avec un « {s} » pour le sujet concret ou des « {n} » pour
     * la graine (substitution littérale, pas de sprintf : les textes
     * contiennent des « % » littéraux).
     *
     * @var array<string, array<int, string>>
     */
    private const USER_TEMPLATES = [
        'recherche_web' => [
            "Planifie une recherche web sur « {s} ».\n\nDonne : 3 requêtes distinctes (mots-clés, en français), l'ordre de traitement, puis pour chaque type de source (documentation officielle, presse, dépôt de code, forum) un poids de confiance de 0 à 1 et une justification d'une ligne.",
            "Un moteur de recherche renvoie des résultats hétérogènes sur « {s} » : blog personnel, documentation officielle, article de presse de vulgarisation, dépôt de code public.\n\nPropose une pondération de confiance (0 à 1) pour chacun, les deux requêtes complémentaires à lancer, et le critère d'arrêt de la collecte.",
            "Pour la question « {s} », liste les termes d'ambiguïté à lever avant de chercher (homonymie, langue, période), puis la chaîne de requêtes de 3 à 5 étapes que tu lancerais, de la plus large à la plus précise.",
        ],
        'croisement_sources' => [
            "Croise les extraits suivants. Signale chaque contradiction entre deux sources, cite sous la forme [S1]..[Sn], et conclus en indiquant le niveau de désaccord.\n\nEXTRAITS :\n[S1] La version {n} du protocole limite la taille des messages à 512 octets.\n[S2] La version {n} du protocole limite la taille des messages à 1 024 octets.\n[S3] La taille des messages a été portée à 1 024 octets en version {n} selon le journal des changements.",
            "Deux sources se contredisent sur le créateur du standard {s} : l'une cite un ingénieur de l'opérateur A, l'autre un groupe de travail multipartite.\n\nRédige un paragraphe de synthèse qui cite [S1] et [S2], décris la nature du désaccord (attribution individuelle vs collective) et indique quelle formulation est la plus sûre.",
            "Trois extraits donnent trois chiffres différents pour la consommation du service ({n} W, {n} W, {n} W).\n\nCompare les chiffres, cite chaque source entre crochets, propose la valeur la plus prudente à retenir et le test simple qui permettrait de trancher.",
        ],
        'redaction_fr' => [
            "Reformule en français clair et courant la phrase suivante, sans en changer le sens :\n« La matérialisation de ladite procédure opère une substantielle diminution des délais inhérents au traitement desdites demandes, s'élevant désormais à {n} jours. »\n\nDonne ensuite une version au registre informel.",
            "Synthétise en 3 phrases maximum, en français, la note suivante :\nLe déploiement de la version {n} a eu lieu mardi. Le taux d'erreur est descendu sous le seuil fixé. Deux utilisateurs ont signalé un problème d'affichage sur tablette. Un correctif est prévu. La documentation a été mise à jour en conséquence.",
            "Reformule en style neutre et professionnel, en français :\n« franchement le truc de la version {n} c'était n'importe quoi, on a tout refait à la va-vite et ça marche à peu près »\n\nConserve le fond (refonte partielle, résultat imparfait) et supprime le registre familier.",
        ],
        'classification' => [
            "Classe le message suivant dans exactement une catégorie parmi : technique, facturation, communication, autre.\n\nMESSAGE :\n« Le temps de réponse de l'API dépasse {n} secondes depuis hier soir, les graphes du tableau de bord sont vides. »\n\nFormat attendu : la catégorie, puis une phrase de justification.",
            "Classe le texte dans une catégorie parmi : tutoriel, signalement de bug, avis utilisateur, annonce.\n\nTEXTE :\n« Super mise à jour {n}, la synchronisation démarre instantanément maintenant, mais la fenêtre des préférences déborde sur petit écran. »\n\nFormat attendu : la catégorie, puis une phrase de justification.",
            "Classe la demande parmi : information, modification, panne.\n\nDEMANDE :\n« Bonjour, pourriez-vous renommer le salon de {n} personnes ajoutées la semaine dernière, l'intitulé actuel est trompeur ? »\n\nFormat attendu : la catégorie, puis une phrase de justification.",
        ],
        'resume' => [
            "Résume en 3 phrases le compte rendu suivant, en gardant les chiffres :\nRéunion du jour : le capteur {n} a été recalibré, la dérive est repartie sous 1 %. Le stockage arrive à 72 % de remplissage. La sauvegarde de nuit a échoué une fois sur sept, cause à identifier. Prochaine revue dans deux semaines.",
            "Résume en une phrase, sans chiffre superflu mais en gardant l'essentiel :\n« Sur les {n} messages reçus ce mois-ci, 12 provenaient du capteur défectueux, 3 étaient des doublons de réémission, et les autres étaient conformes au format attendu. »",
            "Résume pour un non-technicien, en français simple, le paragraphe suivant :\nLe compresseur du service {n} applique une fenêtre de 10 ms aux paquets entrants afin de lisser la charge ; au-delà de 200 paquets par seconde, les paquets excédentaires sont différés puis jetés après trois tentatives.",
        ],
        'entites' => [
            "Détecte les entités nommées du texte suivant et liste-les au format « TYPE : entité ».\n\nTEXTE :\n« Le {n} mars, la société Verlin a annoncé à Lyon que sa filière Cobalt fusionnerait avec NordTech, dont le siège reste à Lille. »",
            "Détecte les entités nommées (personnes, organisations, lieux, dates, produits) du texte :\n« D'après la note interne du 12 octobre, le projet Aramis piloté par Claire Fontaine au bureau de Nantes livrera la version {n} au client DeltaLog avant Noël. »",
            "Détecte les entités nommées du texte et signale celles qui sont ambiguës :\n« L'incident {n} a affecté la baie B du datacenter, gérée par Alizé ; le numéro de dossier a été ouvert à 9 h 15 par l'équipe de garde. »",
        ],
    ];

    /** Ordre de rotation des sujets, aligné sur les clés ci-dessus. */
    private const TOPIC_ORDER = ['recherche_web', 'croisement_sources', 'redaction_fr', 'classification', 'resume', 'entites'];

    /**
     * Sujets concrets (sans donnée personnelle, sans marque réelle sensible)
     * injectés dans les gabarits ; la graine choisit l'entrée.
     *
     * @var array<string, array<int, string>>
     */
    private const SUBJECTS = [
        'recherche_web' => ['le protocole MQTT', 'la consommation mémoire de Redis', 'les normes de branchement photovoltaïque', 'le format RSS 2.0'],
        'croisement_sources' => ['MQTT', 'OPC UA', 'l\'écriture de Caddy'],
        'entites' => [],
        'classification' => [],
        'redaction_fr' => [],
        'resume' => [],
    ];

    /**
     * Tâches synthétiques pour un run de remplissage.
     *
     * @return array<int, SyntheticTask>
     */
    public function tasks(int $count): array
    {
        $tasks = [];
        for ($i = 0; $i < $count; ++$i) {
            $tasks[] = $this->task($i);
        }

        return $tasks;
    }

    /**
     * Tâche d'index donné : détermination (sujet, variante, graine) puis
     * messages prêts pour un appel au modèle enseignant.
     *
     * @return SyntheticTask
     */
    public function task(int $index): array
    {
        $topic = self::TOPIC_ORDER[$index % count(self::TOPIC_ORDER)];
        $variants = self::USER_TEMPLATES[$topic];
        $variantIndex = intdiv($index, count(self::TOPIC_ORDER)) % count($variants);
        $seed = $this->seed($topic, $variantIndex, $index);
        $template = $variants[$variantIndex];

        return [
            'topic' => $topic,
            'seed' => $seed,
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEMS[$topic]],
                ['role' => 'user', 'content' => $this->userContent($topic, $template, $seed)],
            ],
        ];
    }

    /**
     * Graine déterministe de la tâche : un entier positif stable, sans
     * horloge ni hasard, qui rend le jeu reproductible à l'octet.
     */
    private function seed(string $topic, int $variantIndex, int $index): int
    {
        return ($index + 1) * 7 + crc32($topic.'#'.$variantIndex) % 97;
    }

    /**
     * Corps du message utilisateur : gabarit de variante, complété par un
     * sujet concret (« {s} ») ou par la graine (« {n} »), selon le gabarit.
     */
    private function userContent(string $topic, string $template, int $seed): string
    {
        if (str_contains($template, '{s}')) {
            $subjects = self::SUBJECTS[$topic];
            $subject = $subjects === [] ? 'le sujet n°'.$seed : $subjects[$seed % count($subjects)];

            return str_replace('{s}', $subject, $template);
        }

        return str_replace('{n}', (string) $seed, $template);
    }
}
