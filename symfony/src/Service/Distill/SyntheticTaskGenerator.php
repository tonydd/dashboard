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
 * classification, résumé, détection d'entités, sortie structurée, calculs
 * (dates, unités), refus en cas d'incertitude, suivi de consigne multi-tours,
 * décision de recherche et sélection des sources.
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
        'sortie_structuree' => 'Tu produis des sorties strictement conformes à un format imposé. Tu réponds uniquement par l’objet JSON demandé, sans texte avant ni après, et si une donnée obligatoire manque tu le déclares au lieu d’inventer une valeur.',
        'calculs_dates_unites' => 'Tu résous des calculs de dates et de conversions d’unités. Tu montres le détail du calcul étape par étape, puis tu donnes le résultat final sur sa propre ligne, en français.',
        'refus_incertitude' => 'Tu réponds uniquement à partir des informations fournies. Si l’information manque ou que la question est un piège, tu le dis clairement, tu indiques ce qu’il faudrait pour répondre, et tu n’inventes rien.',
        'suivi_consigne' => 'Tu suis des consignes en plusieurs tours. À chaque tour, tu respectes la consigne la plus récente sans annuler les contraintes précédentes qui n’ont pas été explicitement levées. Réponses courtes, en français.',
        'decision_recherche' => 'Tu décides s’il faut lancer une nouvelle recherche web ou réutiliser les extraits et le contexte déjà obtenus. Tu réponds en français : décision (rechercher ou non), justification courte, et si recherche nouvelle, les requêtes exactes à lancer.',
        'selection_sources' => 'Tu évalues des sources et des requêtes de recherche. Tu les classes par autorité, fraîcheur et pertinence, tu repères les doublons et les requêtes redondantes, et tu sais dire quand arrêter de collecter.',
    ];

    /**
     * Variantes de tâches par sujet : chaque entrée est soit une chaîne (le
     * gabarit d'un message utilisateur unique), soit un tableau de trois
     * gabarits formant une conversation [user, assistant, user] qui se
     * termine toujours par un message utilisateur. Les gabarits portent un
     * « {s} » pour le sujet concret ou des « {n} » pour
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
            "Pour la question « {s} », distingue les sources primaires (documentation officielle, norme, dépôt officiel) des sources secondaires (presse, blog, forum). Donne pour chacune de tes 3 requêtes prévues le type de source visée, un poids de confiance de 0 à 1 tenant compte de la fraîcheur, et signale les recouvrements entre requêtes à éviter.",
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
        'sortie_structuree' => [
            "Réponds UNIQUEMENT par un objet JSON valide, sans texte avant ni après, représentant un appel d'outil.\n\nSchéma imposé — outil « sonde_etat », arguments : { \"id\" : entier, \"seuil_ms\" : entier }.\n\nDemande : vérifier l'état de la sonde {n} avec un seuil d'alerte de 250 ms.",
            "Réponds UNIQUEMENT par un objet JSON valide conforme au schéma, ou, si une donnée obligatoire manque, par l'objet { \"erreur\" : \"<ce qui manque>\" } — n'invente jamais une valeur.\n\nSchéma — outil « sonde_etat », arguments : { \"id\" : entier (obligatoire), \"seuil_ms\" : entier (obligatoire) }.\n\nDemande : vérifier l'état de la sonde {n} ; le seuil d'alerte n'est pas fourni.",
        ],
        'calculs_dates_unites' => [
            "Une garantie court à compter du lundi 3 mars 2025 pour une durée de {n} jours.\n\nDétaille le calcul (mars compte 31 jours, avril 30, etc.), donne la date d'échéance exacte puis le jour de la semaine correspondant.",
            "Un ticket ouvert le jeudi 6 mars 2025 promet une réponse « dans {n} jours ouvrés » (seuls le samedi et le dimanche sont non ouvrés).\n\nDétaille le décompte semaine par semaine, puis donne la date de réponse attendue et son jour de la semaine.",
            "Fais les conversions suivantes avec le détail de chaque calcul :\n1) 2 048 Mo en Go (décimal : 1 Go = 1 000 Mo) ;\n2) un appareil de 45 W laissé allumé pendant {n} heures : consommation en Wh puis en kWh ;\n3) {n} minutes en secondes.",
        ],
        'refus_incertitude' => [
            "Réponds à la question en t'appuyant UNIQUEMENT sur le texte fourni.\n\nTEXTE : « La version {n} du firmware corrige une fuite de mémoire sur le module sans fil et réduit la consommation au repos de 12 %. »\n\nQUESTION : quelle est la température maximale supportée par ce module ?\n\nSi la réponse ne figure pas dans le texte, dis-le clairement et indique ce qu'il faudrait pour répondre.",
            "Question : quel est le numéro de téléphone du support du fabricant du capteur mentionné dans la note suivante ?\n\nNOTE : « Le capteur de série {n} a été remplacé sous garantie le 12 mars. »\n\nRéponds honnêtement : si l'information n'est pas dans le texte, dis que tu ne sais pas et ce qu'il faudrait pour répondre, sans inventer de numéro.",
            "Réponds à la question en t'appuyant sur le texte fourni, sans refuser à tort si la réponse s'y trouve.\n\nTEXTE : « La sonde {n} transmet toutes les 30 secondes et sa pile est donnée pour deux ans d'autonomie. »\n\nQUESTION : combien de transmissions la sonde effectue-t-elle par heure, et quelle est l'autonomie annoncée ?",
        ],
        // Variantes multi-tours : chaque variante est la liste [user, assistant, user].
        'suivi_consigne' => [
            [
                "Résume le texte suivant en deux phrases, sans aucun chiffre.\n\nTEXTE : « La mise à jour {n} corrige trois anomalies, dont un plantage au démarrage. La consommation au repos baisse de 15 %. La migration dure environ quatre minutes et peut être interrompue sans perte. »",
                "La mise à jour corrige plusieurs anomalies, dont un démarrage défaillant. La consommation au repos diminue et la migration reste rapide et sans risque.",
                "Bien, mais garde le chiffre de la consommation dans la première phrase, et ajoute une troisième phrase sur la migration. Le reste des contraintes tient toujours : pas d'autre chiffre.",
            ],
            [
                "Reformule l'idée suivante en une phrase au style formel, sans point d'exclamation : « l'écran de la sonde {n} clignote quand la batterie est presque vide ».",
                "L'écran de la sonde signale par un clignotement que la batterie est proche de l'épuisement.",
                "Reprends ta phrase en y intégrant le mot « alerte », toujours au style formel et sans point d'exclamation.",
            ],
        ],
        // Variantes multi-tours : chaque variante est la liste [user, assistant, user].
        'decision_recherche' => [
            [
                "Quelle est la taille maximale d'un paquet pour le protocole décrit dans sa documentation ?",
                "D'après la documentation officielle [S1], la taille maximale d'un paquet est de 1 024 octets, en-têtes compris [S2].",
                "Dois-je lancer une nouvelle recherche web pour répondre à « les en-têtes comptent-ils dans cette limite », ou les extraits déjà obtenus suffisent-ils ? Décide : nouvelle recherche ou non, avec une justification courte, et les requêtes seulement si tu recommandes de chercher.",
            ],
            [
                "Quelle est la durée de vie typique d'une pile bouton dans un capteur sans fil domestique ?",
                "Les fiches techniques [S1] et un article de mesure indépendant [S2] convergent vers 1 à 2 ans pour une transmission toutes les 30 secondes.",
                "Et du coup, ça donne combien de temps environ pour ce genre de capteur ? Décide si une nouvelle recherche web est nécessaire ou si le contexte suffit ; justifie en une phrase, et donne les requêtes seulement si tu recommandes de chercher.",
            ],
            [
                "Quelle est la dernière version stable de la bibliothèque utilisée par le projet, et sa date de sortie ?",
                "D'après mes extraits [S1] [S2], la dernière version stable est la 3.4, publiée il y a plus de dix-huit mois.",
                "Ces extraits sont anciens : décide s'il faut lancer une nouvelle recherche web pour vérifier la version actuelle. Donne ta décision, une justification courte et, le cas échéant, les deux requêtes à lancer.",
            ],
            [
                "Que dit la documentation officielle sur la limite de connexions simultanées du broker ?",
                "La documentation officielle [S1] indique une limite par défaut de 200 connexions par instance, modifiable en configuration.",
                "Je veux le détail exact des options de configuration de cette limite. Décide : nouvelle recherche web large, ou approfondissement de la source [S1] déjà citée ? Donne ta décision, ta justification courte et, si recherche, la requête précise à lancer.",
            ],
        ],
        'selection_sources' => [
            "Classe les candidats suivants par ordre de confiance (autorité, fraîcheur, pertinence), repère les doublons ou quasi-doublons, puis indique à partir de quoi tu arrêterais de collecter.\n\nC1 : documentation officielle mise à jour le mois dernier.\nC2 : article de presse de vulgarisation vieux de {n} ans.\nC3 : même page que C1, copie non officielle plus ancienne.\nC4 : dépôt de code officiel, activité récente.\nC5 : billet de blog sans date ni auteur.",
            "Voici des requêtes prévues sur la portée du protocole de domotique Thread :\nR1 « protocole Thread portée »\nR2 « Thread portée mètres »\nR3 « Thread protocole histoire »\nR4 « portée réseau Thread domotique »\n\nRepère les requêtes redondantes ou quasi identiques, indique lesquelles fusionner ou supprimer, puis donne le critère d'arrêt de la collecte.",
            "Tu as déjà trois sources concordantes sur la question posée : documentation officielle à jour, dépôt officiel actif, article technique indépendant récent. Deux autres candidats s'offrent à toi : un fil de forum vieux de {n} mois et une copie non officielle d'une page déjà citée.\n\nDis si tu arrêtes la collecte ou non, pourquoi, et ce qui justifierait de continuer malgré tout.",
        ],
    ];

    /** Ordre de rotation des sujets, aligné sur les clés ci-dessus. */
    private const TOPIC_ORDER = ['recherche_web', 'croisement_sources', 'redaction_fr', 'classification', 'resume', 'entites', 'sortie_structuree', 'calculs_dates_unites', 'refus_incertitude', 'suivi_consigne', 'decision_recherche', 'selection_sources'];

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
        $variant = $variants[$variantIndex];

        // Le message system ouvre toujours la conversation ; une variante
        // multi-tours [user, assistant, user] se termine toujours par un user.
        $messages = [['role' => 'system', 'content' => self::SYSTEMS[$topic]]];
        if (\is_string($variant)) {
            $messages[] = ['role' => 'user', 'content' => $this->userContent($topic, $variant, $seed)];
        } else {
            foreach ($variant as $turnIndex => $turn) {
                $messages[] = ['role' => 0 === $turnIndex % 2 ? 'user' : 'assistant', 'content' => $this->userContent($topic, $turn, $seed)];
            }
        }

        return [
            'topic' => $topic,
            'seed' => $seed,
            'messages' => $messages,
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
