package com.anthony.minichat.core

/**
 * Passerelle JNI vers le cœur Rust (`minichat-core`, feature `jni`).
 *
 * ATTENTION — contrat figé : les symboles Rust exportés sont nommés
 * `Java_com_anthony_minichat_core_NativeBridge_<méthode>`. Renommer ce paquet, cette
 * classe ou l'une de ces méthodes casse la liaison JNI. Ne rien renommer.
 *
 * Toutes les fonctions (sauf `newClient`, `sendStream` et `retryStream` qui renvoient un
 * handle) renvoient du JSON : enveloppe `{"ok":true,"data":<objet|null>}` ou
 * `{"ok":false,"error":{"kind":...,"code":...,"message":...}}`.
 * `streamNext` renvoie `{"ok":true,"data":null}` en fin de flux ; une panne en cours de
 * flux arrive comme une trame `{"kind":"failure","error":{…}}`.
 */
object NativeBridge {
    init {
        System.loadLibrary("minichat_core")
    }

    /** Crée un client pointant sur l'instance Minichat à l'URL donnée ; renvoie un pointeur. */
    external fun newClient(baseUrl: String): Long

    /** Libère un client créé par [newClient]. */
    external fun freeClient(client: Long)

    /** État de session courant (JSON). */
    external fun session(client: Long): String

    /** Connexion ; [trustDevice] dépose un cookie d'appareil de confiance nommé [deviceName]. */
    external fun login(client: Long, username: String, password: String, trustDevice: Boolean, deviceName: String?): String

    /** Déconnexion. */
    external fun logout(client: Long): String

    /** Cookies de session courants, sérialisés en JSON. */
    external fun cookies(client: Long): String

    /** Restaure des cookies sérialisés en JSON. */
    external fun setCookies(client: Long, cookies: String): String

    /** Liste des conversations, archivées ou non. */
    external fun conversations(client: Long, archived: Boolean): String

    /** Crée une conversation (titre optionnel). */
    external fun createConversation(client: Long, title: String?): String

    /** Détail d'une conversation avec ses messages. */
    external fun conversation(client: Long, id: Long): String

    /** Supprime une conversation. */
    external fun deleteConversation(client: Long, id: Long): String

    /** Archive ou désarchive une conversation. */
    external fun archiveConversation(client: Long, id: Long, archived: Boolean): String

    /** Quota d'utilisation du compte. */
    external fun quota(client: Long): String

    /** Préférences de chat du profil (JSON camelCase, dont « defaultMode »). */
    external fun chatPreferences(client: Long): String

    /** Demande l'arrêt d'une génération en cours. */
    external fun stopMessage(client: Long, conversationId: Long, messageId: Long): String

    /** Démarre un flux de génération ; renvoie un handle de flux (0 en cas d'échec immédiat). */
    external fun sendStream(client: Long, conversationId: Long, content: String, mode: String?, level: String?): Long

    /** Relance la génération d'un message ; renvoie un handle de flux. */
    external fun retryStream(client: Long, conversationId: Long, messageId: Long): Long

    /** Prochaine trame du flux (JSON) ; `{"ok":true,"data":null}` en fin de flux. */
    external fun streamNext(handle: Long): String

    /** Libère un handle de flux. */
    external fun streamFree(handle: Long)

    /** Liste des moteurs prioritaires ; data = {"engines":[…]}. */
    external fun priorityEngines(client: Long): String?

    /** Enregistre les moteurs prioritaires (tableau JSON de chaînes) ; data = {"engines":[…]}. */
    external fun setPriorityEngines(client: Long, enginesJson: String?): String?

    /** Conversations proches d'un contenu ; [excludeId] <= 0 ⇒ aucune exclusion. */
    external fun similarConversations(client: Long, content: String?, excludeId: Long): String?

    /**
     * Enregistre l'identité d'installation push ([value] nulle ⇒ effacement) ;
     * data = {"pushInstallation":…|null}.
     */
    external fun setPushInstallation(client: Long, value: String?): String?

    /**
     * Ré-attache un flux de lecture à une génération déjà lancée (en GET) ;
     * renvoie un handle de flux (0 en cas d'échec immédiat).
     */
    external fun attachStream(client: Long, conversationId: Long, messageId: Long): Long
}
