<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Exception\ChatMiddlewareException;
use App\Entity\ChatMessage;
use App\Enum\ChatMessageLevel;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

/**
 * Mode « Assistant » du Minichat (niveau `assistant`, UI « Assistant ») :
 * boucle bornée de consultation des données réelles de la maison et de
 * recherche de produits avant de répondre, calquée sur le mode Investigation
 * (décision JSON stricte du modèle, exécution côté PHP, repli sûr — jamais de
 * blocage).
 *
 * Boucle :
 *   1. décision (profil « assistant ») : le modèle répond en JSON strict,
 *      soit {"tool": …, "args": …} pour consulter une donnée, soit
 *      {"answer": true} quand il peut répondre sans autre consultation ;
 *   2. l'outil est exécuté par ChatHomeToolsService (lecture des snapshots
 *      de la maison, création de règles de notification) et le résultat est
 *      réinjecté dans l'étape suivante ;
 *   3. après au plus MAX_STEPS consultations (ou la décision « answer »),
 *      la réponse finale est streamée (événements token) avec la question et
 *      toutes les données collectées.
 *
 * Tout JSON invalide, outil inconnu ou budget d'étapes épuisé est un repli
 * sûr sur la réponse finale : le modèle répond avec ce qu'il a, et signale
 * une donnée manquante au lieu d'inventer.
 */
