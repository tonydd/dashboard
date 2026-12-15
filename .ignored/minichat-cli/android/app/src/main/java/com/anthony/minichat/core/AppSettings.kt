package com.anthony.minichat.core

import android.content.Context
import android.content.SharedPreferences
import java.security.SecureRandom

/**
 * Réglages persistés de l'application (SharedPreferences) : identité d'installation
 * push et dernier préréglage choisi.
 *
 * L'identité d'installation survit à la déconnexion : elle identifie l'installation
 * de l'application, jamais l'utilisateur.
 */
class AppSettings(context: Context) {

    private val prefs: SharedPreferences = context.getSharedPreferences(FILE_NAME, Context.MODE_PRIVATE)
    private val random = SecureRandom()

    /**
     * Identité d'installation push : exactement 64 hexadécimaux minuscules, générée
     * une seule fois via [SecureRandom] puis conservée. Une valeur stockée invalide
     * (par exemple d'une ancienne version) est silencieusement régénérée.
     */
    @Synchronized
    fun pushInstallationId(): String {
        val stored = prefs.getString(KEY_PUSH_INSTALLATION, null)
        if (stored != null && PUSH_INSTALLATION_PATTERN.matches(stored)) return stored
        val bytes = ByteArray(RANDOM_BYTES)
        random.nextBytes(bytes)
        val generated = buildString(2 * RANDOM_BYTES) {
            for (byte in bytes) {
                append(HEX[(byte.toInt() shr 4) and 0x0F])
                append(HEX[byte.toInt() and 0x0F])
            }
        }
        prefs.edit().putString(KEY_PUSH_INSTALLATION, generated).apply()
        return generated
    }

    /** Dernier préréglage choisi (valeur fil), ou null si l'utilisateur n'a encore rien choisi. */
    fun lastPreset(): String? = prefs.getString(KEY_LAST_PRESET, null)

    /** Mémorise le dernier préréglage choisi (valeur fil). */
    fun setLastPreset(value: String) {
        prefs.edit().putString(KEY_LAST_PRESET, value).apply()
    }

    /** Vrai si l'utilisateur a refusé la permission de notification (Android 13+). */
    fun notificationsDenied(): Boolean = prefs.getBoolean(KEY_NOTIFICATIONS_DENIED, false)

    /** Mémorise le refus de la permission de notification. */
    fun setNotificationsDenied(denied: Boolean) {
        prefs.edit().putBoolean(KEY_NOTIFICATIONS_DENIED, denied).apply()
    }

    private companion object {
        const val FILE_NAME = "minichat-settings"
        const val KEY_PUSH_INSTALLATION = "pushInstallationId"
        const val KEY_LAST_PRESET = "lastPreset"
        const val KEY_NOTIFICATIONS_DENIED = "notificationsDenied"
        const val RANDOM_BYTES = 32
        const val HEX = "0123456789abcdef"
        val PUSH_INSTALLATION_PATTERN = Regex("[0-9a-f]{64}")
    }
}
