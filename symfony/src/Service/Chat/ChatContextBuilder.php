<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Repository\ChatMessageRepository;

/**
 * Construit le prompt OpenAI d'une conversation : un system prompt stable
 * (identique à chaque appel, pour maximiser le cache de prompt llama.cpp en
 * local), enrichi de la section « mémoire » de l'utilisateur quand il est
 * fourni, suivi des derniers messages de la conversation (fenêtre glissante).
 * buildPro() utilise le system prompt « expert » du mode pro (Mistral).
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
     * @return array<int, array{role: string, content: string}>
     */
    private function buildWithSystem(string $systemPrompt, ChatConversation $conversation, ?DashboardUser $user, int $window): array
    {
        // Ignore les messages vides (ex. message assistant pending courant) avant la fenêtre.
        $all = array_values(array_filter(
            $this->messages->findByConversationOrdered($conversation),
            static fn ($message) => trim($message->getContent()) !== '',
        ));
        $recent = array_slice($all, max(0, count($all) - $window));

        $system = $systemPrompt;
        // Le dernier message user sert aussi à détecter la langue de la réponse.
        $lastUserMessage = null;
        foreach (array_reverse($recent) as $message) {
            if ($message->getRole() === ChatMessageRole::User) {
                $lastUserMessage = $message;
                break;
            }
        }
        // Cohérence de langue : le LLM répond dans la langue du dernier message user.
        $languageName = ChatLanguageDetector::name(ChatLanguageDetector::detect($lastUserMessage?->getContent() ?? ''));
        $system .= "\nRéponds impérativement en {$languageName}.";
        if ($user instanceof DashboardUser && $lastUserMessage !== null) {
            // La mémoire est recherchée à partir du dernier message user (le nouveau prompt).
            $section = $this->memoryService->buildMemorySection(
                $this->memoryService->findRelevantMemories($user, $lastUserMessage->getContent()),
            );
            if ($section !== '') {
                $system .= "\n\n".$section;
            }
        }

        $prompt = [['role' => 'system', 'content' => $system]];
        foreach ($recent as $message) {
            $prompt[] = ['role' => $message->getRole()->value, 'content' => $message->getContent()];
        }

        return $prompt;
    }
}
