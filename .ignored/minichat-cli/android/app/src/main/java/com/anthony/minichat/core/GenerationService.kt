package com.anthony.minichat.core

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder
import androidx.core.app.NotificationCompat
import androidx.core.app.ServiceCompat
import com.anthony.minichat.R
import com.anthony.minichat.data.Source
import com.anthony.minichat.ui.MainActivity
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonElement

/**
 * Bus partagé entre [GenerationService] et l'interface : le service y publie l'état
 * courant de la génération (état vivant) et son résultat terminal. Le ViewModel
 * observe ces deux flux : le service possède le flux SSE, l'interface n'en est que
 * le miroir, et survit ainsi à la mise en arrière-plan de l'activité.
 */
object GenerationBus {

    /** État vivant d'une génération pilotée par le service ; null quand rien ne tourne. */
    data class State(
        val conversationId: Long,
        val conversationTitle: String?,
        val messageId: Long? = null,
        val stage: String? = null,
        val progress: Long? = null,
        val etaSeconds: Long? = null,
        val streamingText: String = "",
        val sources: List<Source> = emptyList(),
    )

    /** Résultat terminal d'une génération : consommé par le ViewModel pour finaliser l'écran. */
    sealed interface Result {
        data class Terminal(
            val conversationId: Long,
            val messageId: Long?,
            val kind: String, // "done", "stopped", "error", "failure"
            val content: String,
            val sources: List<Source>,
            val payload: JsonElement?,
            val errorMessage: String?,
        ) : Result
    }

    private val _state = MutableStateFlow<State?>(null)

    /** État vivant de la génération en cours (ou null). */
    val state: StateFlow<State?> = _state.asStateFlow()

    private val _results = MutableSharedFlow<Result>(extraBufferCapacity = 16)

    /** Résultats terminaux, émis une fois par génération. */
    val results: SharedFlow<Result> = _results.asSharedFlow()

    /** Publication interne réservée au service. */
    internal fun publish(state: State?) {
        _state.value = state
    }

    /** Publication interne d'un résultat terminal, réservée au service. */
    internal fun publish(result: Result) {
        _results.tryEmit(result)
    }
}

/**
 * Service de premier plan qui possède le cycle de vie d'une génération : il ouvre le
 * flux SSE via le client JNI ([MinichatClient], reconstruit depuis [AppContainer]),
 * maintient une notification permanente tant que la génération tourne, publie les
 * trames dans [GenerationBus] pour l'interface, puis poste une notification finale
 * (succès ou erreur) avec un lien profond vers la conversation avant de s'arrêter.
 *
 * Le flux ainsi que cette classe ne dépendent d'aucun `viewModelScope` : la génération
 * survit à la mise en arrière-plan de l'activité, voire à sa destruction. En revanche,
 * elle meurt avec le processus (cf. docs/ANDROID.md § « Limites connues »).
 *
 * Aucun nouveau symbole JNI n'est nécessaire : le service réutilise `sendStream`,
 * `retryStream`, `attachStream`, `streamNext` et `streamFree` existants.
 */
