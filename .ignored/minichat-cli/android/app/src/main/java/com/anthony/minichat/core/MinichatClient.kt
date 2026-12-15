package com.anthony.minichat.core

import com.anthony.minichat.data.Conversation
import com.anthony.minichat.data.ConversationDetail
import com.anthony.minichat.data.LoginInfo
import com.anthony.minichat.data.Mode
import com.anthony.minichat.data.Level
import com.anthony.minichat.data.Quota
import com.anthony.minichat.data.SessionInfo
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonArray
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.locks.ReentrantLock
import kotlin.concurrent.withLock

/** Charge utile de « priority-engines » : {"engines":[…]}. */
@Serializable
private data class PriorityEnginesPayload(val engines: List<String> = emptyList())

/** Charge utile de « similar-conversations » : {"conversations":[…]}. */
@Serializable
private data class SimilarConversationsPayload(val conversations: List<com.anthony.minichat.data.SimilarConversation> = emptyList())

/** Charge utile de « chatPreferences » : {"defaultMode":"…","configured":bool,"modes":[…],"labels":{…}}. */
@Serializable
private data class ChatPreferencesPayload(val defaultMode: String? = null)

/**
 * Session de lecture d'un flux de génération renvoyé par [MinichatClient.sendStream]
 * ou [MinichatClient.retryStream].
 *
 * [next] bloque jusqu'à la prochaine trame ; [close] libère le handle natif et est
 * idempotent. Les instances ne sont pas thread-safe : un seul consommateur à la fois.
 */
class StreamSession private constructor(
    private val handle: Long,
) : AutoCloseable {
    private val closed = AtomicBoolean(false)

    /** Prochaine trame du flux, ou [StreamOutcome.End] / [StreamOutcome.Failure]. */
    fun next(): StreamOutcome {
        if (closed.get()) {
            return StreamOutcome.Failure(
                GatewayFailure(kind = "invalid", code = null, message = "Flux déjà fermé"),
            )
        }
        return decodeStreamOutcome(NativeBridge.streamNext(handle))
    }

    /** Libère le handle natif ; peut être appelé plusieurs fois sans effet. */
    override fun close() {
        if (closed.compareAndSet(false, true)) {
            NativeBridge.streamFree(handle)
        }
    }

    companion object {
        /**
         * Crée une session depuis un handle natif ; renvoie null si le handle est invalide
         * (échec immédiat côté Rust, par exemple 0).
         */
        internal fun open(handle: Long): StreamSession? =
            if (handle == 0L) null else StreamSession(handle)
    }
}

/**
 * Client haut niveau du Minichat, construit au-dessus de [NativeBridge].
 *
 * Tous les appels natifs sont exécutés sur [Dispatchers.IO] et toute erreur — y compris
 * une exception levée par la couche JNI — est convertie en [Outcome.Failure] : aucune
 * exception ne s'échappe des méthodes publiques. [close] est idempotent et libère le
 * pointeur natif sous verrou, ainsi que tout flux encore ouvert.
 */
