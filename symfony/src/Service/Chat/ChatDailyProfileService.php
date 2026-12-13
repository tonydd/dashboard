<?php

namespace App\Service\Chat;

use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Consolidation nocturne du profil mémorisé d'un utilisateur : reprend les
 * échanges de la journée terminée (00:00 → 00:00 Europe/Paris) et réécrit le
 * profil durable dans ChatUserProfile, avec le raisonnement activé (profil
 * middleware « deep », budget large).
 *
 * Seul écrivain du profil : ChatMemoryService::summarize() ne produit plus que
 * résumé + mots-clés + titre. Un profil manuel importé (app:chat:profile:import)
 * est donc conservé jusqu'à la consolidation suivante, qui en garde ce qui
 * reste vrai.
 *
 * Le modèle voit d'abord un condensé de la journée (titres + résumés, sans
 * contenu complet) ; s'il a un doute, il peut demander la lecture d'une ou
 * plusieurs conversations de la journée ({"read": [ids]}) et le service la lui
 * fournit avant de conclure. Les lectures sont toujours scopées à
 * l'utilisateur courant : un identifiant halluciné ou emprunté à un autre
 * compte ne renvoie rien.
 */
final readonly class ChatDailyProfileService
{
    public const TIMEZONE = 'Europe/Paris';

    /**
     * Profil middleware utilisé : `deep` (raisonnement `high`, 3000 jetons par
     * défaut), éditable dans l'admin « Chat IA » comme les autres profils.
     * Inutile d'ajouter un profil au middleware : sur LFM3-1.7B les niveaux
     * low/medium/high sont quasi indifférenciés, seul « aucun vs activé »
     * compte (voir la page admin « Raisonnement (thinking) »).
     */
    public const PROFILE_DAILY = 'deep';

    /**
     * Prompt système de la consolidation : constante sans placeholder (règle 1
     * de docs/PROMPT_CACHE.md). Le profil courant, la journée et les extraits
     * demandés sont dans le message user. Le plafond de 2400 caractères est la
     * valeur littérale de ChatMemoryService::PROFILE_MAX_CHARS : ne pas
     * interpoler ici, cela romprait le cache KV.
     */
    private const DAILY_PROFILE_SYSTEM_PROMPT = "Tu es un module de consolidation de profil utilisateur. Tu réponds UNIQUEMENT en JSON strict, sans texte autour. Tu reçois le profil actuel d'un utilisateur et le condensé des échanges d'une journée. Réponds soit {\"profile\": \"...\"} avec le profil consolidé, soit {\"read\": [1, 2]} pour demander la lecture complète d'au plus trois conversations de la journée quand le condensé ne suffit pas à trancher ; après cette lecture, réponds obligatoirement par {\"profile\": \"...\"}. Le profil est en français, fait au plus 2400 caractères, et ne contient que des faits durables et des préférences concernant l'utilisateur (identité, foyer, famille, habitudes, goûts, format de réponse préféré) : conserve les informations du profil actuel qui restent vraies, corrige celles que la journée contredit, n'invente rien et n'y mets jamais le contenu éphémère des conversations.";

    /** Budget de sortie : le raisonnement consomme une part, le JSON du profil fait jusqu'à ~800 jetons. */
    private const MAX_TOKENS = 2000;

    /** Plafond du condensé envoyé au modèle (caractères, hors profil courant). */
    private const MAX_INPUT_CHARS = 12000;

    /** Longueur maximale d'un message reprise dans le condensé (faute de résumé). */
    private const MAX_MESSAGE_CHARS = 400;

    /** Aller-retour de lecture autorisé : un seul, pour borner la durée du job. */
    private const MAX_DETAIL_ROUNDS = 1;

    /** Plafond des extraits renvoyés au modèle, toutes conversations confondues. */
    private const MAX_DETAIL_CHARS = 8000;

    /** Nombre maximal de conversations lisibles en détail dans une demande. */
    private const MAX_DETAIL_CONVERSATIONS = 3;

    public function __construct(
        private ChatMessageRepository $messages,
        private ChatUserProfileRepository $profiles,
        private ChatMiddlewareClient $middlewareClient,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Consolide le profil de chaque utilisateur ayant échangé la veille.
     *
     * @param \DateTimeImmutable|null $now instant de référence (tests) ; la
     *                                      journée traitée est celle qui précède
     *                                      sa date dans le fuseau Europe/Paris
     * @return int nombre de profils réécrits
     */
    public function consolidate(?\DateTimeImmutable $now = null): int
    {
        $timezone = new \DateTimeZone(self::TIMEZONE);
        $end = ($now ?? new \DateTimeImmutable())->setTimezone($timezone)->setTime(0, 0);
        $start = $end->modify('-1 day');

        /** @var array<int, array{user: DashboardUser, messages: list<ChatMessage>}> $byUser */
        $byUser = [];
        foreach ($this->messages->findAssistantDoneBetween($start, $end) as $message) {
            $user = $message->getConversation()->getUser();
            $key = $user->getId() ?? spl_object_id($user);
            $byUser[$key] ??= ['user' => $user, 'messages' => []];
            $byUser[$key]['messages'][] = $message;
        }

        $updated = 0;
        foreach ($byUser as $entry) {
            if ($this->consolidateUser($entry['user'], $entry['messages'], $start, $end)) {
                ++$updated;
            }
        }

        return $updated;
    }

    /**
     * @param list<ChatMessage> $messages messages assistant terminés de la journée
     */
    private function consolidateUser(DashboardUser $user, array $messages, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        try {
            $userContent = sprintf(
                "Profil actuel de l'utilisateur :\n%s\n\nJournée du %s (condensé des échanges, du plus ancien au plus récent) :\n%s",
                $this->currentProfile($user),
                $start->format('d/m/Y'),
                $this->buildDigest($messages),
            );

            for ($round = 0; ; ++$round) {
                $answer = $this->parseAnswer($this->askModel($userContent));
                if ($answer === null) {
                    $this->logger->warning('Chat : consolidation nocturne illisible (JSON non parsable), le profil est laissé tel quel.');

                    return false;
                }
                if ($answer['profile'] !== null) {
                    $this->profiles->storeProfile($user, $answer['profile']);
                    $this->em->flush();

                    return true;
                }
                $ids = $answer['read'];
                if ($ids === [] || $round >= self::MAX_DETAIL_ROUNDS) {
                    $this->logger->warning('Chat : consolidation nocturne sans profil ni lecture exploitable, le profil est laissé tel quel.');

                    return false;
                }
                $details = $this->readDetails($user, $ids, $start, $end);
                if ($details === '') {
                    // Identifiants inconnus ou hors journée : on redemande une
                    // conclusion sans nouvelle lecture possible.
                    $userContent .= "\n\nAucun message lisible pour les conversations demandées : conclus avec le condensé disponible.";
                    continue;
                }
                $userContent .= "\n\nDÉTAIL DES CONVERSATIONS DEMANDÉES (messages complets, tronqués) :\n".$details;
            }
        } catch (\Throwable $e) {
            // Middleware occupé (lfm3-distill), indisponible, etc. : la
            // consolidation de la nuit suivante reprendra le profil en l'état.
            $this->logger->warning('Chat : consolidation nocturne du profil interrompue.', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return false;
        }
    }

    private function currentProfile(DashboardUser $user): string
    {
        $profile = $this->profiles->findProfile($user)?->getProfile();

        return $profile === null || trim($profile) === '' ? '(aucun)' : $profile;
    }

    /**
     * Condensé par conversation : identifiant (pour une demande de lecture),
     * titre, puis les résumés du jour (ou le début du message faute de résumé).
     * Les conversations les plus récentes sont conservées en priorité quand le
     * plafond de caractères est atteint.
     *
     * @param list<ChatMessage> $messages
     */
    private function buildDigest(array $messages): string
    {
        /** @var array<int, array{title: string, lines: list<string>}> $byConversation */
        $byConversation = [];
        foreach ($messages as $message) {
            $conversation = $message->getConversation();
            $id = $conversation->getId();
            if ($id === null) {
                continue;
            }
            $summary = $message->getSummary() ?? trim(mb_substr($message->getContent(), 0, self::MAX_MESSAGE_CHARS));
            if ($summary === '') {
                continue;
            }
            $byConversation[$id] ??= ['title' => $conversation->getTitle(), 'lines' => []];
            $byConversation[$id]['lines'][] = $summary;
        }

        $lines = [];
        $budget = self::MAX_INPUT_CHARS;
        foreach (array_reverse($byConversation, true) as $id => $entry) {
            $line = sprintf('- conversation #%d « %s » : %s', $id, $entry['title'], implode(' | ', $entry['lines']));
            $length = mb_strlen($line);
            if ($length > $budget) {
                break;
            }
            $budget -= $length;
            $lines[] = $line;
        }

        return implode("\n", array_reverse($lines));
    }

    /**
     * Messages complets des conversations demandées, dans la journée, scopés à
     * l'utilisateur : un identifiant appartenant à un autre compte ne renvoie
     * rien.
     *
     * @param list<int> $conversationIds
     */
    private function readDetails(DashboardUser $user, array $conversationIds, \DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        $ids = array_slice(array_values(array_unique($conversationIds)), 0, self::MAX_DETAIL_CONVERSATIONS);
        $messages = $this->messages->findBetweenForUserConversations($user, $ids, $start, $end);

        $blocks = [];
        $budget = self::MAX_DETAIL_CHARS;
        foreach ($messages as $message) {
            $block = sprintf('%s : %s', $message->getRole()->value, trim(mb_substr($message->getContent(), 0, self::MAX_MESSAGE_CHARS)));
            $length = mb_strlen($block);
            if ($length > $budget) {
                $blocks[] = '[…]';
                break;
            }
            $budget -= $length;
            $blocks[] = $block;
        }

        return implode("\n", $blocks);
    }

    private function askModel(string $userContent): string
    {
        return $this->middlewareClient->chat(
            [
                ['role' => 'system', 'content' => self::DAILY_PROFILE_SYSTEM_PROMPT],
                ['role' => 'user', 'content' => $userContent],
            ],
            self::MAX_TOKENS,
            0.1,
            self::PROFILE_DAILY,
        );
    }

    /**
     * Réponse du modèle : `profile` (profil consolidé) ou `read` (identifiants
     * de conversations à lire). Tolère les blocs ```json ... ```.
     *
     * @return array{profile: string|null, read: list<int>}|null null si la réponse n'est pas exploitable
     */
    private function parseAnswer(string $raw): ?array
    {
        $text = trim($raw);
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $text, $matches)) {
            $text = trim($matches[1]);
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            return null;
        }

        $profile = $data['profile'] ?? null;
        if (is_string($profile) && trim($profile) !== '') {
            return ['profile' => trim(mb_substr($profile, 0, ChatMemoryService::PROFILE_MAX_CHARS)), 'read' => []];
        }

        $read = $data['read'] ?? null;
        if (is_array($read)) {
            $ids = [];
            foreach ($read as $id) {
                if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                    $ids[] = (int) $id;
                }
            }

            return ['profile' => null, 'read' => $ids];
        }

        return null;
    }
}
