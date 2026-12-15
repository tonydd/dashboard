# Règles ProGuard/R8 (minification désactivée ; conservées par sécurité).
# Les méthodes natives sont résolues par JNI via leurs noms exacts : ne jamais les renommer.
-keepclasseswithmembernames class com.anthony.minichat.core.NativeBridge {
    native <methods>;
}
-keepclassmembers class kotlinx.serialization.json.** { *; }
-keep,includedescriptorclasses class com.anthony.minichat.**$$serializer { *; }
-keepclassmembers class com.anthony.minichat.** {
    *** Companion;
}
-keepclasseswithmembers class com.anthony.minichat.** {
    kotlinx.serialization.KSerializer serializer(...);
}
