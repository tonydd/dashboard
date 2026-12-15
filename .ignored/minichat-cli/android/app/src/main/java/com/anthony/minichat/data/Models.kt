package com.anthony.minichat.data

import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonElement

/**
 * Conversation renvoyée par la passerelle (liste et création).
 * Les valeurs par défaut tolèrent les réponses partielles du serveur.
 */
@Serializable
data class Conversation(
    val id: Long,
    val title: String = "",
    val archived: Boolean = false,
    val createdAt: String = "",
    val updatedAt: String = "",
    val lastMessagePreview: String? = null,
)

/** Message d'une conversation. */
@Serializable
data class Message(
    val id: Long,
    val role: String = "",
    val content: String = "",
    val mode: String = "",
    val level: String = "",
    val status: String = "",
    val error: String? = null,
    val sources: List<Source>? = null,
    /**
     * Corps JSON envoyés au middleware pour une réponse assistant (élément brut
     * conservé tel que renvoyé par le serveur, tableau des corps de requête ou null).
     */
    val payload: JsonElement? = null,
    val createdAt: String = "",
)

/** Source (lien) citée par une réponse. */
@Serializable
data class Source(
    val id: Long? = null,
    val title: String = "",
    val url: String = "",
)

/** Conversation avec l'historique de ses messages. */
@Serializable
data class ConversationDetail(
    val id: Long,
    val title: String = "",
    val archived: Boolean = false,
    val createdAt: String = "",
    val updatedAt: String = "",
    val lastMessagePreview: String? = null,
    val messages: List<Message> = emptyList(),
)

/** Quota d'utilisation du compte. */
@Serializable
data class Quota(
    val mode: String = "",
    val requests: Long = 0,
    val inputTokens: Long = 0,
    val outputTokens: Long = 0,
    val updatedAt: String? = null,
)

/** État de session renvoyé par la passerelle. */
@Serializable
data class SessionInfo(
    val authenticated: Boolean = false,
    val csrfToken: String = "",
)

/** Résultat d'une connexion. */
@Serializable
data class LoginInfo(
    val authenticated: Boolean = false,
    val trustedDevice: Boolean = false,
)

/**
 * Conversation proche d'un brouillon, renvoyée par « similar-conversations ».
 *
 * [score] est un nombre de mots significatifs partagés, jamais un pourcentage.
 */
@Serializable
data class SimilarConversation(
    val id: Long,
    val title: String = "",
    val updatedAt: String = "",
    val score: Long = 0,
)
