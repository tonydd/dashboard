package com.anthony.minichat.data

import com.anthony.minichat.core.GatewayFailure
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonElement

/**
 * Trame de flux de génération, décodée depuis le JSON camelCase émis par le cœur Rust.
 *
 * `kind` identifie le type d'événement (created, stage, links, token, waiting, done,
 * error, stopped, unknown, failure) et `terminal` signale la dernière trame utile du flux.
 * Les champs optionnels ne sont remplis que pour les kinds concernés.
 */
@Serializable
data class StreamFrame(
    val kind: String,
    val terminal: Boolean = false,
    val messageId: Long? = null,
    val stage: String? = null,
    val message: String? = null,
    val progress: Long? = null,
    val etaSeconds: Long? = null,
    val tokensEstimated: Long? = null,
    val text: String? = null,
    val content: String? = null,
    val retrySeconds: Long? = null,
    val links: List<Source> = emptyList(),
    val sources: List<Source> = emptyList(),
    val event: String? = null,
    val data: String? = null,
    val error: GatewayFailure? = null,
    /**
     * Corps JSON envoyés au middleware (trames « done » et « stopped » uniquement) :
     * tableau des corps de requête, ou null si le cœur ne les expose pas.
     */
    val payload: JsonElement? = null,
)

/**
 * Mode de génération, avec sa valeur transmise sur le fil (`wire`) et son libellé français.
 */
enum class Mode(val wire: String, val label: String) {
    Local("local", "Local"),
    Pro("pro", "Pro"),
}

/**
 * Niveau de génération, avec sa valeur transmise sur le fil (`wire`) et son libellé français.
 */
enum class Level(val wire: String, val label: String) {
    /**
     * Variante historique conservée pour la parité avec le cœur (utilisée par [Preset.Pro]) ;
     * le serveur la ramène à « local » à l'enregistrement.
     */
    Standard("standard", "Standard"),
    Local("local", "Local"),
    Assistant("assistant", "Assistant"),
}
