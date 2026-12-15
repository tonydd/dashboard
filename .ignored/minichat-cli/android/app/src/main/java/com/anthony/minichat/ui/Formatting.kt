package com.anthony.minichat.ui

import java.time.Instant
import java.time.LocalDateTime
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import java.util.Locale

/**
 * Utilitaires de formatage des dates et de la progression, partagés par les écrans.
 *
 * Les dates du serveur sont des ISO-8601 éventuellement sans décalage horaire ;
 * [parseDate] tolère les deux formes et retombe sur l'heure locale.
 */

/** Analyse une date ISO-8601 (avec ou sans décalage) ; renvoie null si non analysable. */
fun parseDate(value: String?): ZonedDateTime? {
    val trimmed = value?.trim().orEmpty()
    if (trimmed.isEmpty()) return null
    return try {
        Instant.parse(trimmed).atZone(ZoneId.systemDefault())
    } catch (_: Exception) {
        try {
            OffsetDateTime.parse(trimmed).atZoneSameInstant(ZoneId.systemDefault())
        } catch (_: Exception) {
            try {
                LocalDateTime.parse(trimmed).atZone(ZoneId.systemDefault())
            } catch (_: Exception) {
                null
            }
        }
    }
}

private val DAY_MONTH_FORMAT: DateTimeFormatter =
    DateTimeFormatter.ofPattern("d/M", Locale.FRENCH)
private val DAY_MONTH_YEAR_FORMAT: DateTimeFormatter =
    DateTimeFormatter.ofPattern("d/M/yyyy", Locale.FRENCH)
private val TIME_FORMAT: DateTimeFormatter =
    DateTimeFormatter.ofPattern("HH:mm", Locale.FRENCH)

/**
 * Date relative en français : « à l'instant », « il y a 5 min », « il y a 3 h »,
 * « hier », « jj/mm » (ou « jj/mm/aaaa » si l'année diffère). Chaîne vide si
 * la date est absente ou illisible.
 */
fun relativeDateLabel(value: String?, now: ZonedDateTime = ZonedDateTime.now(ZoneId.systemDefault())): String {
    val date = parseDate(value) ?: return ""
    val duration = java.time.Duration.between(date, now)
    if (duration.isNegative) return DAY_MONTH_YEAR_FORMAT.format(date)
    val minutes = duration.toMinutes()
    if (minutes < 1) return "à l'instant"
    if (minutes < 60) return "il y a ${minutes}\u00A0min"
    if (date.toLocalDate() == now.toLocalDate()) return "il y a ${duration.toHours()}\u00A0h"
    if (date.toLocalDate() == now.toLocalDate().minusDays(1)) return "hier"
    return if (date.year == now.year) {
        DAY_MONTH_FORMAT.format(date)
    } else {
        DAY_MONTH_YEAR_FORMAT.format(date)
    }
}

/** Heure locale « HH:mm » d'une date ISO-8601 ; chaîne vide si illisible. */
fun timeLabel(value: String?): String {
    val date = parseDate(value) ?: return ""
    return TIME_FORMAT.format(date)
}

/** Libellé français d'un statut de message ; statut inconnu : renvoyé brut. */
fun messageStatusLabel(status: String): String = when (status) {
    "pending" -> "en attente…"
    "running" -> "génération en cours…"
    "waiting" -> "modèle indisponible, en attente…"
    "error" -> "erreur"
    "stopped" -> "arrêtée"
    "done" -> "terminé"
    else -> status
}

/**
 * Libellé de progression avec ETA lissé (moyenne exponentielle, facteur 0,3),
 * à instancier une fois par génération : « 42 % · reste ~8 s » ou, sans ETA
 * fiable, repli sur « 42 s écoulées ».
 */
class ProgressReporter(private val clock: () -> Long = System::currentTimeMillis) {
    private var startedAt: Long? = null
    private var smoothedEta: Double? = null

    /** Réinitialise l'horloge et l'ETA lissé (nouvelle génération). */
    fun reset() {
        startedAt = null
        smoothedEta = null
    }

    /**
     * Libellé de progression pour [progress] (pourcentage 0–100) et [etaSeconds]
     * (secondes restantes annoncées par le serveur) ; null quand rien à afficher.
     */
    fun label(progress: Long?, etaSeconds: Long?): String? {
        val now = clock()
        val started = startedAt ?: now.also { startedAt = it }
        val elapsed = (now - started) / 1000

        if (etaSeconds != null) {
            smoothedEta = smoothedEta?.let { 0.7 * it + 0.3 * etaSeconds } ?: etaSeconds.toDouble()
        }

        val etaText = smoothedEta?.let { "reste ~${kotlin.math.round(it).toLong()}\u00A0s" }
        val progressText = progress?.let { "${it}\u00A0%" }
        val elapsedText = "${elapsed}\u00A0s écoulées"

        return when {
            progressText != null && etaText != null -> "$progressText · $etaText"
            progressText != null -> "$progressText · $elapsedText"
            etaText != null -> etaText
            elapsed > 0 -> elapsedText
            else -> null
        }
    }
}
