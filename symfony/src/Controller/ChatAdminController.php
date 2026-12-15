<?php

namespace App\Controller;

use App\Entity\ChatUserProfile;
use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\ChatUserProfileRepository;
use App\Repository\DashboardUserRepository;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatAdminService;
use App\Service\Chat\ChatDefaultModeService;
use App\Service\Chat\ChatOfficeCompletionsService;
use App\Service\Chat\ChatResearchService;
use App\Service\Chat\MistralApiClient;
use App\Service\Chat\MetaEngine\ChatMetaEngineRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Interface admin « Chat IA » : pilotage de tous les paramètres du modèle LFM
 * derrière le Minichat.
 *
 * - Profils de génération + paramètres serveur : proxifiés au research
 *   middleware (PUT /admin/config). Un changement de paramètre de démarrage
 *   (contexte, threads, modèle…) déclenche un redémarrage de llama-server
 *   côté middleware ; les profils s'appliquent dès la requête suivante.
 * - Longueurs de réponse et recherche shopping par mode : stockées en KeyValue
 *   côté dashboard (injection à la génération). Les prompts système ne sont
 *   plus éditables : ils sont fixés dans le code des services de chat.
 */
class ChatAdminController extends AbstractController
{
    /** Profils pilotés par un mode ou un usage du dashboard (Interne, Local, Assistant, Bureau, classifieur documentaire). */
    private const PROFILE_NAMES = ['fast', 'fast_low', 'local', 'assistant', 'office', 'classify', 'classify_low'];

    /**
     * Profils des niveaux fusionnés, conservés côté middleware pour les clients
     * non mis à jour, le rejeu des messages historiques et la distillation
     * nocturne ; plus aucun mode ne les sélectionne.
     */
    private const LEGACY_PROFILES = ['standard', 'deep', 'research'];

    /**
     * Défauts des profils, affichés si le middleware est injoignable (le bandeau
     * « middleware injoignable » doit rester visible : ces valeurs ne sont pas
     * nécessairement les réelles). Relevé de la config live du middleware
     * (home-server, /var/lib/local-research-agent/llm-config.json) le 2026-12-15 ;
     * la détection de dérive périodique est dans ChatAdminService::syncConfig().
     */
    private const DEFAULT_PROFILES = [
        'fast' => ['max_tokens' => 1024, 'temperature' => 0.15, 'top_p' => 0.9, 'reasoning_effort' => 'none', 'top_k' => null, 'repeat_penalty' => null, 'extra' => []],
        'fast_low' => ['max_tokens' => 1536, 'temperature' => 0.15, 'top_p' => 0.9, 'reasoning_effort' => 'low', 'top_k' => null, 'repeat_penalty' => null, 'extra' => []],
        'local' => ['max_tokens' => 4096, 'temperature' => 0.1, 'top_p' => 0.9, 'reasoning_effort' => 'low', 'top_k' => null, 'repeat_penalty' => null, 'extra' => []],
        'standard' => ['max_tokens' => 1536, 'temperature' => 0.15, 'top_p' => 0.9, 'reasoning_effort' => 'none', 'top_k' => null, 'repeat_penalty' => null, 'extra' => []],
        'deep' => ['max_tokens' => 4096, 'temperature' => 0.1, 'top_p' => 0.8, 'reasoning_effort' => 'medium', 'top_k' => null, 'repeat_penalty' => null, 'extra' => []],
        'research' => ['max_tokens' => 8000, 'temperature' => 0.05, 'top_p' => 0.95, 'reasoning_effort' => 'high', 'top_k' => null, 'repeat_penalty' => null, 'extra' => []],
        'assistant' => ['max_tokens' => 2000, 'temperature' => 0.15, 'top_p' => 0.9, 'reasoning_effort' => 'low', 'top_k' => null, 'repeat_penalty' => null, 'extra' => []],
        'office' => ['max_tokens' => 4000, 'temperature' => 0.2, 'top_p' => 0.9, 'reasoning_effort' => 'medium', 'top_k' => null, 'repeat_penalty' => null, 'extra' => []],
        'classify' => ['max_tokens' => 500, 'temperature' => 0.1, 'top_p' => 0.9, 'reasoning_effort' => 'none', 'top_k' => 50, 'repeat_penalty' => 1.1, 'extra' => []],
        'classify_low' => ['max_tokens' => 1000, 'temperature' => 0.1, 'top_p' => 0.9, 'reasoning_effort' => 'low', 'top_k' => 50, 'repeat_penalty' => 1.1, 'extra' => []],
    ];

