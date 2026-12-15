package com.anthony.minichat.ui

import androidx.core.content.ContextCompat
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.anthony.minichat.core.GenerationBus
import com.anthony.minichat.core.GenerationService
import com.anthony.minichat.core.GatewayFailure
import com.anthony.minichat.core.MinichatClient
import com.anthony.minichat.core.Outcome
import com.anthony.minichat.data.Conversation
import com.anthony.minichat.data.ConversationDetail
import com.anthony.minichat.data.Level
import com.anthony.minichat.data.Message
import com.anthony.minichat.data.Mode
import com.anthony.minichat.data.Preset
import com.anthony.minichat.data.Quota
import com.anthony.minichat.data.SimilarConversation
import com.anthony.minichat.data.Source
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch

/** Écran actuellement affiché dans l'application. */
enum class Screen { Login, Conversations, Chat }

/** Serveur pré-rempli dans le champ d'URL : l'instance de référence. */
private const val DEFAULT_SERVER_URL = "https://dendrijver.duckdns.org"

/** État complet de l'interface, possédé et piloté par [MinichatViewModel]. */
data class ChatUiState(
    val serverUrl: String = DEFAULT_SERVER_URL,
    val username: String = "",
    val password: String = "",
    val trustDevice: Boolean = true,
    val busy: Boolean = false,
    val error: String? = null,
    val notice: String? = null,
    val screen: Screen = Screen.Login,
    val conversations: List<Conversation> = emptyList(),
    val showingArchived: Boolean = false,
    val conversation: ConversationDetail? = null,
    val messages: List<Message> = emptyList(),
    val streaming: Boolean = false,
    val streamingText: String = "",
    val streamingMessageId: Long? = null,
    val stage: String? = null,
    val progress: Long? = null,
    val etaSeconds: Long? = null,
    val sources: List<Source> = emptyList(),
    val draft: String = "",
    val quota: Quota? = null,
    val mode: Mode = Mode.Local,
    val level: Level = Level.Local,
    val preset: Preset = Preset.Local,
    val engines: List<String> = emptyList(),
    val enginesOpen: Boolean = false,
    val enginesBusy: Boolean = false,
    val enginesDraft: List<String> = emptyList(),
    val similar: List<SimilarConversation> = emptyList(),
    val notificationsDenied: Boolean = false,
)

/**
 * ViewModel qui possède l'état de l'interface et pilote le [MinichatClient]
 * fourni par l'[com.anthony.minichat.core.AppContainer].
 * Aucun appel réseau ou natif bloquant n'est fait dans les composables :
 * tout passe par ici, sur [Dispatchers.IO].
 */
class MinichatViewModel(private val container: com.anthony.minichat.core.AppContainer) : ViewModel() {

    private val _state = MutableStateFlow(ChatUiState())
    val state: StateFlow<ChatUiState> = _state.asStateFlow()

    private var client: MinichatClient? = null

    /** Vrai si la génération pilotée par le service est une relance/rattachement. */
    private var generationIsRetry: Boolean = false

    private var pollJob: Job? = null
    private var similarJob: Job? = null

    /** Statuts d'un message assistant dont la génération n'est pas terminée. */
    private val activeStatuses = setOf("pending", "running", "waiting")

    init {
        val saved = Preset.fromWire(container.appSettings.lastPreset())
        _state.update {
            it.copy(
                preset = saved,
                mode = saved.mode,
                level = saved.level,
                notificationsDenied = container.appSettings.notificationsDenied(),
            )
        }
        restoreSession()
        observeGenerationService()
    }

    /**
     * Observe le service de génération : l'état vivant alimente la bulle de streaming
     * et les résultats terminaux finalisent le message assistant. Le flux SSE appartient
     * au service (premier plan), pas au ViewModel : il survit à la mise en arrière-plan.
     */
    private fun observeGenerationService() {
        viewModelScope.launch {
            GenerationBus.state.collect { service ->
                val current = _state.value
                when {
                    // Génération pilotée par le service pour la conversation affichée : miroir.
                    service != null && service.conversationId == current.conversation?.id -> _state.update {
                        it.copy(
                            streaming = true,
                            streamingText = service.streamingText,
                            streamingMessageId = service.messageId ?: it.streamingMessageId,
                            stage = service.stage,
                            progress = service.progress,
                            etaSeconds = service.etaSeconds,
                            sources = service.sources,
                        )
                    }

                    // Le service a terminé (ou a été arrêté) : on rend la main, sauf si un
                    // résultat terminal est sur le point d'arriver (il finalisera l'écran).
                    service == null && current.streaming -> _state.update {
                        it.copy(streaming = false, stage = null, progress = null, etaSeconds = null)
                    }

                    else -> Unit
                }
            }
        }
        viewModelScope.launch {
            GenerationBus.results.collect { result -> applyGenerationResult(result) }
        }
    }