class MinichatClient(
    baseUrl: String,
) : AutoCloseable {
    private val client: Long = NativeBridge.newClient(baseUrl)
    private val lock = ReentrantLock()
    private val closed = AtomicBoolean(false)

    private suspend inline fun <reified T> call(crossinline block: () -> String?): Outcome<T> =
        withContext(Dispatchers.IO) {
            if (closed.get()) {
                Outcome.Failure(
                    GatewayFailure(kind = "invalid", code = null, message = "Client fermé"),
                )
            } else {
                // Toute exception de la couche JNI devient une erreur typée, jamais une exception.
                val raw = try {
                    block()
                } catch (e: Exception) {
                    null
                }
                decodeOutcome<T>(raw)
            }
        }

    private suspend inline fun callUnit(crossinline block: () -> String?): Outcome<Unit> =
        withContext(Dispatchers.IO) {
            if (closed.get()) {
                Outcome.Failure(
                    GatewayFailure(kind = "invalid", code = null, message = "Client fermé"),
                )
            } else {
                val raw = try {
                    block()
                } catch (e: Exception) {
                    null
                }
                decodeOutcomeUnit(raw)
            }
        }

    /** État de session courant côté passerelle. */
    suspend fun session(): Outcome<SessionInfo> = call { NativeBridge.session(client) }

    /** Connexion avec utilisateur/mot de passe ; [trustDevice] dépose un cookie persistant. */
    suspend fun login(
        username: String,
        password: String,
        trustDevice: Boolean,
        deviceName: String? = null,
    ): Outcome<LoginInfo> = call { NativeBridge.login(client, username, password, trustDevice, deviceName) }

    /** Déconnexion de la passerelle. */
    suspend fun logout(): Outcome<Unit> = callUnit { NativeBridge.logout(client) }

    /**
     * Cookies courants du client, sérialisés en JSON, ou null s'il n'y en a pas.
     *
     * La passerelle renvoie le jar comme un objet JSON (`{"cookies":{…}}`), pas comme une chaîne :
     * on conserve donc l'élément brut pour le rendre tel quel à [restoreCookies].
     */
    fun cookiesJson(): String? = lock.withLock {
        if (closed.get()) return@withLock null
        try {
            val raw = NativeBridge.cookies(client)
            val decoded = decodeOutcome<JsonElement>(raw)
            (decoded as? Outcome.Success)?.data?.toString()?.takeIf { it != "null" }
        } catch (e: Exception) {
            null
        }
    }

    /** Restaure des cookies précédemment obtenus via [cookiesJson]. */
    suspend fun restoreCookies(json: String) {
        callUnit { NativeBridge.setCookies(client, json) }
    }

    /** Liste des conversations, archivées ou actives. */
    suspend fun conversations(archived: Boolean = false): Outcome<List<Conversation>> =
        call { NativeBridge.conversations(client, archived) }

    /** Crée une conversation (titre optionnel). */
    suspend fun createConversation(title: String? = null): Outcome<Conversation> =
        call { NativeBridge.createConversation(client, title) }

    /** Détail d'une conversation avec ses messages. */
    suspend fun conversation(id: Long): Outcome<ConversationDetail> =
        call { NativeBridge.conversation(client, id) }

    /** Supprime une conversation. */
    suspend fun deleteConversation(id: Long): Outcome<Unit> =
        callUnit { NativeBridge.deleteConversation(client, id) }

    /** Archive ou désarchive une conversation. */
    suspend fun archiveConversation(id: Long, archived: Boolean): Outcome<Conversation> =
        call { NativeBridge.archiveConversation(client, id, archived) }

    /** Quota d'utilisation du compte. */
    suspend fun quota(): Outcome<Quota> = call { NativeBridge.quota(client) }

    /** Mode par défaut du profil utilisateur (« defaultMode » des préférences de chat). */
    suspend fun defaultChatMode(): Outcome<String> {
        val outcome = call<ChatPreferencesPayload> { NativeBridge.chatPreferences(client) }
        return when (outcome) {
            is Outcome.Success -> Outcome.Success(outcome.data.defaultMode ?: "")
            is Outcome.Failure -> outcome
        }
    }

    /** Demande l'arrêt d'une génération en cours. */
    suspend fun stopMessage(conversationId: Long, messageId: Long): Outcome<Unit> =
        callUnit { NativeBridge.stopMessage(client, conversationId, messageId) }

    /** Liste des moteurs prioritaires du compte. */
    suspend fun priorityEngines(): Outcome<List<String>> {
        val outcome = call<PriorityEnginesPayload> { NativeBridge.priorityEngines(client) }
        return when (outcome) {
            is Outcome.Success -> Outcome.Success(outcome.data.engines)
            is Outcome.Failure -> outcome
        }
    }

    /**
     * Enregistre les moteurs prioritaires ; renvoie la liste telle que le serveur
     * l'a enregistrée (normalisée, 10 entrées au maximum).
     */
    suspend fun setPriorityEngines(engines: List<String>): Outcome<List<String>> {
        val payload = buildJsonArray {
            engines.forEach { entry -> add(kotlinx.serialization.json.JsonPrimitive(entry)) }
        }.toString()
        val outcome = call<PriorityEnginesPayload> { NativeBridge.setPriorityEngines(client, payload) }
        return when (outcome) {
            is Outcome.Success -> Outcome.Success(outcome.data.engines)
            is Outcome.Failure -> outcome
        }
    }

    /**
     * Conversations proches d'un contenu de brouillon ; [excludeId] <= 0 signifie
     * qu'aucune conversation n'est excluse.
     */
    suspend fun similarConversations(content: String, excludeId: Long = 0L): Outcome<List<com.anthony.minichat.data.SimilarConversation>> {
        val outcome = call<SimilarConversationsPayload> {
            NativeBridge.similarConversations(client, content, excludeId)
        }
        return when (outcome) {
            is Outcome.Success -> Outcome.Success(outcome.data.conversations)
            is Outcome.Failure -> outcome
        }
    }

    /**
     * Enregistre l'identité d'installation push envoyée avec les messages ;
     * [value] nulle la retire.
     */
    suspend fun setPushInstallation(value: String?): Outcome<Unit> =
        callUnit { NativeBridge.setPushInstallation(client, value) }

    /**
     * Démarre un flux de génération ; renvoie null en cas d'échec immédiat (le détail de
     * l'erreur doit alors être lu via une requête synchrone, par exemple [conversation]).
     */
    fun sendStream(
        conversationId: Long,
        content: String,
        mode: Mode,
        level: Level,
    ): StreamSession? = startStream { NativeBridge.sendStream(client, conversationId, content, mode.wire, level.wire) }

    /** Relance la génération d'un message existant ; renvoie null en cas d'échec immédiat. */
    fun retryStream(conversationId: Long, messageId: Long): StreamSession? =
        startStream { NativeBridge.retryStream(client, conversationId, messageId) }

    /**
     * Se rattache à une génération déjà lancée (rejeu depuis le début puis direct) ;
     * ne déclenche rien côté serveur. Renvoie null en cas d'échec immédiat.
     */
    fun attachStream(conversationId: Long, messageId: Long): StreamSession? =
        startStream { NativeBridge.attachStream(client, conversationId, messageId) }

    private fun startStream(open: () -> Long): StreamSession? = lock.withLock {
        if (closed.get()) return@withLock null
        try {
            StreamSession.open(open())
        } catch (e: Exception) {
            null
        }
    }

    /** Libère le client natif et tout flux encore ouvert ; idempotent. */
    override fun close() {
        val alreadyClosed = closed.getAndSet(true)
        if (alreadyClosed) return
        lock.withLock {
            try {
                NativeBridge.freeClient(client)
            } catch (e: Exception) {
                // La fermeture ne doit jamais propager : le pointeur est peut-être déjà libéré.
            }
        }
    }
}
