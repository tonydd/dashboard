package com.anthony.minichat.core

import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json

/**
 * Erreur normalisée renvoyée par le cœur Rust.
 *
 * [kind] vaut l'une des valeurs du contrat : `transport`, `status`, `json`, `io`,
 * `invalid` ou `incomplete_stream`. [code] est le code HTTP éventuel.
 */
@Serializable
data class GatewayFailure(
    val kind: String,
    val code: Int? = null,
    val message: String,
)

/** Résultat d'un appel synchrone à la passerelle : succès avec données, ou erreur typée. */
sealed interface Outcome<out T> {
    data class Success<T>(val data: T) : Outcome<T>
    data class Failure(val error: GatewayFailure) : Outcome<Nothing>
}

/** Résultat d'une lecture de flux : une trame, la fin du flux, ou une panne. */
sealed interface StreamOutcome {
    data class Frame(val frame: com.anthony.minichat.data.StreamFrame) : StreamOutcome
    data object End : StreamOutcome
    data class Failure(val error: GatewayFailure) : StreamOutcome
}

/** Enveloppe JSON générique renvoyée par toutes les fonctions natives. */
@Serializable
internal data class Envelope(
    val ok: Boolean,
    val data: kotlinx.serialization.json.JsonElement? = null,
    val error: GatewayFailure? = null,
)

/** Configuration JSON partagée : tolérante aux champs inconnus, nulls explicites omis. */
internal val wireJson: Json = Json {
    ignoreUnknownKeys = true
    explicitNulls = false
}

/**
 * Décodage de l'enveloppe JSON native vers un [Outcome].
 *
 * Aucune exception ne fuit : une panne de décodage ou un JSON inattendu devient
 * systématiquement [Outcome.Failure] (kind `json`), jamais une exception.
 */
internal inline fun <reified T> decodeOutcome(raw: String?): Outcome<T> {
    if (raw == null) {
        return Outcome.Failure(GatewayFailure(kind = "json", code = null, message = "Réponse native absente"))
    }
    val envelope = try {
        wireJson.decodeFromString(Envelope.serializer(), raw)
    } catch (e: Exception) {
        return Outcome.Failure(
            GatewayFailure(kind = "json", code = null, message = "Réponse illisible : ${e.message ?: "erreur de décodage"}"),
        )
    }
    if (!envelope.ok) {
        return Outcome.Failure(
            envelope.error ?: GatewayFailure(kind = "invalid", code = null, message = "Erreur inconnue de la passerelle"),
        )
    }
    val data = envelope.data ?: return Outcome.Failure(
        GatewayFailure(kind = "json", code = null, message = "Données manquantes dans la réponse"),
    )
    return try {
        Outcome.Success(wireJson.decodeFromJsonElement(kotlinx.serialization.serializer<T>(), data))
    } catch (e: Exception) {
        Outcome.Failure(
            GatewayFailure(kind = "json", code = null, message = "Données inattendues : ${e.message ?: "erreur de décodage"}"),
        )
    }
}

/**
 * Décodage de l'enveloppe JSON native vers un [Outcome<Unit>] : seul l'accord
 * ok/erreur est pris en compte, la charge utile est ignorée.
 */
internal fun decodeOutcomeUnit(raw: String?): Outcome<Unit> {
    if (raw == null) {
        return Outcome.Failure(GatewayFailure(kind = "json", code = null, message = "Réponse native absente"))
    }
    val envelope = try {
        wireJson.decodeFromString(Envelope.serializer(), raw)
    } catch (e: Exception) {
        return Outcome.Failure(
            GatewayFailure(kind = "json", code = null, message = "Réponse illisible : ${e.message ?: "erreur de décodage"}"),
        )
    }
    return if (envelope.ok) {
        Outcome.Success(Unit)
    } else {
        Outcome.Failure(
            envelope.error ?: GatewayFailure(kind = "invalid", code = null, message = "Erreur inconnue de la passerelle"),
        )
    }
}

/**
 * Décodage d'une trame de flux renvoyée par `streamNext`.
 *
 * - `{"ok":true,"data":null}` : fin de flux ([StreamOutcome.End]) ;
 * - trame `{"kind":"failure","error":{…}}` : panne en cours de flux ([StreamOutcome.Failure]) ;
 * - sinon : [StreamOutcome.Frame] avec la trame décodée.
 *
 * Aucune exception ne fuit : tout JSON invalide devient une panne kind `json`.
 */
internal fun decodeStreamOutcome(raw: String?): StreamOutcome {
    if (raw == null) {
        return StreamOutcome.Failure(GatewayFailure(kind = "json", code = null, message = "Flux interrompu : réponse native absente"))
    }
    val envelope = try {
        wireJson.decodeFromString(Envelope.serializer(), raw)
    } catch (e: Exception) {
        return StreamOutcome.Failure(
            GatewayFailure(kind = "json", code = null, message = "Trame illisible : ${e.message ?: "erreur de décodage"}"),
        )
    }
    if (!envelope.ok && envelope.data == null) {
        return StreamOutcome.Failure(
            envelope.error ?: GatewayFailure(kind = "invalid", code = null, message = "Erreur inconnue du flux"),
        )
    }
    val element = envelope.data ?: return StreamOutcome.End
    val frame = try {
        wireJson.decodeFromJsonElement(com.anthony.minichat.data.StreamFrame.serializer(), element)
    } catch (e: Exception) {
        return StreamOutcome.Failure(
            GatewayFailure(kind = "json", code = null, message = "Trame inattendue : ${e.message ?: "erreur de décodage"}"),
        )
    }
    if (frame.kind == "failure") {
        return StreamOutcome.Failure(
            frame.error ?: GatewayFailure(kind = "incomplete_stream", code = null, message = frame.message ?: "Flux interrompu"),
        )
    }
    return StreamOutcome.Frame(frame)
}
