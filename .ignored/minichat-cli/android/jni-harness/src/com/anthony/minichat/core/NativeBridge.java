package com.anthony.minichat.core;

/**
 * Déclaration Java des 24 symboles JNI exportés par libminichat_core.so
 * (crates/minichat-core/src/jni_bridge.rs). Les noms et signatures reproduisent l'objet Kotlin
 * documenté dans jni_bridge.rs ; ce fichier sert uniquement au harnais JVM hors Gradle.
 */
public final class NativeBridge {
    static {
        System.loadLibrary("minichat_core");
    }

    private NativeBridge() {}

    // --- Cycle de vie -------------------------------------------------------------------------
    public static native long newClient(String baseUrl);

    public static native void freeClient(long client);

    // --- Authentification ---------------------------------------------------------------------
    public static native String login(long client, String username, String password,
                                      boolean trustDevice, String deviceName);

    public static native String session(long client);

    public static native String logout(long client);

    public static native String cookies(long client);

    public static native String setCookies(long client, String cookies);

    // --- Conversations ------------------------------------------------------------------------
    public static native String conversations(long client, boolean archived);

    public static native String createConversation(long client, String title);

    public static native String conversation(long client, long conversationId);

    public static native String deleteConversation(long client, long conversationId);

    public static native String archiveConversation(long client, long conversationId,
                                                    boolean archived);

    public static native String quota(long client);

    public static native String chatPreferences(long client);

    // --- Messages et flux ---------------------------------------------------------------------
    public static native String stopMessage(long client, long conversationId, long messageId);

    public static native long sendStream(long client, long conversationId, String content,
                                         String mode, String level);

    public static native long retryStream(long client, long conversationId, long messageId);

    public static native String streamNext(long handle);

    public static native void streamFree(long handle);

    // --- Moteurs prioritaires, suggestions et push (rattrapage du minichat web) -----------------
    public static native String priorityEngines(long client);

    public static native String setPriorityEngines(long client, String enginesJson);

    public static native String similarConversations(long client, String content, long excludeId);

    public static native long attachStream(long client, long conversationId, long messageId);

    public static native String setPushInstallation(long client, String value);
}
