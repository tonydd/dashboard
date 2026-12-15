<?php

namespace App\Controller;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Enum\KeyValueKey;
use App\Exception\ChatClientDisconnectedException;
use App\Message\GenerateChatReply;
use App\Repository\ChatConversationRepository;
use App\Repository\ChatMessageRepository;
use App\Repository\KeyValueRepository;
use App\Repository\PushDeviceRepository;
use App\Service\Chat\ChatConversationService;
use App\Service\Chat\ChatDefaultModeService;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatProUsageService;
use App\Service\Chat\ChatResearchService;
use App\Service\Chat\ChatStreamRelay;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/chat')]
class ChatController extends AbstractController
{
    private const MODES = ['local', 'pro'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ChatConversationRepository $conversations,
        private readonly ChatMessageRepository $messages,
        private readonly MessageBusInterface $bus,
        private readonly ChatProUsageService $proUsage,
        private readonly ChatConversationService $conversationService,
        private readonly KeyValueRepository $keyValues,
        private readonly ChatStreamRelay $streamRelay,
        private readonly PushDeviceRepository $pushDevices,
        private readonly ChatMemoryService $memoryService,
        private readonly ChatDefaultModeService $defaultModes,
    ) {
    }

    #[Route('/priority-engines', name: 'api_chat_priority_engines_get', methods: ['GET'])]
    public function getPriorityEngines(): JsonResponse
    {
        if ($this->currentUser() === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $stored = $this->keyValues->getValue(KeyValueKey::ChatPriorityEngines);

        return $this->json(['engines' => is_array($stored) ? array_values($stored) : ChatResearchService::DEFAULT_PRIORITY_ENGINES]);
    }

    #[Route('/priority-engines', name: 'api_chat_priority_engines_put', methods: ['PUT'])]
    public function putPriorityEngines(Request $request): JsonResponse
    {
        if ($this->currentUser() === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $data = $this->decodeBody($request);
        if ($data === null) {
            return $this->json(['error' => 'JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $engines = $data['engines'] ?? null;
        if (!is_array($engines) || count($engines) > 10) {
            return $this->json(['error' => 'Champ "engines" requis (tableau de 10 entrées max).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $clean = [];
        foreach ($engines as $engine) {
            // Accepte un nom de moteur SearXNG ("qwant") ou un domaine ("wikipedia.org").
            $engine = is_string($engine) ? strtolower(trim($engine)) : '';
            if (!preg_match('/^[a-z0-9_.-]{2,60}$/', $engine)) {
                return $this->json(['error' => 'Entrée invalide (nom de moteur ou domaine, 2 à 60 caractères).'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $clean[] = $engine;
        }
        $this->keyValues->setValue(KeyValueKey::ChatPriorityEngines, array_values(array_unique($clean)));

        return $this->json(['engines' => array_values(array_unique($clean))]);
    }

    #[Route('/quota', name: 'api_chat_quota', methods: ['GET'])]
    public function quota(): JsonResponse
    {
        if ($this->currentUser() === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json(['mode' => 'pro', ...$this->proUsage->get()]);
    }

    // Mode Minichat par défaut : exposé en JSON pour les clients natifs
    // (minichat-cli, Android) qui n'ont pas accès au rendu Twig du chat.
    #[Route('/preferences', name: 'api_chat_preferences', methods: ['GET'])]
    public function preferences(): JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json([
            'defaultMode' => $this->defaultModes->selectionFor($user),
            'configured' => $this->defaultModes->configuredFor($user) !== null,
            'modes' => ChatDefaultModeService::SELECTIONS,
            'labels' => ChatDefaultModeService::LABELS,
        ]);
    }

    #[Route('/conversations', name: 'api_chat_conversation_create', methods: ['POST'])]
    public function createConversation(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $data = $this->decodeBody($request);
        if ($data === null) {
            return $this->json(['error' => 'JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $title = ChatConversation::DEFAULT_TITLE;
        }
        if (mb_strlen($title) > 200) {
            return $this->json(['error' => 'Titre trop long (200 caractères max).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $conversation = $this->conversationService->createFor($user, $title === '' ? null : $title);

        return $this->json($this->serializeConversation($conversation), Response::HTTP_CREATED);
    }

    #[Route('/conversations/{id}/archive', name: 'api_chat_conversation_archive', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function archiveConversation(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $conversation = $this->conversations->findOneByUser($id, $user);
        if ($conversation === null) {
            return $this->json(['error' => 'Conversation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->decodeBody($request);
        if ($data === null) {
            return $this->json(['error' => 'JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $archived = $data['archived'] ?? null;
        if (!is_bool($archived)) {
            return $this->json(['error' => 'Champ "archived" requis (booléen).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->conversationService->setArchived($conversation, $archived);

        return $this->json($this->serializeConversation($conversation));
    }

    #[Route('/conversations/{id}', name: 'api_chat_conversation_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deleteConversation(int $id): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $conversation = $this->conversations->findOneByUser($id, $user);
        if ($conversation === null) {
            return $this->json(['error' => 'Conversation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if ($this->messages->hasPendingAssistantInConversation($conversation)) {
            // Ne jamais supprimer une conversation dont une génération est en cours.
            return $this->json(['error' => 'Une génération est en cours dans cette conversation.'], Response::HTTP_CONFLICT);
        }
        $this->conversationService->delete($conversation);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/conversations', name: 'api_chat_conversation_list', methods: ['GET'])]
    public function listConversations(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $archived = $request->query->get('archived') === '1';
        $conversations = $archived
            ? $this->conversations->findArchivedByUser($user)
            : $this->conversations->findActiveByUser($user);

        $items = [];
        foreach ($conversations as $conversation) {
            $item = $this->serializeConversation($conversation);
            $last = $this->messages->findLastByConversation($conversation);
            $item['lastMessagePreview'] = $last === null ? null : mb_substr($last->getContent(), 0, 120);
            $items[] = $item;
        }

        return $this->json(['conversations' => $items]);
    }

    #[Route('/conversations/{id}', name: 'api_chat_conversation_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function showConversation(int $id): JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $conversation = $this->conversations->findOneByUser($id, $user);
        if ($conversation === null) {
            return $this->json(['error' => 'Conversation introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            ...$this->serializeConversation($conversation),
            'messages' => array_map(
                fn (ChatMessage $message) => $this->serializeMessage($message),
                $this->messages->findByConversationOrdered($conversation),
            ),
        ]);
    }

    /**
     * Conversations similaires d'un brouillon de prompt : suggestions pré-envoi
     * basées sur les mots-clés indexés par la mémoire, pour éviter une
     * génération LLM inutile si la question a déjà été posée.
     */
    #[Route('/similar-conversations', name: 'api_chat_similar_conversations', methods: ['POST'])]
    public function similarConversations(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $data = $this->decodeBody($request);
        if ($data === null) {
            return $this->json(['error' => 'JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $content = (string) ($data['content'] ?? '');
        $length = mb_strlen($content);
        if ($length < 1 || $length > 4000) {
            return $this->json(['error' => 'Le contenu doit faire entre 1 et 4000 caractères.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $excludeConversationId = $data['excludeConversationId'] ?? null;
        if ($excludeConversationId !== null && (!is_int($excludeConversationId) || $excludeConversationId < 1)) {
            return $this->json(['error' => 'Champ "excludeConversationId" invalide (entier positif).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['conversations' => array_map(
            static fn (array $similar) => [
                'id' => $similar['id'],
                'title' => $similar['title'],
                'updatedAt' => $similar['updatedAt']->format(\DateTimeInterface::ATOM),
                'score' => $similar['score'],
            ],
            $this->memoryService->findSimilarConversations($user, $content, $excludeConversationId),
        )]);
    }

    #[Route('/conversations/{id}/messages', name: 'api_chat_message_post', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function postMessage(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $conversation = $this->conversations->findOneByUser($id, $user);
        if ($conversation === null) {
            return $this->json(['error' => 'Conversation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $parsed = $this->parseMessagePayload($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }
        if ($this->messages->hasRunningAssistantMessage($user)) {
            return $this->json(['error' => 'Une réponse est déjà en cours de génération.'], Response::HTTP_CONFLICT);
        }
        ['content' => $content, 'mode' => $mode, 'level' => $level] = $parsed;

        $userMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::User)
            ->setContent($content)
            ->setMode($mode)
            ->setLevel($level)
            ->setStatus(ChatMessageStatus::Done);
        $assistantMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setContent('')
            ->setMode($mode)
            ->setLevel($level)
            ->setStatus(ChatMessageStatus::Pending);
        $conversation->touch();
        $this->em->persist($userMessage);
        $this->em->persist($assistantMessage);
        $this->em->flush();

        // L'appareil push (header X-Push-Installation) est transmis comme sur
        // /stream et /retry : parité de notification entre les deux chemins
        // (202 + polling et SSE), la génération étant asynchrone dans les deux
        // cas.
        $pushDeviceId = $this->resolvePushDevice($request);
        $this->bus->dispatch(new GenerateChatReply($assistantMessage->getId(), $pushDeviceId));

        return $this->json([
            'messageId' => $assistantMessage->getId(),
            'status' => $assistantMessage->getStatus()->value,
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * Variante streamée de postMessage : la génération part immédiatement au
     * worker Messenger (asynchrone, indépendante du navigateur) et le flux
     * SSE relaie ses événements en direct (created/stage/token/waiting/done/
     * error), au lieu du couple 202 + polling. Quitter la page n'interrompt
     * pas la génération ; l'appareil push à l'origine (header
     * X-Push-Installation) est notifié à la fin.
     */
    #[Route('/conversations/{id}/messages/stream', name: 'api_chat_message_stream', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function postMessageStream(int $id, Request $request): StreamedResponse|JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $conversation = $this->conversations->findOneByUser($id, $user);
        if ($conversation === null) {
            return $this->json(['error' => 'Conversation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $parsed = $this->parseMessagePayload($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }
        if ($this->messages->hasRunningAssistantMessage($user)) {
            return $this->json(['error' => 'Une réponse est déjà en cours de génération.'], Response::HTTP_CONFLICT);
        }
        ['content' => $content, 'mode' => $mode, 'level' => $level] = $parsed;

        $userMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::User)
            ->setContent($content)
            ->setMode($mode)
            ->setLevel($level)
            ->setStatus(ChatMessageStatus::Done);
        $assistantMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setContent('')
            ->setMode($mode)
            ->setLevel($level)
            ->setStatus(ChatMessageStatus::Pending);
        $conversation->touch();
        $this->em->persist($userMessage);
        $this->em->persist($assistantMessage);
        $this->em->flush();

        $pushDeviceId = $this->resolvePushDevice($request);
        $this->bus->dispatch(new GenerateChatReply($assistantMessage->getId(), $pushDeviceId));

        return $this->relayStream((int) $assistantMessage->getId(), $request);
    }

    /**
     * Relance la génération d'un message assistant en erreur (ex. middleware
     * indisponible) : le message est réinitialisé puis redispatché au worker
     * Messenger, comme un envoi normal. La question d'origine et le
     * mode/niveau du message sont conservés.
     */
    #[Route('/conversations/{id}/messages/{messageId}/retry', name: 'api_chat_message_retry', requirements: ['id' => '\d+', 'messageId' => '\d+'], methods: ['POST'])]
    public function retryMessageStream(int $id, int $messageId, Request $request): StreamedResponse|JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $conversation = $this->conversations->findOneByUser($id, $user);
        if ($conversation === null) {
            return $this->json(['error' => 'Conversation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $message = $this->messages->find($messageId);
        if (!$message instanceof ChatMessage
            || $message->getConversation()?->getId() !== $conversation->getId()
            || $message->getRole() !== ChatMessageRole::Assistant) {
            return $this->json(['error' => 'Message introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if ($message->getStatus() !== ChatMessageStatus::Error) {
            return $this->json(['error' => 'Seul un message en erreur peut être relancé.'], Response::HTTP_CONFLICT);
        }
        // Le pipeline répond toujours à la dernière question de la
        // conversation : ne relancer que le dernier message, sinon la
        // régénération répondrait à une autre question.
        if ($this->messages->findLastByConversation($conversation)?->getId() !== $message->getId()) {
            return $this->json(['error' => 'Seul le dernier message de la conversation peut être relancé.'], Response::HTTP_CONFLICT);
        }
        if ($this->messages->hasRunningAssistantMessage($user)) {
            return $this->json(['error' => 'Une réponse est déjà en cours de génération.'], Response::HTTP_CONFLICT);
        }

        $message->setContent('');
        $message->setError(null);
        $message->setSources(null);
        $message->setStatus(ChatMessageStatus::Pending);
        $message->setStartedAt(null);
        $message->setFinishedAt(null);
        $conversation->touch();
        $this->em->flush();

        $this->bus->dispatch(new GenerateChatReply($message->getId(), $this->resolvePushDevice($request)));

        return $this->relayStream((int) $message->getId(), $request);
    }

    /**
     * Annule la génération d'un message assistant en cours (bouton Stop) :
     * pose le statut Stopped en base et publie l'événement « stopped » pour
     * tout flux SSE attaché. Le worker détecte l'annulation à son prochain
     * point d'émission (token ou étape), conserve le texte partiel déjà
     * streamé et libère le verrou de génération. Les messages déjà terminés
     * (done/error/stopped) ne peuvent pas être annulés.
     */
    #[Route('/conversations/{id}/messages/{messageId}/stop', name: 'api_chat_message_stop', requirements: ['id' => '\d+', 'messageId' => '\d+'], methods: ['POST'])]
    public function stopMessage(int $id, int $messageId, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $conversation = $this->conversations->findOneByUser($id, $user);
        if ($conversation === null) {
            return $this->json(['error' => 'Conversation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $message = $this->messages->find($messageId);
        if (!$message instanceof ChatMessage
            || $message->getConversation()?->getId() !== $conversation->getId()
            || $message->getRole() !== ChatMessageRole::Assistant) {
            return $this->json(['error' => 'Message introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if (!in_array($message->getStatus(), [ChatMessageStatus::Pending, ChatMessageStatus::Running, ChatMessageStatus::Waiting], true)) {
            return $this->json(['error' => 'La génération est déjà terminée.'], Response::HTTP_CONFLICT);
        }

        // Pas d'événement ici : le worker finalise (texte partiel + finishedAt)
        // à son prochain point d'émission puis publie « stopped » — le flux
        // SSE attaché reçoit l'état final cohérent, sans fenêtre de contenu vide.
        $message->setStatus(ChatMessageStatus::Stopped);
        $this->em->flush();

        return $this->json(['status' => ChatMessageStatus::Stopped->value]);
    }

    /**
     * Ré-attachement à une génération en cours : flux SSE du relais pour un
     * message déjà en Pending/Running/Waiting. Le bus rejoue les événements
     * depuis le curseur 0 : la page retrouve le texte déjà généré puis suit
     * la suite en direct (changement de conversation, rechargement de page,
     * retour sur un onglet détaché). Ne déclenche aucune génération.
     */
    #[Route('/conversations/{id}/messages/{messageId}/stream', name: 'api_chat_message_relay', requirements: ['id' => '\d+', 'messageId' => '\d+'], methods: ['GET'])]
    public function relayMessageStream(int $id, int $messageId, Request $request): StreamedResponse|JsonResponse
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }
        $conversation = $this->conversations->findOneByUser($id, $user);
        if ($conversation === null) {
            return $this->json(['error' => 'Conversation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $message = $this->messages->find($messageId);
        if (!$message instanceof ChatMessage
            || $message->getConversation()?->getId() !== $conversation->getId()
            || $message->getRole() !== ChatMessageRole::Assistant) {
            return $this->json(['error' => 'Message introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if (!in_array($message->getStatus(), [ChatMessageStatus::Pending, ChatMessageStatus::Running, ChatMessageStatus::Waiting], true)) {
            return $this->json(['error' => 'Aucune génération en cours pour ce message.'], Response::HTTP_CONFLICT);
        }

        return $this->relayStream($messageId, $request);
    }

    /**
     * Flux SSE de relais : retransmet au navigateur les événements publiés
     * par le worker Messenger (ChatStreamRelay). La génération elle-même ne
     * vit plus dans la requête : le navigateur peut partir à tout moment.
     */
    private function relayStream(int $messageId, Request $request): StreamedResponse
    {
        // Libère le verrou de session : le flux dépasse le cycle de requête et
        // ne doit pas bloquer les autres appels API du même navigateur.
        $request->getSession()->save();

        $relay = $this->streamRelay;

        return new StreamedResponse(static function () use ($relay, $messageId): void {
            set_time_limit(0);
            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');
            }
            $emit = static function (string $event, array $payload): void {
                if (connection_aborted()) {
                    throw new ChatClientDisconnectedException();
                }
                echo 'event: '.$event."\n";
                echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };
            $heartbeat = static function (): void {
                if (connection_aborted()) {
                    throw new ChatClientDisconnectedException();
                }
                // Commentaire SSE : maintient la connexion ouverte sans
                // perturber le client.
                echo ": keep-alive\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };
            $relay->relay($messageId, $emit, $heartbeat);
        }, Response::HTTP_OK, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Appareil push à l'origine de la requête (header X-Push-Installation,
     * même identité que la page notifications). Null si absent, inconnu ou
     * désactivé : aucune notification ne sera envoyée.
     */
    private function resolvePushDevice(Request $request): ?int
    {
        $installation = (string) $request->headers->get('X-Push-Installation', '');
        if (!preg_match('/\A[a-f0-9]{64}\z/', $installation)) {
            return null;
        }
        $device = $this->pushDevices->findOneBy(['installationId' => $installation, 'active' => true]);

        return $device?->getId();
    }

    /**
     * Validation commune à postMessage et postMessageStream.
     *
     * @return array{content: string, mode: string, level: ChatMessageLevel}|JsonResponse
     */
    private function parseMessagePayload(Request $request): array|JsonResponse
    {
        $data = $this->decodeBody($request);
        if ($data === null) {
            return $this->json(['error' => 'JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $content = (string) ($data['content'] ?? '');
        $length = mb_strlen($content);
        if ($length < 1 || $length > 4000) {
            return $this->json(['error' => 'Le contenu doit faire entre 1 et 4000 caractères.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $mode = (string) ($data['mode'] ?? 'local');
        if (!in_array($mode, self::MODES, true)) {
            return $this->json(['error' => 'Mode invalide (local|pro).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // Niveau de génération local ; les valeurs historiques
        // standard|deep|research restent acceptées (vieux clients) et sont
        // normalisées en « local » avant persistance (l'historique en base
        // garde son niveau d'origine). Sans effet en mode pro.
        $level = ChatMessageLevel::normalize((string) ($data['level'] ?? ChatMessageLevel::Local->value));
        if ($level === null) {
            return $this->json(['error' => 'Niveau invalide (local|assistant ; standard, deep et research acceptés comme alias).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return ['content' => $content, 'mode' => $mode, 'level' => $level];
    }

    private function currentUser(): ?DashboardUser
    {
        $user = $this->getUser();

        return $user instanceof DashboardUser ? $user : null;
    }

    /** @return array<string, mixed>|null Null si le corps n'est pas un JSON valide. */
    private function decodeBody(Request $request): ?array
    {
        if ($request->getContent() === '') {
            return [];
        }
        try {
            $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /** @return array<string, mixed> */
    private function serializeConversation(ChatConversation $conversation): array
    {
        return [
            'id' => $conversation->getId(),
            'title' => $conversation->getTitle(),
            'archived' => $conversation->isArchived(),
            'createdAt' => $conversation->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt' => $conversation->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> summary/keywords réservés S4, non exposés ici. */
    private function serializeMessage(ChatMessage $message): array
    {
        return [
            'id' => $message->getId(),
            'role' => $message->getRole()->value,
            'content' => $message->getContent(),
            'mode' => $message->getMode(),
            'level' => $message->getLevel()->value,
            'sources' => $message->getSources(),
            'payload' => $message->getMiddlewarePayload(),
            'status' => $message->getStatus()->value,
            'error' => $message->getError(),
            'createdAt' => $message->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
