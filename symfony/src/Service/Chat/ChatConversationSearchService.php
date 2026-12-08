<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageLevel;
use App\Exception\ChatMiddlewareException;
use App\Repository\ChatConversationRepository;
use App\Repository\ChatMessageRepository;

/**
 * Consultation des conversations passées de l'utilisateur courant : recherche
 * par mots-clés dans les messages (contenu, résumé, mots-clés) et les titres
 * de ses conversations — actives et archivées, jamais celles d'un autre
 * utilisateur.
 *
 * Deux points d'entrée, selon que le mode sait déjà dialoguer avec des outils :
 *   - recall() : décision LLM bornée (« la question renvoie-t-elle à un échange
 *     passé ? » → mots-clés de recherche, sinon aucune consultation), puis
 *     recherche et bloc de contexte prêt à injecter dans le prompt. Utilisée
 *     par les modes Réflexion (ChatResearchService) et Investigation
 *     (ChatInvestigationService), qui n'ont pas de boucle d'outils ;
 *   - definition()/execute() : outil « past_conversations » du mode Assistant
 *     (ChatToolLoopService), où c'est le modèle qui décide de l'appeler, comme
 *     pour les outils de ChatHomeToolsService.
 *
 * Aucune conversation n'est jamais exposée intégralement : seuls le titre, la
 * date et un extrait court autour des mots recherchés sont transmis au modèle.
 * Une décision illisible, un middleware indisponible ou une recherche vide ne
 * sont jamais des erreurs : la consultation est simplement omise.
 */