final readonly class ChatToolLoopService
{
    /** Consultations d'outils maximales avant de répondre quand même. */
    private const MAX_STEPS = 4;

    /** Décision : JSON court (les tokens de raisonnement comptent dans le budget). */
    private const DECISION_MAX_TOKENS = 600;

    /** Plafond de la réponse finale (le profil « assistant » du middleware borne aussi). */
    private const ANSWER_MAX_TOKENS = 2000;

    /** Fenêtre de l'historique transmis à la décision et à la réponse. */
    private const HISTORY_MESSAGES = 8;

    private const DEFAULT_TOOLS_PROMPT = <<<'PROMPT'
Tu es l'assistant domestique du tableau de bord de la maison. Tu peux consulter les données réelles de la maison via des outils, et chercher des produits sur des sites e-commerce.
Réponds UNIQUEMENT avec un objet JSON, sans texte autour, de l'une de ces formes :
- {"tool": "nom_outil", "args": {"argument": "valeur"}}
- {"answer": true, "reason": "…"}
Règles de décision :
- "tool" : une donnée réelle de la maison est nécessaire pour répondre avec exactitude (température, solaire, prix, horaires, rappels…), ou la question porte sur un produit/achat (outil "product_search" avec une requête produit précise et autonome). Pour une évolution, une moyenne, un minimum/maximum, une consommation ou une valeur passée, utilise "measurements_history" (historique des relevés en base) et non l'outil de valeur actuelle. Un seul outil par décision ; une nouvelle décision suivra le résultat.
- "answer" : la question est conversationnelle, générale, ou les données nécessaires figurent déjà dans les résultats fournis.
- Ne demande jamais un outil dont le résultat figure déjà : utilise-le directement.
- Pour créer une règle de notification, l'outil "create_notification_rule" est nécessaire ; propose-le même si la formulation est ambivalente, l'utilisateur confirmera.
OUTILS DISPONIBLES :
{tools}
PROMPT;

    private const DEFAULT_ANSWER_PROMPT = <<<'PROMPT'
Tu es l'assistant du tableau de bord domestique de la maison. Tu réponds IMPÉRATIVEMENT en français, de façon concise et factuelle.
- Appuie-toi uniquement sur les données réelles fournies (résultats d'outils) : n'invente jamais de valeur ni de mesure.
- Si une donnée est indisponible ou obsolète, dis-le explicitement au lieu d'extrapoler.
- Pour une recherche de produits, présente les produits trouvés (titre, prix, site, lien) sans en inventer ; signale les sites indisponibles et propose un suivi (veille prix, règle de notification).
- Après la création d'une règle de notification, confirme précisément ce qui a été créé (source, condition, appareils ciblés).
- Une question générale sans rapport avec la maison se répond directement, sans mentionner les outils.
- Pour un historique, précise la période couverte et distingue clairement les valeurs passées de la valeur actuelle.
- Longueur de la réponse : {length_rule}
PROMPT;

    public function __construct(
        private ChatMiddlewareClient $middlewareClient,
        private ChatHomeToolsService $tools,
        private ChatResearchService $research,
        private ChatContextBuilder $contextBuilder,
        private KeyValueRepository $keyValues,
        private ChatReplyTokensStats $replyTokens,
    ) {
    }

    /**
     * @param callable(string, array<string, mixed>): void $emit
     * @return array{content: string, sources: array<int, array{id: int, title: string, url: string}>}
     */
    public function runWithEvents(ChatMessage $assistantMessage, callable $emit): array
    {
        $conversation = $assistantMessage->getConversation();
        $question = $this->research->lastUserQuestion($conversation);
        $level = ChatMessageLevel::Assistant;

        $emit('stage', [
            'stage' => 'tools',
            'message' => 'Assistant : consultation des données de la maison…',
            'progress' => 5,
        ]);

        $results = [];
        $steps = 0;
        while ($steps < self::MAX_STEPS) {
            $decision = $this->decide($question, $results, $conversation);
            $steps++;

            $tool = $decision['tool'];
            if ($tool === null) {
                break;
            }
            // Clé par outil + arguments : un même outil reste appelable avec
            // d'autres arguments (ex. plusieurs sources d'historique), mais un
            // appel identique déjà fait ne rapporte rien.
            $key = $decision['args'] === []
                ? $tool
                : $tool.' '.json_encode($decision['args'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (isset($results[$key])) {
                // Outil déjà consulté : inutile d'insister, on répond.
                break;
            }

            $outcome = $this->tools->execute($tool, $decision['args']);
            $results[$key] = $outcome;
            $emit('stage', [
                'stage' => 'tools',
                'message' => sprintf('Consultation : %s…', $tool),
                'progress' => 10 + $steps * 5,
            ]);
        }

        $emit('stage', [
            'stage' => 'synthesis',
            'message' => 'Génération de la réponse…',
            'progress' => ChatStreamProgress::BASE_PROGRESS,
        ]);
        $content = $this->streamAnswer($this->buildAnswerMessages($question, $results, $conversation), $level, $emit);

        return [
            'content' => $content,
            'sources' => [],
        ];
    }

    /**
     * Décision d'une étape : appel non streamé (profil « assistant ») et JSON
     * strict. Toute erreur de format ou outil inconnu arrête la boucle :
     * on répond avec les données déjà collectées, sans bloquer.
     *
     * @param array<string, array<string, mixed>> $results outils déjà exécutés
     * @return array{tool: ?string, args: array<string, mixed>}
     */
    private function decide(string $question, array $results, ChatConversation $conversation): array
    {
        $system = strtr($this->promptTemplate(KeyValueKey::ChatPromptAssistantTools, self::DEFAULT_TOOLS_PROMPT), [
            '{tools}' => $this->toolsList(),
        ]);
        $user = $this->questionBlock($question)
            .($results === [] ? '' : "\n\nRÉSULTATS DES OUTILS DÉJÀ CONSULTÉS :\n".$this->resultBlocks($results))
            ."\n\nDécide : consulter un outil ou répondre.";
        $messages = $this->contextBuilder->buildSynthesis($system, $conversation, $conversation->getUser(), $user, self::HISTORY_MESSAGES);

        try {
            $raw = $this->middlewareClient->chat($messages, self::DECISION_MAX_TOKENS, 0.1, ChatMessageLevel::Assistant->value);
            $data = json_decode($this->stripJsonFences($raw), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['tool' => null, 'args' => []];
        } catch (ChatMiddlewareException $e) {
            // Une décision vide ou illisible (petit modèle bavard en raisonnement)
            // est un repli sûr sur la réponse directe — jamais un blocage. Seuls
            // l'indisponibilité et le verrou remontent pour l'attente automatique.
            if ($e->reason !== ChatMiddlewareException::REASON_ERROR) {
                throw $e;
            }

            return ['tool' => null, 'args' => []];
        }
        $tool = is_string($data['tool'] ?? null) ? trim($data['tool']) : '';
        if ($tool === '' || !array_key_exists($tool, $this->toolsDefinitions())) {
            return ['tool' => null, 'args' => []];
        }
        $args = $data['args'] ?? [];
        if (!is_array($args) || array_is_list($args)) {
            $args = [];
        }

        return ['tool' => $tool, 'args' => $args];
    }

    /**
     * Messages de la réponse finale streamée : question + tous les résultats.
     *
     * @param array<string, array<string, mixed>> $results
     * @return array<int, array{role: string, content: string}>
     */
    private function buildAnswerMessages(string $question, array $results, ChatConversation $conversation): array
    {
        // Limite de mots configurable par profil (défaut : illimité).
        $lengthRules = $this->research->replyLengthRules(ChatMessageLevel::Assistant);
        $maxWords = $this->research->hasPriorReply($conversation) ? $lengthRules['followup'] : $lengthRules['first'];
        $system = strtr($this->promptTemplate(KeyValueKey::ChatPromptAssistantAnswer, self::DEFAULT_ANSWER_PROMPT), [
            '{length_rule}' => $maxWords > 0
                ? sprintf('Réponds directement en %d mots maximum, sans répétitions inutiles.', $maxWords)
                : 'Pas de limite de taille.',
        ]);
        $user = $this->questionBlock($question)
            ."\n\n".($results === []
                ? 'Aucune donnée de la maison n\'a été consultée : réponds directement, sans inventer de valeur.'
                : "DONNÉES RÉELLES DE LA MAISON :\n".$this->resultBlocks($results))
            ."\n\nRédige la réponse définitive en français.";

        return $this->contextBuilder->buildSynthesis($system, $conversation, $conversation->getUser(), $user, self::HISTORY_MESSAGES);
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @param callable(string, array<string, mixed>): void $emit
     */
    private function streamAnswer(array $messages, ChatMessageLevel $level, callable $emit): string
    {
        $expectedTokens = $this->replyTokens->expected($level->value, self::ANSWER_MAX_TOKENS);
        $parts = [];
        $startedAt = microtime(true);
        $firstTokenAt = null;
        foreach ($this->middlewareClient->chatStream($messages, self::ANSWER_MAX_TOKENS, 0.15, $level->value) as $event) {
            if (($event['type'] ?? null) !== 'token') {
                continue;
            }
            $firstTokenAt ??= microtime(true);
            $parts[] = $event['content'];
            $stats = ChatStreamProgress::compute(mb_strlen(implode('', $parts)), $expectedTokens, $startedAt, $firstTokenAt);
            $emit('token', ['text' => $event['content'], ...$stats]);
        }

        return implode('', $parts);
    }

    /** Liste compacte des outils pour le prompt de décision. */
    private function toolsList(): string
    {
        $lines = [];
        foreach ($this->toolsDefinitions() as $name => $description) {
            $lines[] = '- '.$name.' : '.$description;
        }

        return implode("\n", $lines);
    }

    /**
     * Outils proposés au modèle : la recherche shopping (product_search) n'est
     * listée que si elle est activée pour le mode Assistant (admin « Chat IA »,
     * défaut : active) — désactivée, le modèle ne peut pas la choisir et la
     * boucle retombe sur les autres outils ou la réponse directe.
     *
     * @return array<string, string>
     */
    private function toolsDefinitions(): array
    {
        $definitions = $this->tools->definitions();
        if (!$this->research->shoppingEnabled(ChatMessageLevel::Assistant)) {
            unset($definitions['product_search']);
        }

        return $definitions;
    }

    private function questionBlock(string $question): string
    {
        return "LANGUE DE RÉPONSE IMPÉRATIVE : ".mb_strtoupper(ChatResearchService::LANGUAGE_NAME)."\n\n"
            ."QUESTION :\n".$question;
    }

    /**
     * @param array<string, array<string, mixed>> $results
     */
    private function resultBlocks(array $results): string
    {
        $blocks = [];
        foreach ($results as $name => $outcome) {
            $blocks[] = '['.$name.'] '.json_encode($outcome, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return implode("\n", $blocks);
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

    /** Prompt enregistré en KeyValue, ou le défaut si absent/vide. */
    private function promptTemplate(KeyValueKey $key, string $default): string
    {
        $stored = $this->keyValues->getValue($key);

        return is_string($stored) && trim($stored) !== '' ? $stored : $default;
    }

    /**
     * Prompts système effectifs du mode Assistant (admin « Chat IA »).
     *
     * @return array{assistantTools: string, assistantAnswer: string}
     */
    public function effectivePrompts(): array
    {
        return [
            'assistantTools' => $this->promptTemplate(KeyValueKey::ChatPromptAssistantTools, self::DEFAULT_TOOLS_PROMPT),
            'assistantAnswer' => $this->promptTemplate(KeyValueKey::ChatPromptAssistantAnswer, self::DEFAULT_ANSWER_PROMPT),
        ];
    }

    /**
     * Enregistre les prompts du mode Assistant (admin « Chat IA »).
     * Un prompt vide signifie « revenir au défaut ».
     */
    public function savePrompts(string $tools, string $answer): void
    {
        $this->keyValues->setValue(KeyValueKey::ChatPromptAssistantTools, trim($tools));
        $this->keyValues->setValue(KeyValueKey::ChatPromptAssistantAnswer, trim($answer));
    }
}
