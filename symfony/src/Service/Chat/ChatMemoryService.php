<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mémoire indexée par utilisateur : après chaque réponse assistant, le LLM
 * local produit un résumé + des mots-clés persistés sur le ChatMessage, et
 * consolide au même appel le profil durable de l'utilisateur (faits +
 * préférences) dans ChatUserProfile. À chaque nouveau prompt, les résumés les
 * plus pertinents sont retrouvés par recherche LIKE sur les mots-clés et
 * injectés dans le prompt système, avec le profil complet.
 *
 * Aucun contenu de conversation ni résumé n'est loggé ici.
 */
final readonly class ChatMemoryService
{
    /** Prompt de résumé stable (identique à chaque appel, pour le cache de prompt llama.cpp). */
    private const SUMMARIZE_SYSTEM_PROMPT = "Tu es un module de résumé. Tu réponds UNIQUEMENT en JSON strict, sans texte autour, sous la forme {\"summary\": \"...\", \"keywords\": [\"...\"], \"title\": \"...\", \"profile\": \"...\"}. Le résumé fait 2 à 3 phrases en français ; keywords contient 5 à 10 mots-clés en français, en minuscules, sans doublons ; title est un titre court de la conversation (3 à 6 mots, en français, sans ponctuation finale) ; profile est le profil consolidé de l'utilisateur, en français : uniquement des faits durables et des préférences le concernant (identité, foyer, famille, habitudes, goûts, format de réponse préféré), en conservant les informations du profil fourni qui restent vraies et sans jamais y mettre le contenu éphémère de la conversation, 1200 caractères maximum.";

    private const SUMMARIZE_MAX_TOKENS = 600;

    private const MEMORY_SECTION_HEADER = 'Mémoire (déjà connu) :';

    private const MEMORY_SUMMARY_MAX_CHARS = 300;

    private const PROFILE_SECTION_HEADER = 'Profil utilisateur :';

    private const PROFILE_MAX_CHARS = 1200;

    /** Stopwords FR (liste courte en dur, pas de dépendance). */
    private const STOPWORDS = [
        'alors', 'ainsi', 'après', 'avec', 'avoir', 'bien', 'cela', 'comme', 'dans', 'des', 'deux', 'dois', 'donc', 'être', 'faire', 'fait', 'il', 'elle', 'elles', 'nous', 'vous', 'pour', 'pourquoi', 'mais', 'mes', 'moins', 'mon', 'nos', 'notre', 'plus', 'pour', 'pas', 'peu', 'peut', 'que', 'qui', 'sans', 'sous', 'sur', 'tant', 'tes', 'ton', 'trop', 'très', 'tu', 'voici', 'voilà', 'leur', 'leurs', 'les', 'des', 'une', 'uns', 'aux', 'du', 'de', 'la', 'le', 'et', 'en', 'un', 'ce', 'cette', 'ces', 'se', 'sa', 'son', 'si', 'y', 'a', 'ont', 'être', 'avoir', 'est', 'sont', 'été',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private ChatMessageRepository $messages,
        private ChatUserProfileRepository $profiles,
        private ChatMiddlewareClient $middlewareClient,
    ) {
    }

    /**
     * Fait générer et persister le résumé + les mots-clés d'un message, le
     * profil consolidé de l'utilisateur (même appel LLM, même flush) et
     * renomme la conversation (titre court généré) si elle porte encore le
     * titre par défaut. En cas d'échec (middleware occupé/indisponible, JSON
     * invalide), laisse les champs à null : le sweep retentera plus tard.
     */
    public function summarize(ChatMessage $message): void
    {
        try {
            $user = $message->getConversation()->getUser();
            $currentProfile = $this->profiles->findProfile($user)?->getProfile() ?? '';
            $question = $this->messages->findLastUserMessageBefore($message)?->getContent();
            // Profil interne « fast » : le middleware force alors
            // reasoning_effort=none — sinon LFM3 peut coucher sa réponse dans
            // reasoning_content et laisser content vide (« réponse vide »),
            // le résumé échouant alors silencieusement.
            $raw = $this->middlewareClient->chat(
                [
                    ['role' => 'system', 'content' => self::SUMMARIZE_SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => $this->buildSummarizeInput($message, $question, $currentProfile)],
                ],
                self::SUMMARIZE_MAX_TOKENS,
                0.1,
                ChatMiddlewareClient::PROFILE_INTERNAL,
            );
            $data = $this->parseSummaryJson($raw);
            if ($data === null) {
                return;
            }
            [$summary, $keywords, $title, $profile] = $data;
            $message->setSummary($summary);
            $message->setKeywords($keywords);
            if ($title !== null) {
                $conversation = $message->getConversation();
                // Un titre personnalisé (posé à la création) n'est jamais écrasé.
                if ($conversation->getTitle() === ChatConversation::DEFAULT_TITLE) {
                    $conversation->setTitle($title);
                }
            }
            if ($profile !== null) {
                $this->profiles->storeProfile($user, $profile);
            }
            $this->em->flush();
        } catch (\Throwable) {
            // Échec silencieux : le sweep retentera.
        }
    }

    /**
     * Entrée du summarize : question à l'origine de la réponse + réponse de
     * l'assistant + profil actuel (le LLM consolide ce dernier à partir de
     * l'échange).
     */
    private function buildSummarizeInput(ChatMessage $message, ?string $question, string $currentProfile): string
    {
        $parts = [];
        if ($question !== null) {
            $parts[] = "Question de l'utilisateur :\n".$question;
        }
        $parts[] = "Réponse de l'assistant :\n".$message->getContent();
        $parts[] = 'Profil actuel de l\'utilisateur :'."\n".($currentProfile !== '' ? $currentProfile : '(aucun)');

        return implode("\n\n", $parts);
    }

    /**
     * Retourne les mémoires les plus pertinentes pour un nouveau prompt :
     * score = nombre de mots significatifs du prompt présents dans les
     * mots-clés des messages assistant done de l'utilisateur.
     *
     * @return array<int, array{summary: string, keywords: array<int, string>, score: int}>
     */
    public function findRelevantMemories(DashboardUser $user, string $newPrompt, int $max = 3): array
    {
        $words = $this->extractSignificantWords($newPrompt);
        if ($words === []) {
            return [];
        }

        $scored = [];
        foreach ($this->messages->searchKeywords($user, $words) as $candidate) {
            $keywords = array_map(
                static fn ($keyword) => mb_strtolower(trim((string) $keyword)),
                $candidate->getKeywords() ?? [],
            );
            $score = count(array_intersect($words, $keywords));
            if ($score > 0 && $candidate->getSummary() !== null) {
                $scored[] = ['summary' => $candidate->getSummary(), 'keywords' => $keywords, 'score' => $score];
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
        $words = $this->extractSignificantWords($prompt);
        if ($words === []) {
            return [];
        }

        $best = [];
        foreach ($this->messages->searchKeywords($user, $words) as $candidate) {
            $conversation = $candidate->getConversation();
            $id = $conversation->getId();
            if ($conversation->isArchived()
                || $id === null
                || ($excludeConversationId !== null && $id === $excludeConversationId)) {
                continue;
            }
            $keywords = array_map(
                static fn ($keyword) => mb_strtolower(trim((string) $keyword)),
                $candidate->getKeywords() ?? [],
            );
            $score = count(array_intersect($words, $keywords));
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
     * Bloc texte injecté dans le prompt système, borné (max 3 résumés,
     * ~300 caractères chacun). Chaîne vide si aucune mémoire.
     *
     * @param array<int, array{summary: string, keywords: array<int, string>, score: int}> $memories
     */
    public function buildMemorySection(array $memories): string
    {
        if ($memories === []) {
            return '';
        }
        $lines = [];
        foreach ($memories as $memory) {
            $lines[] = '- '.mb_strimwidth($memory['summary'], 0, self::MEMORY_SUMMARY_MAX_CHARS, '…');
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
     * Mots significatifs d'un texte : minuscules, au moins 4 caractères,
     * hors stopwords FR, sans doublons.
     *
     * @return array<int, string>
     */
    public function extractSignificantWords(string $text): array
    {
        preg_match_all('/[a-zàâäéèêëîïôöùûüç]+/u', mb_strtolower($text), $matches);
        $words = array_filter(
            $matches[0],
            static fn (string $word) => mb_strlen($word) >= 4 && !in_array($word, self::STOPWORDS, true),
        );

        return array_values(array_unique($words));
    }

    /**
     * Parse la réponse du LLM : JSON strict, tolère les blocs ```json ... ```.
     * Les champs "title" et "profile" sont optionnels (rétrocompatibilité
     * avec un ancien prompt mis en cache côté llama.cpp).
     *
     * @return array{0: string, 1: array<int, string>, 2: string|null, 3: string|null}|null [summary, keywords, title, profile] ou null si invalide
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
        // Profile absent ou vide → null : le profil existant est conservé tel quel.
        $profile = $data['profile'] ?? null;
        $profile = is_string($profile) ? trim(mb_substr($profile, 0, self::PROFILE_MAX_CHARS)) : null;
        if ($profile === '') {
            $profile = null;
        }

        return [trim($summary), $keywords, $title, $profile];
    }
}
