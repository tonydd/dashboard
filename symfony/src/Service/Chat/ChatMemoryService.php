<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Mémoire indexée par utilisateur : après chaque réponse assistant, le LLM
 * local produit un résumé + des mots-clés persistés sur le ChatMessage. À
 * chaque nouveau prompt, les résumés les plus pertinents sont retrouvés par
 * recherche LIKE sur les mots-clés et injectés dans le prompt système, avec le
 * profil complet.
 *
 * Le profil durable (ChatUserProfile) n'est PAS écrit ici : il l'est une fois
 * par nuit par ChatDailyProfileService, seul écrivain, qui reprend la journée
 * entière avec le raisonnement activé.
 *
 * La comparaison mots-clés ↔ prompt est normalisée (minuscules, accents
 * pliés, pluriel naïf) des deux côtés, et pondérée par la récence : un
 * échange récent l'emporte sur un ancien à mots-clés égaux.
 *
 * Aucun contenu de conversation ni résumé n'est loggé ici.
 */
final readonly class ChatMemoryService
{
    /** Prompt de résumé stable (identique à chaque appel, pour le cache de prompt llama.cpp). */
    private const SUMMARIZE_SYSTEM_PROMPT = "Tu es un module de résumé. Tu réponds UNIQUEMENT en JSON strict, sans texte autour, sous la forme {\"summary\": \"...\", \"keywords\": [\"...\"], \"title\": \"...\"}. Le résumé fait 2 à 3 phrases en français ; keywords contient 5 à 10 mots-clés en français, en minuscules, sans doublons, couvrant le sujet de l'échange (question et réponse, pas seulement la réponse) ; title est un titre court de la conversation (3 à 6 mots, en français, sans ponctuation finale).";

    private const SUMMARIZE_MAX_TOKENS = 1000;

    public const MEMORY_SECTION_HEADER = 'SOUVENIRS DE CONVERSATIONS PASSÉES (contexte personnel de l\'utilisateur : jamais des preuves documentaires) :';

    private const MEMORY_SUMMARY_MAX_CHARS = 300;

    public const PROFILE_SECTION_HEADER = 'Profil utilisateur :';

    /** Longueur du profil transmis au prompt ; plafond appliqué par ChatDailyProfileService à l'écriture. */
    public const PROFILE_MAX_CHARS = 2400;

    /**
     * Plafond du profil filtré sur la question (ChatContextScope::Relevant) : le
     * rédacteur n'a besoin que des lignes qui touchent la question, pas des
     * 2400 caractères du profil complet.
     */
    public const PROFILE_RELEVANT_MAX_CHARS = 800;

    /** Pliage d'accents pour la comparaison mots-clés ↔ prompt (même alphabet que la regex d'extraction). */
    private const ACCENT_MAP = ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c'];

    /** Stopwords FR (liste courte en dur, pas de dépendance). */
    private const STOPWORDS = [
        'alors', 'ainsi', 'après', 'avec', 'avoir', 'bien', 'cela', 'comme', 'dans', 'des', 'deux', 'dois', 'donc', 'être', 'faire', 'fait', 'il', 'elle', 'elles', 'nous', 'vous', 'pour', 'pourquoi', 'mais', 'mes', 'moins', 'mon', 'nos', 'notre', 'plus', 'pour', 'pas', 'peu', 'peut', 'que', 'qui', 'sans', 'sous', 'sur', 'tant', 'tes', 'ton', 'trop', 'très', 'tu', 'voici', 'voilà', 'leur', 'leurs', 'les', 'des', 'une', 'uns', 'aux', 'du', 'de', 'la', 'le', 'et', 'en', 'un', 'ce', 'cette', 'ces', 'se', 'sa', 'son', 'si', 'y', 'a', 'ont', 'être', 'avoir', 'est', 'sont', 'été',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private ChatMessageRepository $messages,
        private ChatUserProfileRepository $profiles,
        private ChatMiddlewareClient $middlewareClient,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Fait générer et persister le résumé + les mots-clés d'un message, le
     * profil consolidé de l'utilisateur (même appel LLM, même flush) et
     * renomme la conversation (titre court généré) si elle porte encore le
     * titre par défaut. En cas d'échec (middleware occupé/indisponible, JSON
     * invalide), laisse les champs à null et incrémente le compteur de
     * tentatives : le sweep retentera jusqu'à ChatMessageRepository::
     * MAX_SUMMARY_ATTEMPTS, puis abandonnera le message.
     */
    public function summarize(ChatMessage $message): void
    {
        try {
            $question = $this->messages->findLastUserMessageBefore($message)?->getContent();
            // Profil interne « fast » : le middleware force alors
            // reasoning_effort=none — sinon LFM3 peut coucher sa réponse dans
            // reasoning_content et laisser content vide (« réponse vide »),
            // le résumé échouant alors silencieusement.
            $raw = $this->middlewareClient->chat(
                [
                    ['role' => 'system', 'content' => self::SUMMARIZE_SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => $this->buildSummarizeInput($message, $question)],
                ],
                self::SUMMARIZE_MAX_TOKENS,
                0.1,
                ChatMiddlewareClient::PROFILE_INTERNAL,
            );
            $data = $this->parseSummaryJson($raw);
            if ($data === null) {
                // Sans ce log, une réponse non-JSON (ex. tronquée par max_tokens)
                // échouerait silencieusement et la mémoire ne se mettrait plus à jour.
                $this->registerSummaryFailure($message, 'Chat : résumé LLM invalide (JSON non parsable), le sweep retentera.');

                return;
            }
            [$summary, $keywords, $title] = $data;
            $message->setSummary($summary);
            $message->setKeywords($keywords);
            if ($title !== null) {
                $conversation = $message->getConversation();
                // Un titre personnalisé (posé à la création) n'est jamais écrasé.
                if ($conversation->getTitle() === ChatConversation::DEFAULT_TITLE) {
                    $conversation->setTitle($title);
                }
            }
            $this->em->flush();
        } catch (\Throwable $e) {
            // Échec : le sweep retentera (jusqu'au plafond de tentatives). On
            // log le motif, jamais le contenu.
            $this->registerSummaryFailure($message, 'Chat : summarize a échoué, le sweep retentera.', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Enregistre un échec de résumé : incrémente le compteur de tentatives du
     * message (persisté, plafonné) et log le motif — jamais le contenu.
     *
     * Au plafond (ChatMessageRepository::MAX_SUMMARY_ATTEMPTS) le sweep cesse
     * de reprendre le message : c'est la seule chose qui arrête la boucle, le
     * handler Messenger avalant l'exception (aucun échec côté `failed`), et un
     * message resté `summary IS NULL` sinon réélu à chaque tick.
     *
     * @param array<string, mixed> $context
     */
    private function registerSummaryFailure(ChatMessage $message, string $logMessage, array $context = []): void
    {
        $attempts = min($message->getSummaryAttempts() + 1, ChatMessageRepository::MAX_SUMMARY_ATTEMPTS);
        $message->setSummaryAttempts($attempts);
        try {
            $this->em->flush();
        } catch (\Throwable) {
            // Un compteur non persisté ne doit pas masquer l'échec d'origine.
        }

        $context['attempts'] = $attempts;
        $context['max_attempts'] = ChatMessageRepository::MAX_SUMMARY_ATTEMPTS;
        if ($attempts >= ChatMessageRepository::MAX_SUMMARY_ATTEMPTS) {
            $this->logger->warning('Chat : résumé abandonné après le plafond de tentatives, nouvel essai manuel via app:chat:summarize --message-id.', $context);

            return;
        }

        $this->logger->warning($logMessage, $context);
    }

    /**
     * Entrée du summarize : question à l'origine de la réponse + réponse de
     * l'assistant. Le profil n'y entre plus (consolidation nocturne).
     */
    private function buildSummarizeInput(ChatMessage $message, ?string $question): string
    {
        $parts = [];
        if ($question !== null) {
            $parts[] = "Question de l'utilisateur :\n".$question;
        }
        $parts[] = "Réponse de l'assistant :\n".$message->getContent();

        return implode("\n\n", $parts);
    }

    /**
     * Retourne les mémoires les plus pertinentes pour un nouveau prompt :
     * score = nombre de mots significatifs (normalisés) du prompt présents
     * dans les mots-clés des messages assistant done de l'utilisateur, avec
     * un bonus de récence. La date de l'échange est renvoyée pour être
     * affichée dans la section mémoire du prompt.
     *
     * @return array<int, array{summary: string, keywords: array<int, string>, score: int, date: string|null}>
     */
    public function findRelevantMemories(DashboardUser $user, string $newPrompt, int $max = 3): array
    {
        [$rawWords, $normWords] = $this->significantWords($newPrompt);
        if ($rawWords === []) {
            return [];
        }

        $scored = [];
        foreach ($this->messages->searchKeywords($user, $this->searchWords($rawWords, $normWords)) as $candidate) {
            $keywords = $this->normalizeKeywords($candidate->getKeywords() ?? []);
            $score = count(array_intersect($normWords, $keywords));
            if ($score > 0 && $candidate->getSummary() !== null) {
                $scored[] = [
                    'summary' => $candidate->getSummary(),
                    'keywords' => $keywords,
                    'score' => $score + $this->recencyBonus($candidate->getFinishedAt()),
                    'date' => $candidate->getFinishedAt()?->format('d/m/Y'),
                ];
            }
        }

        usort($scored, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($scored, 0, $max);
    }

    /**
     * Conversations les plus proches d'un brouillon de prompt (suggestions
     * pré-envoi, sans appel LLM) : même recherche que la mémoire, mais
     * dédoublonnée par conversation (meilleur score conservé) et hors
     * conversations archivées et de la conversation courante.
     *
     * @return array<int, array{id: int, title: string, updatedAt: \DateTimeImmutable, score: int}>
     */
    public function findSimilarConversations(DashboardUser $user, string $prompt, ?int $excludeConversationId = null, int $max = 3): array
    {
        [$rawWords, $normWords] = $this->significantWords($prompt);
        if ($rawWords === []) {
            return [];
        }

        $best = [];
        foreach ($this->messages->searchKeywords($user, $this->searchWords($rawWords, $normWords)) as $candidate) {
            $conversation = $candidate->getConversation();
            $id = $conversation->getId();
            if ($conversation->isArchived()
                || $id === null
                || ($excludeConversationId !== null && $id === $excludeConversationId)) {
                continue;
            }
            $keywords = $this->normalizeKeywords($candidate->getKeywords() ?? []);
            $score = count(array_intersect($normWords, $keywords));
            if ($score > 0 && $candidate->getSummary() !== null
                && (!isset($best[$id]) || $score > $best[$id]['score'])) {
                $best[$id] = [
                    'id' => $id,
                    'title' => $conversation->getTitle(),
                    'updatedAt' => $conversation->getUpdatedAt(),
                    'score' => $score,
                ];
            }
        }

        $similar = array_values($best);
        usort($similar, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($similar, 0, $max);
    }

    /**
     * Bloc texte des souvenirs pertinents, borné (max 3 résumés, ~300
     * caractères chacun). Chaîne vide si aucune mémoire. Les modes locaux
     * l'ajoutent en fin du message user courant et non au prompt système : la
     * sélection dépend de la question posée, donc l'y placer invaliderait le
     * préfixe mis en cache par llama.cpp à chaque tour.
     *
     * @param array<int, array{summary: string, keywords: array<int, string>, score: int, date: string|null}> $memories
     */
    public function buildMemorySection(array $memories): string
    {
        if ($memories === []) {
            return '';
        }
        $lines = [];
        foreach ($memories as $memory) {
            $prefix = is_string($memory['date'] ?? null) && $memory['date'] !== ''
                ? '['.$memory['date'].'] '
                : '';
            $lines[] = '- '.$prefix.mb_strimwidth($memory['summary'], 0, self::MEMORY_SUMMARY_MAX_CHARS, '…');
        }

        return self::MEMORY_SECTION_HEADER."\n".implode("\n", $lines);
    }

    /**
     * Bloc texte du profil durable de l'utilisateur (faits + préférences),
     * injecté dans le prompt système avant la section mémoire. Chaîne vide
     * si aucun profil encore extrait.
     */
    public function buildProfileSection(DashboardUser $user): string
    {
        $profile = $this->profiles->findProfile($user)?->getProfile();
        if ($profile === null || trim($profile) === '') {
            return '';
        }

        return self::PROFILE_SECTION_HEADER."\n".mb_strimwidth($profile, 0, self::PROFILE_MAX_CHARS, '…');
    }

    /**
     * Bloc du profil durable réduit aux lignes qui touchent la question
     * courante : même comparaison mots-clés normalisée que la mémoire, donc aucun
     * appel LLM supplémentaire. Le profil est du texte libre écrit par la
     * consolidation nocturne, découpé ici en lignes ; sont conservées, dans
     * l'ordre du profil, celles dont un mot significatif est repris par la
     * question, jusqu'au plafond PROFILE_RELEVANT_MAX_CHARS.
     *
     * Aucune ligne ne correspond (question sans rapport avec le profil, simple
     * confirmation) : chaîne vide. Mieux vaut ne rien transmettre que le profil
     * entier à un appel où il ne change pas la réponse.
     */
    public function buildRelevantProfileSection(DashboardUser $user, string $question): string
    {
        $profile = $this->profiles->findProfile($user)?->getProfile();
        if ($profile === null || trim($profile) === '') {
            return '';
        }
        [, $questionWords] = $this->significantWords($question);
        if ($questionWords === []) {
            return '';
        }
        $lines = [];
        $length = 0;
        foreach (preg_split('/\R/u', $profile) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [, $lineWords] = $this->significantWords($line);
            if (array_intersect($questionWords, $lineWords) === []) {
                continue;
            }
            $size = mb_strlen($line);
            if ($length + $size > self::PROFILE_RELEVANT_MAX_CHARS) {
                continue;
            }
            $lines[] = '- '.$line;
            $length += $size;
        }

        return $lines === [] ? '' : self::PROFILE_SECTION_HEADER."\n".implode("\n", $lines);
    }

    /**
     * Mots significatifs d'un texte : minuscules, au moins $minLength
     * caractères (4 par défaut), hors stopwords FR, sans doublons.
     *
     * @return array<int, string>
     */
    public function extractSignificantWords(string $text, int $minLength = 4): array
    {
        return $this->significantWords($text, $minLength)[0];
    }

    /**
     * Mots significatifs d'un texte, en double variante : la forme brute
     * (pour le LIKE SQL sur les mots-clés stockés) et la forme normalisée
     * (pour le scoring).
     *
     * @return array{0: array<int, string>, 1: array<int, string>} [bruts, normalisés]
     */
    private function significantWords(string $text, int $minLength = 4): array
    {
        preg_match_all('/[a-zàâäéèêëîïôöùûüç]+/u', mb_strtolower($text), $matches);
        $words = array_filter(
            $matches[0],
            static fn (string $word) => mb_strlen($word) >= $minLength && !in_array($word, self::STOPWORDS, true),
        );
        $raw = array_values(array_unique($words));
        $normalized = array_values(array_unique(array_map(
            fn (string $word) => $this->normalizeWord($word),
            $raw,
        )));

        return [$raw, $normalized];
    }

    /**
     * Normalisation légère pour la comparaison mots-clés ↔ prompt : minuscules,
     * accents pliés (é→e) et pluriel naïf (dernier s/x retiré). Appliquée des
     * deux côtés, « chaudières » et « chaudière » (ou « électricité » et
     * « electricite ») se correspondent.
     */
    private function normalizeWord(string $word): string
    {
        $folded = strtr($word, self::ACCENT_MAP);
        if (mb_strlen($folded) >= 5 && str_ends_with($folded, 's')) {
            $folded = mb_substr($folded, 0, -1);
        }

        return $folded;
    }

    /**
     * @param array<int, string> $keywords mots-clés stockés (sortie LLM, bruts)
     * @return array<int, string> mots-clés normalisés pour le scoring
     */
    private function normalizeKeywords(array $keywords): array
    {
        $normalized = [];
        foreach ($keywords as $keyword) {
            // Un mot-clé stocké peut être une expression (« pompe à chaleur ») :
            // chaque mot y est normalisé individuellement.
            foreach (preg_split('/\s+/u', trim((string) $keyword)) ?: [] as $part) {
                if ($part !== '') {
                    $normalized[] = $this->normalizeWord($part);
                }
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Mots transmis au LIKE SQL : formes brutes ET normalisées, pour ne perdre
     * aucun candidat (le scoring normalisé départage ensuite).
     *
     * @param array<int, string> $rawWords
     * @param array<int, string> $normWords
     * @return array<int, string>
     */
    private function searchWords(array $rawWords, array $normWords): array
    {
        return array_values(array_unique([...$rawWords, ...$normWords]));
    }

    /**
     * Bonus de récence du score mémoire : un échange de moins de 7 jours
     * vaut +2, de moins de 30 jours +1. Rend les souvenirs récents plus
     * susceptibles d'être pertinents que d'anciens à mots-clés égaux.
     */
    public function recencyBonus(?\DateTimeImmutable $finishedAt): int
    {
        if ($finishedAt === null) {
            return 0;
        }
        $ageDays = (new \DateTimeImmutable())->getTimestamp() - $finishedAt->getTimestamp();
        $ageDays = (int) ($ageDays / 86400);

        return $ageDays < 7 ? 2 : ($ageDays < 30 ? 1 : 0);
    }

    /**
     * Parse la réponse du LLM : JSON strict, tolère les blocs ```json ... ```.
     * Le champ "title" est optionnel (rétrocompatibilité avec un ancien prompt
     * mis en cache côté llama.cpp) ; un éventuel champ "profile" est ignoré.
     *
     * @return array{0: string, 1: array<int, string>, 2: string|null}|null [summary, keywords, title] ou null si invalide
     */
    private function parseSummaryJson(string $raw): ?array
    {
        $text = trim($raw);
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            return null;
        }
        $summary = $data['summary'] ?? null;
        $keywords = $data['keywords'] ?? null;
        if (!is_string($summary) || trim($summary) === '' || !is_array($keywords)) {
            return null;
        }
        $keywords = array_values(array_filter(array_map(
            static fn ($keyword) => is_string($keyword) ? trim($keyword) : '',
            $keywords,
        ), static fn (string $keyword) => $keyword !== ''));
        $title = $data['title'] ?? null;
        $title = is_string($title) ? mb_substr(trim($title), 0, 200) : null;
        if ($title === '') {
            $title = null;
        }
        return [trim($summary), $keywords, $title];
    }
}