class GenerationService : Service() {

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)

    /** Vrai dès qu'un résultat terminal a été émis pour la génération courante. */
    @Volatile
    private var terminalEmitted: Boolean = false

    /** Session de flux en cours (une seule à la fois) ; fermée sous verrou. */
    private var session: StreamSession? = null
    private val sessionLock = Any()

    private lateinit var notificationManager: NotificationManager

    override fun onCreate() {
        super.onCreate()
        notificationManager = getSystemService(NOTIFICATION_SERVICE) as NotificationManager
        createChannel()
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) {
            ACTION_STOP -> handleStop()
            ACTION_SEND, ACTION_RETRY, ACTION_ATTACH -> handleStart(intent)
            else -> stopSelf()
        }
        // Jamais de relance automatique : une génération interrompue par le système ne
        // doit pas être rejouée à l'insu de l'utilisateur.
        return START_NOT_STICKY
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onDestroy() {
        scope.cancel()
        closeSession()
        GenerationBus.publish(null)
        super.onDestroy()
    }

    // ------------------------------------------------------------------
    // Démarrage d'une génération
    // ------------------------------------------------------------------

    private fun handleStart(intent: Intent) {
        val conversationId = intent.getLongExtra(EXTRA_CONVERSATION_ID, -1L)
        if (conversationId <= 0L) {
            stopSelf()
            return
        }
        val baseUrl = intent.getStringExtra(EXTRA_BASE_URL)
        if (baseUrl.isNullOrBlank()) {
            stopSelf()
            return
        }
        val title = intent.getStringExtra(EXTRA_CONVERSATION_TITLE)
        terminalEmitted = false
        GenerationBus.publish(
            GenerationBus.State(conversationId = conversationId, conversationTitle = title),
        )
        startForegroundCompat(buildProgressNotification(title, null, null))

        val client = MinichatApp.from(this).container.clientFor(baseUrl)
        val action = intent.action
        val messageId = intent.getLongExtra(EXTRA_MESSAGE_ID, -1L).takeIf { it > 0 }
        val content = intent.getStringExtra(EXTRA_CONTENT)
        val mode = intent.getStringExtra(EXTRA_MODE)
        val level = intent.getStringExtra(EXTRA_LEVEL)

        scope.launch {
            // La relance et le rattachement exigent un identifiant de message existant ;
            // sans lui, la requête est refusée localement sans ouvrir de flux. Un envoi
            // neuf n'a pas d'identifiant (créé par le serveur) : seul le contenu est requis.
            val isMessageBound = action == ACTION_RETRY || action == ACTION_ATTACH
            val targetMessageId = if (isMessageBound) {
                messageId ?: run {
                    notifyFailure(conversationId, null, "Identifiant de message manquant.")
                    return@launch
                }
            } else {
                // Valeur jamais transmise : la branche d'envoi ne consomme pas d'identifiant.
                -1L
            }
            val opened = runCatching {
                synchronized(sessionLock) {
                    // Une génération précédente (rattachement, relance) est remplacée.
                    runCatching { session?.close() }
                    when (action) {
                        ACTION_RETRY -> client.retryStream(conversationId, targetMessageId)
                        ACTION_ATTACH -> client.attachStream(conversationId, targetMessageId)
                        else -> {
                            val text = content ?: run {
                                notifyFailure(conversationId, null, "Contenu manquant.")
                                return@launch
                            }
                            client.sendStream(conversationId, text, modeFromWire(mode), levelFromWire(level))
                        }
                    }.also { session = it }
                }
            }.getOrNull()

            if (opened == null) {
                notifyFailure(conversationId, messageId, "Impossible de démarrer le flux.")
                return@launch
            }
            readStream(opened, conversationId, title)
        }
    }

    /** Boucle de lecture du flux : publie chaque trame dans le bus et met à jour la notification. */
    private suspend fun readStream(
        opened: StreamSession,
        conversationId: Long,
        title: String?,
    ) {
        var messageId: Long? = GenerationBus.state.value?.messageId
        try {
            while (true) {
                when (val outcome = opened.next()) {
                    is StreamOutcome.Frame -> {
                        applyFrame(outcome.frame, conversationId, title)?.let { messageId = it }
                        if (terminalEmitted) return
                    }

                    StreamOutcome.End -> {
                        if (!terminalEmitted) {
                            // Fin du flux sans trame « done » lisible : la réponse partielle
                            // (texte déjà reçu) est conservée et finalisée côté interface.
                            emitTerminal(
                                conversationId = conversationId,
                                messageId = messageId,
                                kind = "done",
                                content = GenerationBus.state.value?.streamingText.orEmpty(),
                                sources = GenerationBus.state.value?.sources.orEmpty(),
                                payload = null,
                                errorMessage = null,
                            )
                        }
                        return
                    }

                    is StreamOutcome.Failure -> {
                        if (!terminalEmitted) {
                            emitTerminal(
                                conversationId = conversationId,
                                messageId = messageId,
                                kind = "failure",
                                content = GenerationBus.state.value?.streamingText.orEmpty(),
                                sources = emptyList(),
                                payload = null,
                                errorMessage = outcome.error.message,
                            )
                        }
                        return
                    }
                }
            }
        } finally {
            runCatching { opened.close() }
            synchronized(sessionLock) { if (session === opened) session = null }
        }
    }

    /**
     * Applique une trame à l'état du bus (et à la notification de progression) ;
     * renvoie l'identifiant de message à la trame « created ».
     */
    private fun applyFrame(
        frame: com.anthony.minichat.data.StreamFrame,
        conversationId: Long,
        title: String?,
    ): Long? {
        val current = GenerationBus.state.value
            ?: GenerationBus.State(conversationId = conversationId, conversationTitle = title)
        var createdId: Long? = null
        val updated = when (frame.kind) {
            "created" -> {
                createdId = frame.messageId
                current.copy(messageId = frame.messageId)
            }

            "stage" -> current.copy(
                stage = frame.message ?: frame.stage ?: current.stage,
                progress = frame.progress,
                etaSeconds = frame.etaSeconds,
            )

            "token" -> current.copy(
                streamingText = current.streamingText + (frame.text ?: ""),
                progress = frame.progress ?: current.progress,
                etaSeconds = frame.etaSeconds ?: current.etaSeconds,
            )

            "links" -> current.copy(sources = frame.links)

            "waiting" -> current.copy(stage = frame.message ?: current.stage)

            // Trames terminales : la finalisation passe par le résultat du bus, pas par
            // l'état vivant (on ne republie pas d'état après un résultat terminal).
            "done", "stopped" -> {
                emitTerminal(
                    conversationId = conversationId,
                    messageId = frame.messageId ?: current.messageId,
                    kind = frame.kind,
                    content = frame.content ?: current.streamingText,
                    sources = frame.sources,
                    payload = frame.payload,
                    errorMessage = null,
                )
                return frame.messageId ?: current.messageId
            }

            "error" -> {
                emitTerminal(
                    conversationId = conversationId,
                    messageId = frame.messageId ?: current.messageId,
                    kind = "error",
                    content = current.streamingText,
                    sources = emptyList(),
                    payload = null,
                    errorMessage = frame.message,
                )
                return createdId
            }

            // Nouvel événement « notice » (message informatif après « created ») : ignoré
            // pour l'instant, sans altérer l'état ; "unknown" et tout autre type aussi.
            "notice", "unknown" -> current

            else -> current
        }
        GenerationBus.publish(updated)
        if (frame.kind == "created" || frame.kind == "stage" || frame.kind == "waiting") {
            updateProgressNotification(updated)
        }
        return createdId
    }

    /**
     * Émet un résultat terminal dans le bus et poste la notification finale.
     */
    private fun emitTerminal(
        conversationId: Long,
        messageId: Long?,
        kind: String,
        content: String,
        sources: List<Source>,
        payload: JsonElement?,
        errorMessage: String?,
    ) {
        terminalEmitted = true
        // D'abord l'état (null : plus rien ne tourne), ensuite le résultat terminal : le
        // ViewModel voit ainsi la fin du suivi avant la finalisation du message.
        GenerationBus.publish(null)
        GenerationBus.publish(
            GenerationBus.Result.Terminal(
                conversationId = conversationId,
                messageId = messageId,
                kind = kind,
                content = content,
                sources = sources,
                payload = payload,
                errorMessage = errorMessage,
            ),
        )
        postFinalNotification(conversationId, kind, content, errorMessage)
        stopForegroundCompat()
        stopSelf()
    }

    /** Échec d'ouverture du flux : résultat terminal immédiat sans notification de fin utile. */
    private fun notifyFailure(conversationId: Long, messageId: Long?, message: String) {
        GenerationBus.publish(
            GenerationBus.Result.Terminal(
                conversationId = conversationId,
                messageId = messageId,
                kind = "failure",
                content = "",
                sources = emptyList(),
                payload = null,
                errorMessage = message,
            ),
        )
        GenerationBus.publish(null)
        stopForegroundCompat()
        stopSelf()
    }

    // ------------------------------------------------------------------
    // Arrêt demandé par l'interface
    // ------------------------------------------------------------------

    /**
     * Dé-tache le flux sans appeler « stop » côté serveur : le ViewModel a déjà
     * fait (ou fera) l'appel `stopMessage` lui-même.
     */
    private fun handleStop() {
        closeSession()
        GenerationBus.publish(null)
        stopForegroundCompat()
        stopSelf()
    }

    private fun closeSession() {
        synchronized(sessionLock) {
            runCatching { session?.close() }
            session = null
        }
    }

    // ------------------------------------------------------------------
    // Notifications
    // ------------------------------------------------------------------

    private fun createChannel() {
        val channel = NotificationChannel(
            CHANNEL_ID,
            "Générations en cours",
            NotificationManager.IMPORTANCE_LOW,
        ).apply {
            description = "Suivi des réponses du minichat lorsqu'elles prennent plusieurs minutes."
            setShowBadge(false)
        }
        notificationManager.createNotificationChannel(channel)
    }

    /** Notification permanente de progression (titre de conversation + étape/ETA si disponibles). */
    private fun buildProgressNotification(title: String?, stage: String?, etaSeconds: Long?): Notification {
        val text = buildString {
            append(stage ?: "Minichat prépare la réponse…")
            etaSeconds?.takeIf { it > 0 }?.let { append(" · environ ").append(it).append(" s restantes") }
        }
        return NotificationCompat.Builder(this, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification)
            .setContentTitle(title ?: "Génération en cours")
            .setContentText(text)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setProgress(0, 0, true)
            .setContentIntent(openConversationIntent(0L))
            .setCategory(NotificationCompat.CATEGORY_PROGRESS)
            .build()
    }

    private fun updateProgressNotification(state: GenerationBus.State) {
        val notification = buildProgressNotification(
            title = state.conversationTitle,
            stage = state.stage,
            etaSeconds = state.etaSeconds,
        )
        runCatching { notificationManager.notify(NOTIFICATION_ID, notification) }
    }

    /** Notification finale : réponse prête (extrait) ou erreur, avec lien vers la conversation. */
    private fun postFinalNotification(conversationId: Long, kind: String, content: String, errorMessage: String?) {
        val success = kind == "done" || kind == "stopped"
        val text = when {
            !success -> errorMessage ?: "Une erreur est survenue pendant la génération."
            content.isBlank() -> "La réponse est prête."
            else -> content.lineSequence().firstOrNull { it.isNotBlank() }?.take(120) ?: "La réponse est prête."
        }
        val notification = NotificationCompat.Builder(this, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification)
            .setContentTitle(if (success) "Réponse prête" else "Échec de la génération")
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setAutoCancel(true)
            .setContentIntent(openConversationIntent(conversationId))
            .setCategory(NotificationCompat.CATEGORY_MESSAGE)
            .build()
        runCatching { notificationManager.notify(NOTIFICATION_ID, notification) }
    }

    /** Lien profond vers la conversation (ou la liste si l'identifiant est inconnu). */
    private fun openConversationIntent(conversationId: Long): PendingIntent {
        val intent = Intent(this, MainActivity::class.java).apply {
            addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            putExtra(MainActivity.EXTRA_OPEN_CONVERSATION_ID, conversationId)
        }
        return PendingIntent.getActivity(
            this,
            conversationId.toInt(),
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )
    }

    /** Passe en premier plan ; le type `dataSync` n'est déclaré qu'à partir de l'API 29. */
    private fun startForegroundCompat(notification: Notification) {
        val type = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC
        } else {
            0
        }
        ServiceCompat.startForeground(this, NOTIFICATION_ID, notification, type)
    }

    private fun stopForegroundCompat() {
        ServiceCompat.stopForeground(this, ServiceCompat.STOP_FOREGROUND_REMOVE)
    }

    // ------------------------------------------------------------------
    // Fabriques d'intents utilisées par le ViewModel
    // ------------------------------------------------------------------

    companion object {
        const val ACTION_SEND = "com.anthony.minichat.action.GENERATION_SEND"
        const val ACTION_RETRY = "com.anthony.minichat.action.GENERATION_RETRY"
        const val ACTION_ATTACH = "com.anthony.minichat.action.GENERATION_ATTACH"
        const val ACTION_STOP = "com.anthony.minichat.action.GENERATION_STOP"

        private const val CHANNEL_ID = "generation"
        private const val NOTIFICATION_ID = 1

        private const val EXTRA_BASE_URL = "baseUrl"
        private const val EXTRA_CONVERSATION_ID = "conversationId"
        private const val EXTRA_CONVERSATION_TITLE = "conversationTitle"
        private const val EXTRA_MESSAGE_ID = "messageId"
        private const val EXTRA_CONTENT = "content"
        private const val EXTRA_MODE = "mode"
        private const val EXTRA_LEVEL = "level"

        /** Demande au service de démarrer une génération (envoi d'un message). */
        fun sendIntent(
            context: Context,
            baseUrl: String,
            conversationId: Long,
            conversationTitle: String?,
            content: String,
            mode: String?,
            level: String?,
        ): Intent = Intent(context, GenerationService::class.java).apply {
            action = ACTION_SEND
            putExtra(EXTRA_BASE_URL, baseUrl)
            putExtra(EXTRA_CONVERSATION_ID, conversationId)
            putExtra(EXTRA_CONVERSATION_TITLE, conversationTitle)
            putExtra(EXTRA_CONTENT, content)
            putExtra(EXTRA_MODE, mode)
            putExtra(EXTRA_LEVEL, level)
        }

        /** Demande au service de relancer la génération d'un message en erreur. */
        fun retryIntent(
            context: Context,
            baseUrl: String,
            conversationId: Long,
            conversationTitle: String?,
            messageId: Long,
        ): Intent = Intent(context, GenerationService::class.java).apply {
            action = ACTION_RETRY
            putExtra(EXTRA_BASE_URL, baseUrl)
            putExtra(EXTRA_CONVERSATION_ID, conversationId)
            putExtra(EXTRA_CONVERSATION_TITLE, conversationTitle)
            putExtra(EXTRA_MESSAGE_ID, messageId)
        }

        /** Demande au service de se rattacher à une génération déjà lancée. */
        fun attachIntent(
            context: Context,
            baseUrl: String,
            conversationId: Long,
            conversationTitle: String?,
            messageId: Long,
        ): Intent = Intent(context, GenerationService::class.java).apply {
            action = ACTION_ATTACH
            putExtra(EXTRA_BASE_URL, baseUrl)
            putExtra(EXTRA_CONVERSATION_ID, conversationId)
            putExtra(EXTRA_CONVERSATION_TITLE, conversationTitle)
            putExtra(EXTRA_MESSAGE_ID, messageId)
        }

        /** Demande au service de dé-tacher le flux en cours (sans appel serveur). */
        fun stopIntent(context: Context): Intent =
            Intent(context, GenerationService::class.java).apply { action = ACTION_STOP }
    }

    /** Retrouve un mode depuis sa valeur fil ; « local » (défaut) sinon. */
    private fun modeFromWire(value: String?): com.anthony.minichat.data.Mode =
        com.anthony.minichat.data.Mode.entries.firstOrNull { it.wire == value }
            ?: com.anthony.minichat.data.Mode.Local

    /** Retrouve un niveau depuis sa valeur fil ; « local » (défaut) sinon. */
    private fun levelFromWire(value: String?): com.anthony.minichat.data.Level =
        com.anthony.minichat.data.Level.entries.firstOrNull { it.wire == value }
            ?: com.anthony.minichat.data.Level.Local
}
