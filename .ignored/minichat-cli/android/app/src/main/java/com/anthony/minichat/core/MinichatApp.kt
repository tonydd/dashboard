package com.anthony.minichat.core

import android.app.Application
import android.content.Context

/**
 * Application Minichat : instancie le conteneur de dépendances une seule fois,
 * accessible partout via [container].
 */
class MinichatApp : Application() {

    lateinit var container: AppContainer
        private set

    override fun onCreate() {
        super.onCreate()
        container = AppContainer(this)
    }

    companion object {
        /** Raccourci d'accès au conteneur depuis une activité ou un composable. */
        fun from(context: Context): MinichatApp = context.applicationContext as MinichatApp
    }
}