    /** Défauts serveur, même principe que DEFAULT_PROFILES (relevé live du 2026-12-15). */
    private const DEFAULT_SERVER = [
        'model' => '/var/lib/local-research-agent/models/LFM2.5-8B-A1B-Q4_0.gguf',
        'ctx' => 16384,
        'threads' => 4,
        'threads_batch' => 4,
        'parallel' => 1,
        'temp' => 0.1,
        'top_k' => 50,
        'repeat_penalty' => 1.1,
        'reasoning' => 'auto',
        'reasoning_budget' => 600,
        'extra_args' => [],
    ];

    private const PROFILE_LABELS = [
        'fast' => 'Interne (planification & résumés)',
        'fast_low' => 'Interne relances (décision de recherche, raisonnement léger)',
        'local' => 'Local — niveau unique du chat public (fusion Recherche + Réflexion + Investigation)',
        'standard' => 'Historique — ancien niveau « Recherche » (plus sélectionné)',
        'deep' => 'Historique — ancien niveau « Réflexion » (plus sélectionné)',
        'research' => 'Historique — ancien niveau « Investigation » (plus sélectionné)',
        'assistant' => 'Assistant (données de la maison, boucle d\'outils)',
        'office' => 'Complétions bureau (Euro-Office)',
        'classify' => 'Classifieur documentaire nocturne',
        'classify_low' => 'Classifieur documentaire — 2e essai (raisonnement faible)',
    ];

    public function __construct(
        private readonly ChatAdminService $adminService,
        private readonly ChatResearchService $researchService,
        private readonly ChatOfficeCompletionsService $officeCompletions,
        private readonly MistralApiClient $mistral,
        private readonly KeyValueRepository $keyValues,
        private readonly ChatUserProfileRepository $chatProfiles,
        private readonly DashboardUserRepository $users,
        private readonly ChatDefaultModeService $defaultModes,
        private readonly EntityManagerInterface $em,
        private readonly ChatMetaEngineRegistry $metaEngines,
    ) {
    }

    #[Route('/ornithorynque/chat-ia', name: 'admin_chat_ia', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $config = $this->adminService->fetchConfig();
        $middlewareUnreachable = $config === null;

        $profiles = $config['profiles'] ?? self::DEFAULT_PROFILES;
        $legacyProfiles = [];
        foreach (self::LEGACY_PROFILES as $name) {
            if (isset($profiles[$name])) {
                $legacyProfiles[$name] = $profiles[$name];
                unset($profiles[$name]);
            }
        }