    /** Finalise l'écran à partir d'un résultat terminal publié par le service. */
    private fun applyGenerationResult(result: GenerationBus.Result) {
        if (result !is GenerationBus.Result.Terminal) return
        if (result.conversationId != _state.value.conversation?.id) return
        when (result.kind) {
            "done", "stopped" -> finishAssistantMessage(
                content = result.content,
                status = result.kind,
                sources = result.sources,
                payload = result.payload,
                isRetry = generationIsRetry,
            )

            else -> _state.update {
                it.copy(
                    streaming = false,
                    stage = null,
                    progress = null,
                    etaSeconds = null,
                    error = result.errorMessage ?: "Panne du flux.",
                )
            }
        }
    }

    /** Mémorise le refus (Android 13+) de la permission de notification pour l'affichage d'aide. */
    fun onNotificationsPermissionResult(granted: Boolean) {
        container.appSettings.setNotificationsDenied(!granted)
        _state.update { it.copy(notificationsDenied = !granted) }
    }

    /** Ouvre les réglages de notification de l'application (permission refusée). */
    fun openNotificationSettings() {
        val intent = android.content.Intent(android.provider.Settings.ACTION_APP_NOTIFICATION_SETTINGS)
            .putExtra(android.provider.Settings.EXTRA_APP_PACKAGE, container.appContext.packageName)
            .addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)
        runCatching { container.appContext.startActivity(intent) }
    }

    /** Applique l'identité d'installation push persistée au client fraîchement créé. */
    private fun applyPushInstallation(target: MinichatClient) {        viewModelScope.launch(Dispatchers.IO) {
            val installationId = container.appSettings.pushInstallationId()
            when (val outcome = target.setPushInstallation(installationId)) {
                is Outcome.Success -> Unit
                is Outcome.Failure -> _state.update {
                    it.copy(error = "Identité d'installation refusée : ${outcome.error.message}")
                }
            }
        }
    }

    /**
     * Applique le mode par défaut du profil si aucun choix local n'a encore été
     * mémorisé : l'utilisateur n'a rien décidé sur cet appareil, on suit le serveur.
     * Un échec de l'appel est silencieux (le préréglage courant est conservé).
     */
    private fun applyDefaultPreset(target: MinichatClient) {
        viewModelScope.launch(Dispatchers.IO) {
            if (container.appSettings.lastPreset() != null) return@launch
            val defaultMode = when (val outcome = target.defaultChatMode()) {
                is Outcome.Success -> outcome.data
                is Outcome.Failure -> return@launch
            }
            if (defaultMode.isBlank()) return@launch
            val preset = Preset.fromWire(defaultMode)
            _state.update { it.copy(preset = preset, mode = preset.mode, level = preset.level) }
        }
    }

    /** Restaure une session sauvegardée : si le cookie est encore valide, on va aux conversations. */
    private fun restoreSession() {
        viewModelScope.launch(Dispatchers.IO) {
            val stored = container.sessionStore.load() ?: return@launch
            if (stored.cookiesJson == null) return@launch
            val newClient = container.clientFor(stored.baseUrl)
            newClient.restoreCookies(stored.cookiesJson)
            when (val outcome = newClient.session()) {
                is Outcome.Success ->
                    if (outcome.data.authenticated) {
                        client = newClient
                        applyPushInstallation(newClient)
                        applyDefaultPreset(newClient)
                        refreshEngines()
                        _state.update { it.copy(screen = Screen.Conversations, serverUrl = stored.baseUrl, username = stored.username) }
                        refreshQuota()
                        refresh()
                    } else {
                        newClient.close()
                    }

                is Outcome.Failure -> newClient.close()
            }
        }
    }

    // ---------------------------------------------------------------------
    // Formulaire de connexion
    // ---------------------------------------------------------------------

    fun onServerUrlChange(value: String) = _state.update { it.copy(serverUrl = value) }

    fun onUsernameChange(value: String) = _state.update { it.copy(username = value) }

    fun onPasswordChange(value: String) = _state.update { it.copy(password = value) }

    fun onTrustDeviceChange(value: Boolean) = _state.update { it.copy(trustDevice = value) }

    fun onModeChange(value: Mode) = _state.update { it.copy(mode = value) }

    fun onLevelChange(value: Level) = _state.update { it.copy(level = value) }

    /** Connexion au serveur puis chargement de la liste des conversations. */
    fun login() {
        val current = _state.value
        if (current.busy) return
        if (current.serverUrl.isBlank() || current.username.isBlank() || current.password.isBlank()) {
            _state.update { it.copy(error = "Veuillez renseigner l'URL du serveur, l'identifiant et le mot de passe.") }
            return
        }
        _state.update { it.copy(busy = true, error = null, notice = null) }
        viewModelScope.launch(Dispatchers.IO) {
            client?.close()
            val newClient = container.clientFor(current.serverUrl.trim())
            client = newClient
            when (val outcome = newClient.login(
                username = current.username.trim(),
                password = current.password,
                trustDevice = current.trustDevice,
                deviceName = null,
            )) {
                is Outcome.Success -> {
                    container.sessionStore.save(
                        com.anthony.minichat.core.StoredSession(
                            baseUrl = current.serverUrl.trim(),
                            username = current.username.trim(),
                            cookiesJson = newClient.cookiesJson(),
                        )
                    )
                    _state.update { it.copy(busy = false, password = "", screen = Screen.Conversations) }
                    applyPushInstallation(newClient)
                    applyDefaultPreset(newClient)
                    refreshEngines()
                    refreshQuota()
                    refresh()
                }

                is Outcome.Failure -> _state.update {
                    it.copy(busy = false, error = "Connexion impossible : ${outcome.error.message}")
                }
            }
        }
    }

    /** Déconnexion et retour à l'écran de connexion. */
    fun logout() {
        viewModelScope.launch(Dispatchers.IO) {
            container.appContext.startService(GenerationService.stopIntent(container.appContext))
            pollJob?.cancel()
            similarJob?.cancel()
            client?.let { c ->
                c.logout()
                c.close()
            }
            client = null
            container.sessionStore.clear()
            _state.update { ChatUiState() }
        }
    }

    // ---------------------------------------------------------------------
    // Préréglages et moteurs prioritaires
    // ---------------------------------------------------------------------

    /** Change de préréglage : met à jour mode/level et mémorise le choix. */
    fun onPresetChange(preset: Preset) {
        _state.update { it.copy(preset = preset, mode = preset.mode, level = preset.level) }
        container.appSettings.setLastPreset(preset.wire)
    }

    /** Ouvre le panneau « Sources prioritaires » et (re)charge la liste serveur. */
    fun openEngines() {
        _state.update { it.copy(enginesOpen = true, enginesBusy = true, enginesDraft = it.engines) }
        loadEngines(showError = true)
    }

    /** Ferme le panneau « Sources prioritaires » sans enregistrer. */
    fun closeEngines() = _state.update { it.copy(enginesOpen = false) }

    /** Ajoute un moteur au brouillon du panneau (10 entrées au maximum, pas de doublon). */
    fun onEngineDraftAdd(value: String) {
        val entry = value.trim()
        if (entry.isEmpty()) return
        _state.update { current ->
            when {
                current.enginesDraft.size >= 10 ->
                    current.copy(error = "Dix moteurs prioritaires au maximum.")

                current.enginesDraft.any { it.equals(entry, ignoreCase = true) } -> current

                else -> current.copy(enginesDraft = current.enginesDraft + entry)
            }
        }
    }

    /** Retire un moteur du brouillon du panneau. */
    fun onEngineDraftRemove(value: String) =
        _state.update { it.copy(enginesDraft = it.enginesDraft - value) }

    /** Enregistre les moteurs prioritaires sur le serveur. */
    fun saveEngines() {
        val currentClient = client ?: return
        val draft = _state.value.enginesDraft
        _state.update { it.copy(enginesBusy = true) }
        viewModelScope.launch(Dispatchers.IO) {
            when (val outcome = currentClient.setPriorityEngines(draft)) {
                is Outcome.Success -> _state.update {
                    it.copy(
                        engines = outcome.data,
                        enginesDraft = outcome.data,
                        enginesBusy = false,
                        notice = "Sources prioritaires enregistrées.",
                    )
                }

                is Outcome.Failure -> _state.update {
                    it.copy(enginesBusy = false, error = "Enregistrement impossible : ${messageFor(outcome.error)}")
                }
            }
        }
    }

    /** Recharge silencieusement la liste des moteurs prioritaires (après connexion). */
    private fun refreshEngines() {
        loadEngines(showError = false)
    }

    private fun loadEngines(showError: Boolean) {
        val currentClient = client ?: return
        viewModelScope.launch(Dispatchers.IO) {
            when (val outcome = currentClient.priorityEngines()) {
                is Outcome.Success -> _state.update {
                    it.copy(
                        engines = outcome.data,
                        enginesDraft = if (it.enginesOpen) outcome.data else it.enginesDraft,
                        enginesBusy = false,
                    )
                }

                is Outcome.Failure -> if (showError) {
                    _state.update {
                        it.copy(enginesBusy = false, error = "Impossible de charger les sources prioritaires : ${outcome.error.message}")
                    }
                }
            }
        }
    }

    // ---------------------------------------------------------------------
    // Conversations
    // ---------------------------------------------------------------------

    /** Recharge la liste des conversations en tenant compte du filtre archives. */
    fun refresh() {
        val currentClient = client ?: return
        viewModelScope.launch(Dispatchers.IO) {
            val archived = _state.value.showingArchived
            when (val outcome = currentClient.conversations(archived)) {
                is Outcome.Success -> _state.update { it.copy(conversations = outcome.data) }
                is Outcome.Failure -> _state.update { it.copy(error = "Impossible de charger les conversations : ${outcome.error.message}") }
            }
        }
    }

    /** Bascule entre conversations actives et archives, puis recharge. */
    fun toggleArchived() {
        _state.update { it.copy(showingArchived = !it.showingArchived) }
        refresh()
    }

    /** Ouvre une conversation et charge son détail (messages). */
    fun openConversation(id: Long) {
        val currentClient = client ?: return
        _state.update { it.copy(busy = true, error = null) }
        viewModelScope.launch(Dispatchers.IO) {
            when (val outcome = currentClient.conversation(id)) {
                is Outcome.Success -> {
                    _state.update {
                        it.copy(busy = false, screen = Screen.Chat, conversation = outcome.data, messages = outcome.data.messages)
                    }
                    maybeReattachStream(outcome.data)
                }

                is Outcome.Failure -> _state.update {
                    it.copy(busy = false, error = "Impossible d'ouvrir la conversation : ${messageFor(outcome.error)}")
                }
            }
        }
    }

    /** Ferme le chat et retourne à la liste des conversations. */
    fun closeConversation() {
        _state.update { it.copy(screen = Screen.Conversations, conversation = null, messages = emptyList()) }
        refresh()
    }

    /** Crée une nouvelle conversation vide et l'ouvre. */
    fun createConversation() {
        val currentClient = client ?: return
        viewModelScope.launch(Dispatchers.IO) {
            when (val outcome = currentClient.createConversation(null)) {
                is Outcome.Success -> {
                    refresh()
                    openConversation(outcome.data.id)
                }

                is Outcome.Failure -> _state.update {
                    it.copy(error = "Création impossible : ${outcome.error.message}")
                }
            }
        }
    }

    /** Archive ou restaure une conversation. */
    fun archive(id: Long, archived: Boolean) {
        val currentClient = client ?: return
        viewModelScope.launch(Dispatchers.IO) {
            when (val outcome = currentClient.archiveConversation(id, archived)) {
                is Outcome.Success -> {
                    if (_state.value.conversation?.id == id && archived) closeConversation() else refresh()
                }

                is Outcome.Failure -> _state.update {
                    it.copy(error = "Archivage impossible : ${outcome.error.message}")
                }
            }
        }
    }

    /** Supprime définitivement une conversation. */
    fun delete(id: Long) {
        val currentClient = client ?: return
        viewModelScope.launch(Dispatchers.IO) {
            when (val outcome = currentClient.deleteConversation(id)) {
                is Outcome.Success -> {
                    if (_state.value.conversation?.id == id) closeConversation() else refresh()
                }

                is Outcome.Failure -> _state.update {
                    it.copy(error = "Suppression impossible : ${outcome.error.message}")
                }
            }
        }
    }

    /** Rafraîchit le quota affiché discrètement. */
    fun refreshQuota() {
        val currentClient = client ?: return
        viewModelScope.launch(Dispatchers.IO) {
            when (val outcome = currentClient.quota()) {
                is Outcome.Success -> _state.update { it.copy(quota = outcome.data) }
                is Outcome.Failure -> Unit // le quota est purement informatif
            }
        }
    }

    // ---------------------------------------------------------------------
    // Chat et flux de génération
    // ---------------------------------------------------------------------

    fun onDraftChange(value: String) {
        _state.update { it.copy(draft = value) }
        similarJob?.cancel()
        // Suggestions de conversations proches : seulement si le brouillon contient
        // au moins un mot de 4 lettres ou plus, avec un debounce de 400 ms.
        val hasLongWord = value.split(WHITESPACE).any { it.length >= 4 }
        if (!hasLongWord) {
            _state.update { it.copy(similar = emptyList()) }
            return
        }
        similarJob = viewModelScope.launch(Dispatchers.IO) {
            delay(SIMILAR_DEBOUNCE_MS)
            val snapshot = _state.value
            val currentClient = client ?: return@launch
            val excludeId = snapshot.conversation?.id ?: 0L
            when (val outcome = currentClient.similarConversations(snapshot.draft, excludeId)) {
                is Outcome.Success ->
                    // Le brouillon a pu changer pendant la requête : on n'écrase pas.
                    if (_state.value.draft == snapshot.draft) {
                        _state.update { it.copy(similar = outcome.data) }
                    }

                is Outcome.Failure -> Unit // suggestions facultatives : échec silencieux
            }
        }
    }

    /** Ferme les suggestions de conversations proches sans changer le brouillon. */
    fun dismissSimilar() = _state.update { it.copy(similar = emptyList()) }

    /** Ouvre une conversation suggérée et vide le brouillon. */
    fun openSimilar(similar: SimilarConversation) {
        _state.update { it.copy(draft = "", similar = emptyList()) }
        openConversation(similar.id)
    }

    /** Envoie le brouillon et consomme le flux SSE de génération en direct. */
    fun send() {
        val current = _state.value
        val currentClient = client ?: return
        if (current.streaming || current.draft.isBlank()) return
        val conversationId = current.conversation?.id ?: return
        val content = current.draft
        // Le brouillon est consommé : les suggestions de conversations proches disparaissent.
        similarJob?.cancel()
        generationIsRetry = false
        _state.update {
            it.copy(
                draft = "",
                similar = emptyList(),
                streaming = true,
                streamingText = "",
                streamingMessageId = null,
                stage = null,
                progress = null,
                etaSeconds = null,
                sources = emptyList(),
                error = null,
            )
        }
        // Le flux SSE appartient au service de premier plan : la génération survit à la
        // mise en arrière-plan de l'activité et lève la notification de fin.
        val context = container.appContext
        ContextCompat.startForegroundService(
            context,
            GenerationService.sendIntent(
                context = context,
                baseUrl = current.serverUrl.trim(),
                conversationId = conversationId,
                conversationTitle = current.conversation?.title,
                content = content,
                mode = _state.value.mode.wire,
                level = _state.value.level.wire,
            ),
        )
        startPolling(conversationId)
    }

    /** Relance la génération d'un message en erreur. */
    fun retry(messageId: Long) {
        if (client == null) return
        if (_state.value.streaming) return
        val conversationId = _state.value.conversation?.id ?: return
        generationIsRetry = true
        _state.update {
            it.copy(
                streaming = true,
                streamingText = "",
                streamingMessageId = messageId,
                stage = null,
                progress = null,
                etaSeconds = null,
                sources = emptyList(),
                error = null,
            )
        }
        val context = container.appContext
        ContextCompat.startForegroundService(
            context,
            GenerationService.retryIntent(
                context = context,
                baseUrl = _state.value.serverUrl.trim(),
                conversationId = conversationId,
                conversationTitle = _state.value.conversation?.title,
                messageId = messageId,
            ),
        )
        startPolling(conversationId)
    }

    /** Interrompt la génération en cours (annule le job et signale l'arrêt côté serveur). */
    fun stop() {
        val current = _state.value
        val messageId = current.streamingMessageId
        val conversationId = current.conversation?.id
        container.appContext.startService(GenerationService.stopIntent(container.appContext))
        if (messageId == null || conversationId == null) {
            // Arrêt demandé avant la trame « created » : on détache seulement le flux,
            // sans appel stop — la génération continue côté serveur.
            pollJob?.cancel()
            pollJob = null
            _state.update {
                it.copy(
                    streaming = false,
                    stage = null,
                    progress = null,
                    etaSeconds = null,
                    notice = "Arrêt demandé avant le démarrage : la génération se poursuit côté serveur.",
                )
            }
            return
        }
        pollJob?.cancel()
        pollJob = null
        viewModelScope.launch(Dispatchers.IO) {
            client?.stopMessage(conversationId, messageId)
        }
        _state.update { it.copy(streaming = false, stage = null, progress = null, etaSeconds = null) }
    }

    /**
     * Finalise un message assistant : l'ajoute (ou remplace, en cas de réessai)
     * dans la liste des messages et réinitialise l'état de génération.
     */
    private fun finishAssistantMessage(
        content: String,
        status: String,
        sources: List<Source>,
        payload: kotlinx.serialization.json.JsonElement?,
        isRetry: Boolean,
    ) {
        pollJob?.cancel()
        pollJob = null
        _state.update { current ->
            val newMessage = Message(
                id = current.streamingMessageId ?: -1L,
                role = "assistant",
                content = content,
                status = status,
                sources = sources.ifEmpty { null },
                payload = payload,
            )
            // Le message peut déjà être présent (interrogation périodique de secours) : on le
            // remplace alors au lieu de l'ajouter une seconde fois.
            val known = current.messages.any { existing -> existing.id == newMessage.id }
            val updatedMessages = if (isRetry || known) {
                current.messages.map { existing ->
                    if (existing.id == newMessage.id) newMessage else existing
                }
            } else {
                current.messages + newMessage
            }
            current.copy(
                messages = updatedMessages,
                streamingText = "",
                streamingMessageId = null,
                sources = emptyList(),
                streaming = false,
                stage = null,
                progress = null,
                etaSeconds = null,
            )
        }
    }

    /**
     * Ré-attache le flux si la conversation vient d'être ouverte alors que la
     * génération de son dernier message assistant est encore en cours. Le flux
     * appartient au service de premier plan ; l'interrogation périodique de
     * secours reste active en parallèle.
     */
    private fun maybeReattachStream(detail: ConversationDetail) {
        val currentClient = client ?: return
        val running = detail.messages.lastOrNull { it.role == "assistant" } ?: return
        if (running.status !in activeStatuses) return
        generationIsRetry = true

        _state.update {
            it.copy(
                streaming = true,
                streamingText = "",
                streamingMessageId = running.id,
                stage = null,
                progress = null,
                etaSeconds = null,
                sources = emptyList(),
                error = null,
            )
        }
        val context = container.appContext
        ContextCompat.startForegroundService(
            context,
            GenerationService.attachIntent(
                context = context,
                baseUrl = _state.value.serverUrl.trim(),
                conversationId = detail.id,
                conversationTitle = detail.title,
                messageId = running.id,
            ),
        )
        startPolling(detail.id)
    }

    /**
     * Interrogation périodique de secours : toutes les 3 secondes tant qu'une
     * génération est active, avec arrêt sur statut terminal et rafraîchissement
     * du quota.
     */
    private fun startPolling(conversationId: Long) {
        pollJob?.cancel()
        pollJob = viewModelScope.launch(Dispatchers.IO) {
            while (isActive) {
                delay(POLL_INTERVAL_MS)
                if (!_state.value.streaming) break
                val currentClient = client ?: break
                when (val outcome = currentClient.conversation(conversationId)) {
                    is Outcome.Success -> {
                        val detail = outcome.data
                        _state.update { it.copy(messages = detail.messages) }
                        val lastAssistant = detail.messages.lastOrNull { it.role == "assistant" }
                        if (lastAssistant != null && lastAssistant.status !in activeStatuses) {
                            _state.update {
                                it.copy(streaming = false, stage = null, progress = null, etaSeconds = null)
                            }
                            break
                        }
                    }

                    is Outcome.Failure -> Unit // le flux actif reste la source de vérité
                }
                refreshQuota()
            }
        }
    }

    /** Message d'erreur français, avec un cas dédié pour un 409. */
    private fun messageFor(error: GatewayFailure): String =
        if (error.code == 409) "Une génération est déjà en cours." else error.message

    private companion object {
        const val SIMILAR_DEBOUNCE_MS = 400L
        const val POLL_INTERVAL_MS = 3000L
        val WHITESPACE = Regex("\\s+")
    }

    override fun onCleared() {
        pollJob?.cancel()
        similarJob?.cancel()
        // Le client n'est pas fermé ici : il appartient à l'AppContainer (portée processus)
        // et reste utilisé par GenerationService, qui survit à ce ViewModel.
        super.onCleared()
    }
}