final readonly class ChatConversationSearchService
{
    /** Nom de l'outil exposé au mode Assistant. */
    public const TOOL_NAME = 'past_conversations';

    /** Conversations passées citées au maximum dans un bloc de contexte. */
    private const MAX_HITS = 4;

    /** Extraits maximaux par conversation (un échange = une question + une réponse). */
    private const MAX_HITS_PER_CONVERSATION = 2;

    /** Messages bruts ramenés de la base avant départage (les plus récents d'abord). */
    private const CANDIDATE_LIMIT = 60;

    /** Mots de recherche retenus et longueur minimale d'un mot (« eau », « gaz » doivent passer). */
    private const MAX_WORDS = 8;
    private const MIN_WORD_LENGTH = 3;

    /** Taille de l'extrait cité et contexte conservé avant le premier mot trouvé. */
    private const EXCERPT_CHARS = 320;
    private const EXCERPT_LEAD = 80;

    /** Décision : JSON court (les tokens de raisonnement comptent dans le budget). */
    private const DECISION_MAX_TOKENS = 600;

    /** Titres de conversations récentes fournis à la décision, pour situer la question. */
    private const RECENT_TITLES = 10;

    private const DECISION_PROMPT = <<<'PROMPT'
Tu décides si la question de l'utilisateur demande de consulter ses conversations passées avec l'assistant.
Réponds UNIQUEMENT avec un objet JSON, sans texte autour, de l'une de ces deux formes :
- {"query": "mots-clés"}
- {"answer": true}
Règles de décision :
- "query" : la question renvoie à un échange antérieur (« comme on disait », « ma question de la semaine dernière », « le devis de la chaudière »), ou à une information que l'utilisateur a déjà donnée, ou à un sujet manifestement déjà traité avec l'assistant.
- "answer" : la question est autonome et ne dépend d'aucun échange passé.
- "query" contient 2 à 6 mots-clés en français, en minuscules, sans ponctuation, décrivant le sujet recherché ; ne recopie pas la question entière.
- En cas de doute, préfère {"answer": true} : une conversation passée sans rapport n'apporte rien.
PROMPT;

    private const SECTION_HEADER = "CONVERSATIONS PASSÉES DE L'UTILISATEUR (extraits d'échanges antérieurs, à utiliser uniquement s'ils éclairent la question ; jamais à citer comme source) :";

    public function __construct(
        private ChatMiddlewareClient $middlewareClient,
        private ChatMessageRepository $messages,
        private ChatConversationRepository $conversations,
        private ChatMemoryService $memory,
    ) {
    }

    /**
     * Description de l'outil « past_conversations » du mode Assistant.
     */
    public function definition(): string
    {
        return 'Consultation des conversations passées de l\'utilisateur (historique du Minichat, conversations actives et archivées) : titres, dates et extraits pertinents. Argument obligatoire "query" (2 à 6 mots-clés de recherche en français, autonomes). À utiliser quand la question renvoie à un échange antérieur, à une information déjà donnée par l\'utilisateur ou à un sujet déjà traité avec l\'assistant.';
    }

    /**
     * Exécute l'outil « past_conversations » (même contrat que
     * ChatHomeToolsService::execute) : la conversation courante est exclue,
     * ses derniers messages figurant déjà dans l'historique du prompt.
     *
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function execute(array $args, ChatConversation $conversation): array
    {
        $query = is_string($args['query'] ?? null) ? trim($args['query']) : '';
        if ($query === '') {
            return ['ok' => false, 'error' => 'Argument « query » obligatoire (mots-clés de recherche).'];
        }
        $hits = $this->search($conversation->getUser(), $query, $conversation->getId());

        return ['ok' => true, 'data' => [
            'count' => count($hits),
            'hits' => array_map(static fn (array $hit): array => [
                'conversation' => $hit['title'],
                'date' => $hit['date'],
                'excerpt' => $hit['excerpt'],
            ], $hits),
            'note' => $hits === []
                ? 'Aucune conversation passée ne correspond à ces mots-clés.'
                : 'Extraits de conversations antérieures de cet utilisateur uniquement.',
        ]];
    }

    /**
     * Recherche dans toutes les conversations de l'utilisateur (actives et
     * archivées), hors conversation courante : score = nombre de mots trouvés
     * (titre, résumé, contenu) pondéré par la récence, deux extraits au plus
     * par conversation.
     *
     * @return array<int, array{title: string, date: string, excerpt: string}>
     */
    public function search(DashboardUser $user, string $query, ?int $excludeConversationId = null, int $limit = self::MAX_HITS): array
    {
        $words = $this->queryWords($query);
        if ($words === []) {
            return [];
        }

        $scored = [];
        foreach ($this->messages->searchUserHistory($user, $words, $excludeConversationId, self::CANDIDATE_LIMIT) as $message) {
            $conversation = $message->getConversation();
            $conversationId = $conversation->getId();
            if ($conversationId === null) {
                continue;
            }
            $excerpt = $this->excerpt($message, $words);
            if ($excerpt === '') {
                continue;
            }
            $score = $this->score($message, $conversation, $words);
            if ($score === 0) {
                continue;
            }
            $date = $message->getFinishedAt() ?? $conversation->getUpdatedAt();
            $scored[] = [
                'conversationId' => $conversationId,
                'score' => $score + $this->memory->recencyBonus($date),
                'title' => $conversation->getTitle(),
                'date' => $date->format('d/m/Y'),
                'excerpt' => $excerpt,
            ];
        }

        usort($scored, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        $hits = [];
        $perConversation = [];
        foreach ($scored as $candidate) {
            $conversationId = $candidate['conversationId'];
            $used = $perConversation[$conversationId] ?? 0;
            if ($used >= self::MAX_HITS_PER_CONVERSATION) {
                continue;
            }
            $perConversation[$conversationId] = $used + 1;
            $hits[] = [
                'title' => $candidate['title'],
                'date' => $candidate['date'],
                'excerpt' => $candidate['excerpt'],
            ];
            if (count($hits) >= $limit) {
                break;
            }
        }

        return $hits;
    }

    /**
     * Bloc de contexte injecté dans le prompt (chaîne vide si aucune
     * conversation passée pertinente).
     *
     * @param array<int, array{title: string, date: string, excerpt: string}> $hits
     */
    public function section(array $hits): string
    {
        if ($hits === []) {
            return '';
        }
        $lines = [];
        foreach ($hits as $hit) {
            $lines[] = sprintf('- [%s] « %s » : %s', $hit['date'], $hit['title'], $hit['excerpt']);
        }

        return self::SECTION_HEADER."\n".implode("\n", $lines);
    }

    /**
     * Consultation automatique des modes sans outils : le modèle décide d'abord
     * si la question appelle un échange passé (JSON strict, repli sûr sur
     * l'absence de consultation), puis la recherche est exécutée et formatée.
     *
     * @return string bloc de contexte, ou chaîne vide si rien n'est pertinent
     */
    public function recall(ChatConversation $conversation, string $question, ChatMessageLevel $level): string
    {
        if (trim($question) === '') {
            return '';
        }
        $query = $this->decide($conversation, $question, $level);
        if ($query === null) {
            return '';
        }

        return $this->section($this->search($conversation->getUser(), $query, $conversation->getId()));
    }

    /**
     * Décision « consulter ou non » : appel non streamé (profil du mode) et
     * JSON strict. Toute réponse illisible ou tout échec du middleware renvoie
     * null — la génération continue sans consultation, elle ne bloque jamais.
     */
    private function decide(ChatConversation $conversation, string $question, ChatMessageLevel $level): ?string
    {
        $user = 'LANGUE DE RÉPONSE IMPÉRATIVE : '.mb_strtoupper(ChatResearchService::LANGUAGE_NAME)."\n\n"
            ."QUESTION :\n".$question;
        $titles = $this->recentTitles($conversation);
        if ($titles !== []) {
            $user .= "\n\nCONVERSATIONS RÉCENTES DE L'UTILISATEUR (titres et dates, pour situer la question) :\n- "
                .implode("\n- ", $titles);
        }
        $user .= "\n\nDécide : consulter les conversations passées ou répondre sans consultation.";

        try {
            $raw = $this->middlewareClient->chat(
                [
                    ['role' => 'system', 'content' => self::DECISION_PROMPT],
                    ['role' => 'user', 'content' => $user],
                ],
                self::DECISION_MAX_TOKENS,
                0.1,
                $level->value,
            );
            $data = json_decode($this->stripJsonFences($raw), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException|ChatMiddlewareException) {
            return null;
        }
        $query = is_string($data['query'] ?? null) ? trim($data['query']) : '';

        return $query === '' ? null : $query;
    }

    /**
     * Titres des conversations récentes de l'utilisateur (hors conversation
     * courante), actives puis archivées : aident le modèle à repérer un échange
     * antérieur avant de choisir ses mots-clés.
     *
     * @return array<int, string>
     */
    private function recentTitles(ChatConversation $conversation): array
    {
        $user = $conversation->getUser();
        $currentId = $conversation->getId();
        $candidates = array_merge(
            $this->conversations->findActiveByUser($user, self::RECENT_TITLES),
            $this->conversations->findArchivedByUser($user, self::RECENT_TITLES),
        );
        usort(
            $candidates,
            static fn (ChatConversation $a, ChatConversation $b) => $b->getUpdatedAt() <=> $a->getUpdatedAt(),
        );

        $titles = [];
        foreach ($candidates as $candidate) {
            if ($candidate->getId() === $currentId) {
                continue;
            }
            $titles[] = sprintf('%s (%s)', $candidate->getTitle(), $candidate->getUpdatedAt()->format('d/m/Y'));
            if (count($titles) >= self::RECENT_TITLES) {
                break;
            }
        }

        return $titles;
    }

    /**
     * Mots de recherche d'une requête libre, bornés (repli sur la tokenisation
     * et les stopwords de la mémoire utilisateur).
     *
     * @return array<int, string>
     */
    private function queryWords(string $query): array
    {
        return array_slice($this->memory->extractSignificantWords($query, self::MIN_WORD_LENGTH), 0, self::MAX_WORDS);
    }

    /**
     * Nombre de mots de recherche présents dans le titre, le résumé et le
     * contenu du message : les candidats ramenés par le LIKE SQL peuvent ne
     * correspondre que par leurs mots-clés indexés.
     *
     * @param array<int, string> $words
     */
    private function score(ChatMessage $message, ChatConversation $conversation, array $words): int
    {
        $haystack = mb_strtolower($conversation->getTitle().' '.($message->getSummary() ?? '').' '.$message->getContent());
        $score = 0;
        foreach ($words as $word) {
            if (mb_strpos($haystack, $word) !== false) {
                ++$score;
            }
        }

        return $score;
    }

    /**
     * Extrait court du message, centré sur le premier mot trouvé (troncature
     * propre, sur une seule ligne).
     *
     * @param array<int, string> $words
     */
    private function excerpt(ChatMessage $message, array $words): string
    {
        $text = trim($message->getContent());
        if ($text === '') {
            $text = trim($message->getSummary() ?? '');
        }
        if ($text === '') {
            return '';
        }

        $lower = mb_strtolower($text);
        $position = null;
        foreach ($words as $word) {
            $found = mb_strpos($lower, $word);
            if ($found !== false && ($position === null || $found < $position)) {
                $position = $found;
            }
        }

        $start = $position === null ? 0 : max(0, $position - self::EXCERPT_LEAD);
        $excerpt = trim(mb_substr($text, $start, self::EXCERPT_CHARS));
        $excerpt = preg_replace('/\s+/u', ' ', $excerpt) ?? $excerpt;
        if ($start > 0) {
            $excerpt = '…'.$excerpt;
        }
        if (mb_strlen($text) > $start + self::EXCERPT_CHARS) {
            $excerpt .= '…';
        }

        return $excerpt;
    }

    /** Retire les clôtures Markdown ```…``` qu'un petit modèle ajoute parfois autour du JSON. */
    private function stripJsonFences(string $raw): string
    {
        $trimmed = trim($raw);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $m)) {
            return $m[1];
        }

        return $trimmed;
    }
}
