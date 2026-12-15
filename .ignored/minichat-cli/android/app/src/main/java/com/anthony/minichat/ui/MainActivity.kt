package com.anthony.minichat.ui

import androidx.activity.ComponentActivity
import androidx.activity.compose.BackHandler
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.Modifier
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.anthony.minichat.core.MinichatApp

/**
 * Activité principale : installe le thème, crée le ViewModel à partir du
 * conteneur d'application et aiguille entre les écrans Connexion,
 * Conversations et Chat. Le bouton retour ferme le chat vers la liste.
 */
class MainActivity : ComponentActivity() {

    /** Conversation à ouvrir depuis une notification ; mis à jour à chaque nouvelle intention. */
    private val pendingConversationId = mutableStateOf<Long?>(null)

    override fun onCreate(savedInstanceState: android.os.Bundle?) {
        super.onCreate(savedInstanceState)
        // Cible SDK 36 : le système impose le plein écran (bords compris). On
        // l'active aussi sur les anciens appareils pour que les écrans gèrent
        // les insets de la même façon partout (encoche, barre de navigation,
        // clavier) au lieu de laisser le système décaler la fenêtre.
        enableEdgeToEdge()
        val container = (application as MinichatApp).container
        // Lien profond depuis la notification de fin de génération.
        pendingConversationId.value = intent.getLongExtra(EXTRA_OPEN_CONVERSATION_ID, -1L).takeIf { it > 0 }
        setContent {
            MinichatTheme {
                val viewModel: MinichatViewModel = viewModel { MinichatViewModel(container) }
                // Fond peint par Compose : sans cette Surface, les écrans sans Scaffold (connexion)
                // laissaient voir le fond de la fenêtre native sous un schéma clair.
                Surface(
                    modifier = Modifier.fillMaxSize(),
                    color = MaterialTheme.colorScheme.background,
                ) {
                    // Ouverture de la conversation ciblée par la notification, y compris
                    // quand l'activité était déjà ouverte (onNewIntent).
                    val conversationId by pendingConversationId
                    LaunchedEffect(conversationId) {
                        conversationId?.let(viewModel::openConversation)
                        pendingConversationId.value = null
                    }
                    MinichatAppUi(viewModel)
                }
            }
        }
    }

    override fun onNewIntent(intent: android.content.Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        pendingConversationId.value = intent.getLongExtra(EXTRA_OPEN_CONVERSATION_ID, -1L).takeIf { it > 0 }
    }

    companion object {
        /** Extra du lien profond : identifiant de conversation à ouvrir. */
        const val EXTRA_OPEN_CONVERSATION_ID = "openConversationId"
    }
}

/** Aiguillage entre les écrans selon l'état du ViewModel. */
@Composable
fun MinichatAppUi(viewModel: MinichatViewModel) {
    val state = viewModel.state.collectAsStateWithLifecycle().value

    BackHandler(enabled = state.screen == Screen.Chat) {
        viewModel.closeConversation()
    }

    when (state.screen) {
        Screen.Login -> LoginScreen(viewModel)
        Screen.Conversations -> ConversationsScreen(viewModel)
        Screen.Chat -> ChatScreen(viewModel)
    }
}
