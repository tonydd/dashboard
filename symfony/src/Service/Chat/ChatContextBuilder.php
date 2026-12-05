<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Repository\ChatMessageRepository;

/**
 * Construit le prompt OpenAI d'une conversation : un system prompt stable
 * (identique à chaque appel, pour maximiser le cache de prompt llama.cpp en
 * local), enrichi des sections « profil » et « mémoire » de l'utilisateur
 * quand il est fourni, suivi des derniers messages de la conversation
 * (fenêtre glissante).
 * buildPro() utilise le system prompt « expert » du mode pro (Mistral) et
 * buildSynthesis() le prompt de synthèse des modes locaux (Recherche/Réflexion),
 * où le dernier message user porte la question courante et les sources.
 */
final readonly class ChatContextBuilder
{
    private const SYSTEM_PROMPT = "Tu es l'assistant du tableau de bord domestique de la maison. Tu réponds de façon concise et factuelle, dans la langue du dernier message de l'utilisateur. Si tu ne sais pas, dis-le clairement.";

    private const PRO_SYSTEM_PROMPT = <<<'PROMPT'
Tu es un expert de très haut niveau, reconnu pour la rigueur et la fiabilité de tes réponses.
Considère la question de l'utilisateur comme très pointue : elle mérite une réponse exacte, structurée et approfondie.
Vérifie chaque fait avant de l'énoncer (fact-checking) et indique tes sources quand c'est pertinent.
Ne extrapole jamais : si tu n'es pas certain d'une information, réponds explicitement « je ne sais pas » plutôt que d'inventer ou d'halluciner une réponse.
Réponds dans la langue du dernier message de l'utilisateur, de manière claire, factuelle et sans remplissage.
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
     * @return array<int, array{role: string, content: string}>
     */
    public function buildSynthesis(string $systemPrompt, ChatConversation $conversation, ?DashboardUser $user, string $currentUserContent, int $window = 20): array
    {
        $recent = $this->recentTurns($conversation, $window);
        $lastUserMessage = $this->lastUserMessage($recent);

        $system = $systemPrompt;
        $system .= $this->userContextSections($user, $lastUserMessage);

        $prompt = [['role' => 'system', 'content' => $system]];
        foreach ($recent as $message) {
            if ($lastUserMessage !== null && $message === $lastUserMessage) {
                // Question courante : jamais dupliquée dans l'historique.
                continue;
            }
            $prompt[] = ['role' => $message->getRole()->value, 'content' => $message->getContent()];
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
        // Le dernier message user sert aussi à détecter la langue de la réponse.
        $lastUserMessage = $this->lastUserMessage($recent);

        $system = $systemPrompt;
        // Cohérence de langue : le LLM répond dans la langue du dernier message user.
        $languageName = ChatLanguageDetector::name(ChatLanguageDetector::detect($lastUserMessage?->getContent() ?? ''));
        $system .= "\nRéponds impérativement en {$languageName}.";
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
     * Sections « profil » et « mémoire » de l'utilisateur, dans cet ordre : le
     * profil (durable, change rarement) devant pour le cache de prompt
     * llama.cpp, la mémoire (variable à chaque prompt) derrière. Chaîne vide
     * si aucune des deux.
     */
    private function userContextSections(?DashboardUser $user, ?ChatMessage $lastUserMessage): string
    {
        if (!$user instanceof DashboardUser) {
            return '';
        }

        $sections = '';
        $profile = $this->memoryService->buildProfileSection($user);
        if ($profile !== '') {
            $sections .= "\n\n".$profile;
        }
        $memory = $this->memorySection($user, $lastUserMessage);
        if ($memory !== '') {
            $sections .= "\n\n".$memory;
        }

        return $sections;
    }

    /**
     * Section « mémoire » (résumés indexés de l'utilisateur) cherchée à partir
     * du dernier message user, ou chaîne vide si aucune mémoire pertinente.
     */
    private function memorySection(?DashboardUser $user, ?ChatMessage $lastUserMessage): string
    {
        if (!$user instanceof DashboardUser || !$lastUserMessage instanceof ChatMessage) {
            return '';
        }

        return $this->memoryService->buildMemorySection(
            $this->memoryService->findRelevantMemories($user, $lastUserMessage->getContent()),
        );
    }
}
