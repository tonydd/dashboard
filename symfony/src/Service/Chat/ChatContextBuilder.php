<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatContextScope;
use App\Enum\ChatMessageRole;
use App\Repository\ChatMessageRepository;

/**
 * Construit le prompt OpenAI d'une conversation : un system prompt stable
 * (identique à chaque appel, pour maximiser le cache de prompt llama.cpp en
 * local), enrichi de la section « profil » de l'utilisateur quand il est
 * fourni, suivi des derniers messages de la conversation (fenêtre glissante).
 * buildPro() utilise le system prompt « expert » du mode pro (Mistral) et
 * buildSynthesis() le prompt de synthèse des modes locaux (Recherche/Réflexion),
 * où le dernier message user porte la question courante et les sources.
 * Tous les modes placent le profil utilisateur dans le system prompt, derrière
 * la constante du mode : il est durable (réécrit une fois par nuit par
 * ChatDailyProfileService), donc il appartient au préfixe réutilisé par le
 * cache KV. La mémoire, elle, dépend de la question courante : elle reste en
 * fin du message user, ajoutée par buildSynthesis().
 */
final readonly class ChatContextBuilder
{
    private const SYSTEM_PROMPT = "Tu es l'assistant du tableau de bord domestique de la maison. Tu réponds de façon concise et factuelle, toujours en français. Si tu ne sais pas, dis-le clairement.";

    private const PRO_SYSTEM_PROMPT = <<<'PROMPT'
Tu es un expert de très haut niveau, reconnu pour la rigueur et la fiabilité de tes réponses.
Considère la question de l'utilisateur comme très pointue : elle mérite une réponse exacte, structurée et approfondie.
Vérifie chaque fait avant de l'énoncer (fact-checking) et indique tes sources quand c'est pertinent.
Ne extrapole jamais : si tu n'es pas certain d'une information, réponds explicitement « je ne sais pas » plutôt que d'inventer ou d'halluciner une réponse.
Réponds toujours en français, de manière claire, factuelle et sans remplissage.
PROMPT;

    public function __construct(
        private ChatMessageRepository $messages,
        private ChatMemoryService $memoryService,
    ) {
    }

    /**
     * @return array<int, array{role: string, content: string}>
     */
    public function build(ChatConversation $conversation, ?DashboardUser $user = null, int $window = 20): array
    {
        return $this->buildWithSystem(self::SYSTEM_PROMPT, $conversation, $user, $window);
    }

    /**
     * Variante mode pro : même historique + mémoire, mais system prompt « expert ».
     *
     * @return array<int, array{role: string, content: string}>
     */
    public function buildPro(ChatConversation $conversation, ?DashboardUser $user = null, int $window = 20): array
    {
        return $this->buildWithSystem(self::PRO_SYSTEM_PROMPT, $conversation, $user, $window);
    }

    /**
     * Prompt de synthèse des modes locaux : l'historique est transmis en tours
     * user/assistant réels, et le dernier message user est remplacé par
     * $currentUserContent (question courante + extraits des sources), pour que
     * le modèle traite les questions de suivi comme un vrai échange et non
     * comme un texte collé. Le system prompt fourni par l'appelant contient
     * déjà la règle de langue de la synthèse.
     *
     * Le system reçoit le profil durable (réécrit une fois par nuit par
     * ChatDailyProfileService), pas la mémoire : profil stable = préfixe
     * réutilisé par le cache KV, alors que la mémoire dépend de la question
     * courante et reste en fin de $currentUserContent.
     *
     * $scope décide de ce que reçoivent les sections personnelles : le rédacteur
     * d'une recherche n'a besoin que du profil touchant la question
     * (ChatContextScope::Relevant), l'évaluateur de suffisance d'aucune
     * (ChatContextScope::None). Le défaut reste le comportement historique.
     *
     * $relevanceText est le texte sur lequel la sélection du profil pertinent se
     * fait (question + requêtes + sujets des sources) : les libellés et
     * instructions du message user ne doivent pas y entrer, ils feraient
     * correspondre des lignes du profil sans rapport avec la demande.
     *
     * @return array<int, array{role: string, content: string}>
     */
    public function buildSynthesis(string $systemPrompt, ChatConversation $conversation, ?DashboardUser $user, string $currentUserContent, int $window = 20, ChatContextScope $scope = ChatContextScope::Full, string $relevanceText = ''): array
    {
        $recent = $this->recentTurns($conversation, $window);
        $lastUserMessage = $this->lastUserMessage($recent);

        $prompt = [['role' => 'system', 'content' => $systemPrompt.$this->profileSection($user, $scope, $lastUserMessage, $relevanceText)]];
        foreach ($recent as $message) {
            if ($lastUserMessage !== null && $message === $lastUserMessage) {
                // Question courante : jamais dupliquée dans l'historique.
                continue;
            }
            $prompt[] = ['role' => $message->getRole()->value, 'content' => $message->getContent()];
        }
        $prompt[] = [
            'role' => 'user',
            'content' => $currentUserContent.$this->memorySection($user, $lastUserMessage, $scope),
        ];

        return $prompt;
    }

    /**
     * Volumes d'un prompt déjà construit, pour l'instrumentation du pipeline :
     * taille totale, part du profil et part de la mémoire. Seuls les volumes sont
     * journalisés, jamais le contenu (données personnelles).
     *
     * @param array<int, array{role: string, content: string}> $messages
     *
     * @return array{total_chars: int, profile_chars: int, memory_chars: int}
     */
    public function contextStats(array $messages): array
    {
        $total = 0;
        $profile = 0;
        $memory = 0;
        foreach ($messages as $message) {
            $content = (string) ($message['content'] ?? '');
            $total += mb_strlen($content);
            $profile += $this->sectionChars($content, ChatMemoryService::PROFILE_SECTION_HEADER, ChatMemoryService::MEMORY_SECTION_HEADER);
            $memory += $this->sectionChars($content, ChatMemoryService::MEMORY_SECTION_HEADER);
        }

        return ['total_chars' => $total, 'profile_chars' => $profile, 'memory_chars' => $memory];
    }

    /**
     * Variante sans lecture en base : l'historique est fourni explicitement et
     * aucune section « profil » ou « mémoire » n'est ajoutée. Réservée au rejeu
     * hors base du pipeline de distillation, qui ne transmet que des messages
     * déjà anonymisés et ne doit donc pas y mêler de données personnelles.
     *
     * @param array<int, array{role: string, content: string}> $history messages antérieurs au message courant
     *
     * @return array<int, array{role: string, content: string}>
     */
    public function buildSynthesisFromMessages(string $systemPrompt, array $history, string $currentUserContent): array
    {
        $prompt = [['role' => 'system', 'content' => $systemPrompt]];
        foreach ($history as $message) {
            $prompt[] = ['role' => $message['role'], 'content' => $message['content']];
        }
        $prompt[] = ['role' => 'user', 'content' => $currentUserContent];

        return $prompt;
    }

    /**
     * @return array<int, array{role: string, content: string}>
     */
    private function buildWithSystem(string $systemPrompt, ChatConversation $conversation, ?DashboardUser $user, int $window): array
    {
        $recent = $this->recentTurns($conversation, $window);
        $lastUserMessage = $this->lastUserMessage($recent);

        $system = $systemPrompt;
        // Le Minichat est exclusivement francophone.
        $system .= "\nRéponds impérativement en français.";
        $system .= $this->userContextSections($user, $lastUserMessage);

        $prompt = [['role' => 'system', 'content' => $system]];
        foreach ($recent as $message) {
            $prompt[] = ['role' => $message->getRole()->value, 'content' => $message->getContent()];
        }

        return $prompt;
    }

    /**
     * Derniers messages non vides de la conversation (fenêtre glissante).
     *
     * @return array<int, ChatMessage>
     */
    private function recentTurns(ChatConversation $conversation, int $window): array
    {
        // Ignore les messages vides (ex. message assistant pending courant) avant la fenêtre.
        $all = array_values(array_filter(
            $this->messages->findByConversationOrdered($conversation),
            static fn (ChatMessage $message) => trim($message->getContent()) !== '',
        ));

        return array_slice($all, max(0, count($all) - $window));
    }

    /**
     * @param array<int, ChatMessage> $turns
     */
    private function lastUserMessage(array $turns): ?ChatMessage
    {
        foreach (array_reverse($turns) as $message) {
            if ($message->getRole() === ChatMessageRole::User) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Sections « profil » et « mémoire » de l'utilisateur, dans cet ordre :
     * le profil (durable) devant, la mémoire (variable à chaque prompt)
     * derrière. Chaîne vide si aucune des deux. Réservé au mode pro (API
     * distante, pas de cache KV local) : les modes locaux placent ces deux
     * sections en fin du message user, voir buildSynthesis().
     */
    private function userContextSections(?DashboardUser $user, ?ChatMessage $lastUserMessage): string
    {
        return $this->profileSection($user).$this->memorySection($user, $lastUserMessage);
    }

    /**
     * Section « profil » de l'utilisateur, précédée d'une ligne vide, ou chaîne
     * vide si aucun profil extrait. Ajoutée au system prompt de tous les modes
     * (derrière la constante du mode, qui reste le préfixe commun) : le profil
     * est durable, seule la consolidation nocturne le réécrit.
     *
     * $scope restreint ce qui est transmis : « Relevant » ne garde que les lignes
     * du profil qui touchent la question courante, « None » ne transmet rien.
     */
    private function profileSection(?DashboardUser $user, ChatContextScope $scope = ChatContextScope::Full, ?ChatMessage $lastUserMessage = null, string $relevanceText = ''): string
    {
        if (!$user instanceof DashboardUser || $scope === ChatContextScope::None) {
            return '';
        }

        $profile = $scope === ChatContextScope::Relevant
            ? $this->memoryService->buildRelevantProfileSection(
                $user,
                $relevanceText !== '' ? $relevanceText : ($lastUserMessage?->getContent() ?? ''),
            )
            : $this->memoryService->buildProfileSection($user);

        return $profile === '' ? '' : "\n\n".$profile;
    }

    /**
     * Section « mémoire » (résumés indexés de l'utilisateur) cherchée à partir
     * du dernier message user, ou chaîne vide si aucune mémoire pertinente.
     * Précédée d'une ligne vide. Ignorée pour ChatContextScope::None : les
     * résumés de conversations sont des données personnelles sans usage pour un
     * appel qui ne les a pas demandées.
     */
    private function memorySection(?DashboardUser $user, ?ChatMessage $lastUserMessage, ChatContextScope $scope = ChatContextScope::Full): string
    {
        if (!$user instanceof DashboardUser || !$lastUserMessage instanceof ChatMessage || $scope === ChatContextScope::None) {
            return '';
        }

        $memory = $this->memoryService->buildMemorySection(
            $this->memoryService->findRelevantMemories($user, $lastUserMessage->getContent()),
        );

        return $memory === '' ? '' : "\n\n".$memory;
    }

    /**
     * Taille d'une section ouverte par $header dans un contenu, jusqu'au prochain
     * en-tête de section s'il la suit.
     */
    private function sectionChars(string $content, string $header, ?string $nextHeader = null): int
    {
        $start = mb_strpos($content, $header);
        if ($start === false) {
            return 0;
        }
        $end = $nextHeader === null ? false : mb_strpos($content, $nextHeader, $start + mb_strlen($header));
        $tail = $end === false ? mb_substr($content, $start) : mb_substr($content, $start, $end - $start);

        return mb_strlen($tail);
    }
}
