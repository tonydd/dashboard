package com.anthony.minichat.core

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Log
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import java.io.File
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/**
 * Session persistée côté client : URL de la passerelle, identifiant affiché et cookies.
 *
 * [cookiesJson] contient le cookie de session sérialisé ; il est toujours stocké chiffré.
 * Le mot de passe n'est JAMAIS conservé ici.
 */
data class StoredSession(
    val baseUrl: String,
    val username: String,
    val cookiesJson: String?,
)

/** Persistance de la session (chargement, enregistrement, effacement). */
interface SessionStore {
    suspend fun load(): StoredSession?
    suspend fun save(session: StoredSession)
    suspend fun clear()
}

/**
 * Magasin de session chiffré, sur le modèle de `watchdog/core/SecureCookieStore` :
 * clé AES-GCM générée et conservée dans le Keystore Android (jamais dans l'APK),
 * fichier chiffré dans `filesDir`, écriture atomique via un fichier temporaire.
 *
 * Seuls l'URL de la passerelle, le nom d'utilisateur et le cookie de session sont
 * stockés ; jamais le mot de passe.
 */
class SecureSessionStore(context: Context) : SessionStore {

    /** Enregistrement persisté : une ligne « baseUrl », une ligne « username », puis les cookies. */
    @Serializable
    private data class Persisted(
        val baseUrl: String = "",
        val username: String = "",
        val cookiesJson: String? = null,
    )

    private val file = File(context.filesDir, "minichat-session.bin")
    private val keyAlias = "minichat-session-key"
    private val ioDispatcher = Dispatchers.IO

    override suspend fun load(): StoredSession? = withContext(ioDispatcher) {
        if (!file.exists()) return@withContext null
        try {
            val plain = decrypt(file.readBytes())
            if (plain.isBlank()) return@withContext null
            val persisted = wireJson.decodeFromString(Persisted.serializer(), plain)
            if (persisted.baseUrl.isBlank()) null else StoredSession(persisted.baseUrl, persisted.username, persisted.cookiesJson)
        } catch (e: Exception) {
            Log.w(TAG, "Session stockée illisible, reprise à vide", e)
            runCatching { file.delete() }
            null
        }
    }

    override suspend fun save(session: StoredSession): Unit = withContext(ioDispatcher) {
        val plain = wireJson.encodeToString(
            Persisted.serializer(),
            Persisted(session.baseUrl, session.username, session.cookiesJson),
        )
        try {
            val tmp = File(file.parentFile, "${file.name}.tmp")
            tmp.writeBytes(encrypt(plain))
            if (!tmp.renameTo(file)) {
                file.writeBytes(tmp.readBytes())
                tmp.delete()
            }
        } catch (e: Exception) {
            Log.w(TAG, "Impossible de persister la session", e)
        }
    }

    override suspend fun clear() = withContext(ioDispatcher) {
        runCatching { file.delete() }
        Unit
    }

    private fun secretKey(): SecretKey {
        val keyStore = KeyStore.getInstance(ANDROID_KEYSTORE).apply { load(null) }
        (keyStore.getEntry(keyAlias, null) as? KeyStore.SecretKeyEntry)?.let { return it.secretKey }

        val generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, ANDROID_KEYSTORE)
        generator.init(
            KeyGenParameterSpec.Builder(keyAlias, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .build(),
        )
        return generator.generateKey()
    }

    private fun encrypt(plain: String): ByteArray {
        val cipher = Cipher.getInstance(TRANSFORMATION)
        cipher.init(Cipher.ENCRYPT_MODE, secretKey())
        val encrypted = cipher.doFinal(plain.toByteArray(Charsets.UTF_8))
        return cipher.iv + encrypted
    }

    private fun decrypt(bytes: ByteArray): String {
        if (bytes.size <= IV_LENGTH) return ""
        val cipher = Cipher.getInstance(TRANSFORMATION)
        cipher.init(Cipher.DECRYPT_MODE, secretKey(), GCMParameterSpec(128, bytes, 0, IV_LENGTH))
        val plain = cipher.doFinal(bytes, IV_LENGTH, bytes.size - IV_LENGTH)
        return String(plain, Charsets.UTF_8)
    }

    private companion object {
        const val TAG = "SecureSessionStore"
        const val ANDROID_KEYSTORE = "AndroidKeyStore"
        const val TRANSFORMATION = "AES/GCM/NoPadding"
        const val IV_LENGTH = 12
    }
}