        return $this->render('dashboard/chat_admin.html.twig', [
            'profiles' => $profiles,
            'legacyProfiles' => $legacyProfiles,
            'server' => $config['server'] ?? self::DEFAULT_SERVER,
            'profileLabels' => self::PROFILE_LABELS,
            'replyLengths' => $this->researchService->replyLengthProfileSettings(),
            'shoppingLevels' => $this->researchService->shoppingLevels(),
            'metaEngineList' => $this->metaEngines->engines(),
            'metaEngineLevels' => $this->metaEngines->settings(),
            'middlewareUnreachable' => $middlewareUnreachable,
            'health' => $this->adminService->fetchHealth(),
            'injectedContext' => $this->adminService->fetchContext(),
            'chatProfiles' => $this->chatProfiles->findAll(),
            'chatUserDefaultModes' => $this->userDefaultModes(),
            'defaultModeLabels' => ChatDefaultModeService::LABELS,
            'officeAiBackend' => $this->officeCompletions->resolveBackend(),
            'mistralConfigured' => $this->mistral->isConfigured(),
            'message' => (string) $request->query->get('message', ''),
            'error' => (string) $request->query->get('error', ''),
        ]);
    }

    /**
     * Supprime le profil mémorisé d'un utilisateur (faits durables consolidés
     * par le LLM au fil des échanges) : il sera reconstruit au prochain
     * summarize. Ne touche ni les conversations ni les résumés mémoire.
     */
    #[Route('/ornithorynque/chat-ia/profile/{id}/reset', name: 'admin_chat_ia_profile_reset', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_chat_profile', tokenKey: '_csrf_token')]
    public function resetProfile(int $id): Response
    {
        $profile = $this->chatProfiles->find($id);
        if (!$profile instanceof ChatUserProfile) {
            return $this->redirectToIndex(error: 'Profil mémorisé introuvable.');
        }
        $username = $profile->getUser()->getUserIdentifier();
        $this->em->remove($profile);
        $this->em->flush();

        return $this->redirectToIndex(message: sprintf('Profil mémorisé de « %s » supprimé : il sera reconstruit au prochain échange.', $username));
    }

    /**
     * Mode Minichat par défaut d'un utilisateur : il est présélectionné à chaque
     * ouverture de /chat et prime sur le dernier mode mémorisé par le navigateur.
     * Sélection vide = retour au défaut du code (Local).
     */
    #[Route('/ornithorynque/chat-ia/default-mode', name: 'admin_chat_ia_default_mode', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_chat_default_mode', tokenKey: '_csrf_token')]
    public function saveDefaultMode(Request $request): Response
    {
        $user = $this->users->find($request->request->getInt('user'));
        if (!$user instanceof DashboardUser) {
            return $this->redirectToIndex(error: 'Utilisateur introuvable.');
        }

        // Alias historiques ramenés au niveau fusionné, comme le fait le service.
        $selection = ChatDefaultModeService::LEGACY_TO_SELECTION[(string) $request->request->get('selection', '')]
            ?? (string) $request->request->get('selection', '');
        if ($selection !== '' && !in_array($selection, ChatDefaultModeService::SELECTIONS, true)) {
            return $this->redirectToIndex(error: 'Mode Minichat par défaut invalide.');
        }

        $this->defaultModes->save($user, $selection === '' ? null : $selection);

        $label = $selection === ''
            ? 'défaut du code (Local)'
            : ChatDefaultModeService::label($selection);

        return $this->redirectToIndex(message: sprintf(
            'Mode Minichat par défaut de « %s » : %s. Effet au prochain chargement du chat.',
            $user->getUserIdentifier(),
            $label,
        ));
    }

    #[Route('/ornithorynque/chat-ia/office-backend', name: 'admin_chat_ia_office_backend', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_chat_office_backend', tokenKey: '_csrf_token')]
    public function saveOfficeBackend(Request $request): Response
    {
        $backend = (string) $request->request->get('office_backend', '');
        if (!in_array($backend, [ChatOfficeCompletionsService::BACKEND_LOCAL, ChatOfficeCompletionsService::BACKEND_PRO], true)) {
            return $this->redirectToIndex(error: 'Backend des complétions bureau invalide : « local » ou « pro » attendu.');
        }

        if ($backend === ChatOfficeCompletionsService::BACKEND_PRO && !$this->mistral->isConfigured()) {
            return $this->redirectToIndex(error: 'Mode pro indisponible : aucune clé API Mistral configurée (MISTRAL_API_KEY).');
        }

        $this->keyValues->setValue(KeyValueKey::OfficeAiBackend, $backend);

        return $this->redirectToIndex(message: sprintf(
            'Complétions bureau (Euro-Office) : backend « %s » enregistré, effet à la requête suivante.',
            $backend,
        ));
    }

    #[Route('/ornithorynque/chat-ia/llm', name: 'admin_chat_ia_llm', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_chat_llm', tokenKey: '_csrf_token')]
    public function saveLlm(Request $request): Response
    {
        $profilesInput = $request->request->all('p');
        $serverInput = $request->request->all('server');

        $profiles = [];
        // Tous les profils affichés sont renvoyés, profils historiques inclus :
        // un profil omis serait remplacé par les défauts du middleware
        // (normalize_profiles hérite champ par champ).
        foreach ([...self::PROFILE_NAMES, ...self::LEGACY_PROFILES] as $name) {
            $profiles[$name] = $this->parseProfile(is_array($profilesInput[$name] ?? null) ? $profilesInput[$name] : []);
        }
        $error = null;
        $profiles = $this->collectExtraJson($profiles, $error);
        $server = $error === null ? $this->parseServer(is_array($serverInput) ? $serverInput : []) : [];
        if ($error !== null) {
            return $this->redirectToIndex(error: $error);
        }

        $result = $this->adminService->saveConfig($profiles, $server);
        if ($result['ok']) {
            $message = $result['message']
                .($result['restarted'] ? ' Backend LLM redémarré avec les nouveaux paramètres.' : '');

            return $this->redirectToIndex(message: $message);
        }

        return $this->redirectToIndex(error: $result['message']);
    }

    #[Route('/ornithorynque/chat-ia/generation', name: 'admin_chat_ia_generation', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_chat_generation', tokenKey: '_csrf_token')]
    public function saveGenerationSettings(Request $request): Response
    {
        // Limites de mots par profil : 4 champs reply_length[niveau][first|followup],
        // vide = hériter du repli (globale pour Local, illimité pour Assistant).
        $lengthsInput = $request->request->all('reply_length');
        $replyLengths = [];
        $error = null;
        // Les noms de niveaux historiques éventuellement postés sont ignorés.
        foreach (['local', 'assistant'] as $levelName) {
            $row = is_array($lengthsInput[$levelName] ?? null) ? $lengthsInput[$levelName] : [];
            $replyLengths[$levelName] = [
                'first' => $this->nullableIntOrError($row['first'] ?? null, $levelName, 'première réponse', $error),
                'followup' => $this->nullableIntOrError($row['followup'] ?? null, $levelName, 'échanges suivants', $error),
            ];
        }
        if ($error !== null) {
            return $this->redirectToIndex(error: $error);
        }

        $this->researchService->saveReplyLengths($replyLengths);
        $this->researchService->saveShoppingLevels(
            $request->request->getBoolean('shopping_local'),
            $request->request->getBoolean('shopping_assistant'),
        );
        // Le marqueur distingue « tout décoché » (aucune case envoyée) d'un
        // envoi qui ne concerne pas les méta-moteurs.
        if ($request->request->getBoolean('meta_engines_present')) {
            $this->metaEngines->saveSettings($request->request->all('meta_engines'));
        }

        return $this->redirectToIndex(message: 'Longueurs de réponse, recherche shopping et méta-moteurs enregistrés (effet au prochain échange).');
    }

    /**
     * @param array<string, mixed> $data champs du formulaire pour un profil
     * @return array<string, mixed> profil au format du middleware
     */
    private function parseProfile(array $data): array
    {
        $effort = (string) ($data['reasoning_effort'] ?? 'none');
        if (!in_array($effort, ['none', 'low', 'medium', 'high'], true)) {
            $effort = 'none';
        }

        return [
            'max_tokens' => $this->nullableInt($data['max_tokens'] ?? null),
            'temperature' => $this->nullableFloat($data['temperature'] ?? null),
            'top_p' => $this->nullableFloat($data['top_p'] ?? null),
            'top_k' => $this->nullableInt($data['top_k'] ?? null),
            'repeat_penalty' => $this->nullableFloat($data['repeat_penalty'] ?? null),
            'reasoning_effort' => $effort,
        ];
    }

    /**
     * Décode les champs « extra » (JSON libre par profil) en tableau.
     *
     * @param array<string, array<string, mixed>> $profiles
     * @return array<string, array<string, mixed>>
     */
    private function collectExtraJson(array $profiles, ?string &$error): array
    {
        foreach ($profiles as $name => $profile) {
            $raw = trim((string) ($profile['extra'] ?? '{}'));
            $decoded = $raw === '' ? [] : json_decode($raw, true);
            if (!is_array($decoded)) {
                $error = sprintf('Paramètres avancés du profil « %s » : JSON invalide.', $name);
                unset($profiles[$name]['extra']);

                return $profiles;
            }
            $profiles[$name]['extra'] = $decoded;
        }

        return $profiles;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed> section serveur au format du middleware
     */
    private function parseServer(array $data): array
    {
        $reasoning = (string) ($data['reasoning'] ?? 'auto');
        if (!in_array($reasoning, ['none', 'auto'], true)) {
            $reasoning = 'auto';
        }
        $extraArgs = [];
        foreach (preg_split('/\R/u', trim((string) ($data['extra_args'] ?? ''))) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $extraArgs[] = $line;
            }
        }

        return [
            'model' => trim((string) ($data['model'] ?? '')),
            'ctx' => $this->nullableInt($data['ctx'] ?? null),
            'threads' => $this->nullableInt($data['threads'] ?? null),
            'threads_batch' => $this->nullableInt($data['threads_batch'] ?? null),
            'parallel' => $this->nullableInt($data['parallel'] ?? null),
            'temp' => $this->nullableFloat($data['temp'] ?? null),
            'top_k' => $this->nullableInt($data['top_k'] ?? null),
            'repeat_penalty' => $this->nullableFloat($data['repeat_penalty'] ?? null),
            'reasoning' => $reasoning,
            'reasoning_budget' => $this->nullableInt($data['reasoning_budget'] ?? null),
            'extra_args' => $extraArgs,
        ];
    }

    /**
     * Comptes du dashboard avec leur mode Minichat par défaut (null = aucun,
     * donc défaut du code plus mémoire locale du navigateur).
     *
     * @return list<array{user: DashboardUser, selection: ?string}>
     */
    private function userDefaultModes(): array
    {
        $selectionByUser = $this->defaultModes->all();
        $rows = [];
        foreach ($this->users->findAllOrderedByUsername() as $user) {
            $userId = $user->getId();
            $rows[] = [
                'user' => $user,
                'selection' => $userId === null ? null : ($selectionByUser[$userId] ?? null),
            ];
        }

        return $rows;
    }

    private function redirectToIndex(string $message = '', string $error = ''): Response
    {
        $params = [];
        if ($message !== '') {
            $params['message'] = $message;
        }
        if ($error !== '') {
            $params['error'] = $error;
        }

        return $this->redirectToRoute('admin_chat_ia', $params);
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Entier optionnel validé avec bornes ; null si vide (hériter du repli) ;
     * alimente $error (référence) en cas de valeur non vide invalide.
     */
    private function nullableIntOrError(mixed $value, string $profile, string $field, ?string &$error = null): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (!is_numeric($value) || (int) $value < 0 || (int) $value > 2000) {
            $error = sprintf('Limite de mots invalide (%s, %s) : entier entre 0 et 2000 attendu, vide pour hériter du repli.', $profile, $field);

            return null;
        }

        return (int) $value;
    }
}
