package com.anthony.minichat.core

import android.content.Context
import android.util.Log
import java.util.concurrent.ConcurrentHashMap

/**
 * Conteneur de dépendances de l'application, sur le modèle de watchdog :
 * il possède le magasin de session et fabrique/possède les [MinichatClient].
 *
 * [clientFor] réutilise le client existant pour une même URL ; changer d'URL ferme
 * l'ancien client (et donc son pointeur natif) avant d'en créer un nouveau.
 */
class AppContainer(context: Context) {

    val sessionStore: SessionStore = SecureSessionStore(context)

    /** Contexte application : nécessaire au ViewModel pour démarrer [GenerationService]. */
    val appContext: Context = context.applicationContext

    /** Réglages persistés (identité d'installation push, dernier préréglage). */
    val appSettings: AppSettings = AppSettings(context)

    private val clients = ConcurrentHashMap<String, MinichatClient>()
    @Volatile
    private var currentBaseUrl: String? = null
    @Volatile
    private var currentClient: MinichatClient? = null

    /** Client actif pour l'URL donnée ; l'ancien client est fermé si l'URL change. */
    fun clientFor(baseUrl: String): MinichatClient {
        val existing = currentClient
        if (existing != null && currentBaseUrl == baseUrl) return existing

        synchronized(this) {
            val current = currentClient
            if (current != null && currentBaseUrl == baseUrl) return current

            if (current != null) {
                try {
                    current.close()
                } catch (e: Exception) {
                    Log.w(TAG, "Échec de fermeture de l'ancien client", e)
                }
            }
            val client = MinichatClient(baseUrl)
            clients[baseUrl] = client
            currentBaseUrl = baseUrl
            currentClient = client
            return client
        }
    }

    /** Ferme tous les clients créés par ce conteneur (fin de process ou tests). */
    fun close() {
        synchronized(this) {
            clients.values.forEach { client ->
                runCatching { client.close() }
            }
            clients.clear()
            currentBaseUrl = null
            currentClient = null
        }
    }

    private companion object {
        const val TAG = "AppContainer"
    }
}
