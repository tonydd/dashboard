package com.anthony.minichat.ui

import android.Manifest
import android.content.Intent
import android.net.Uri
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.core.content.ContextCompat
import android.content.pm.PackageManager
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.DragInteraction
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.isImeVisible
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material.icons.filled.Check
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.KeyboardArrowDown
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SmallFloatingActionButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.compose.foundation.text.selection.SelectionContainer
import com.anthony.minichat.data.Message
import com.anthony.minichat.data.Preset
import com.anthony.minichat.data.SimilarConversation
import com.anthony.minichat.data.Source
import kotlinx.coroutines.delay
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement

/**
 * Écran de chat : messages en bulles (rendu markdown côté assistant), sources
 * cliquables, journal d'étapes et progression lissée pendant la génération,
 * suggestions de conversations proches, sélecteur de préréglages, bouton
 * « Arrêter », « Réessayer » sur les erreurs, menu archiver/supprimer.
 */
@OptIn(ExperimentalLayoutApi::class, ExperimentalMaterial3Api::class)
@Composable
fun ChatScreen(viewModel: MinichatViewModel) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val listState = rememberLazyListState()

    // Permission de notification (Android 13+) : demandée une seule fois à l'entrée du chat.
    // En cas de refus, la génération continue de fonctionner, seule la notification manque ;
    // un bandeau discret propose d'ouvrir les réglages de notification de l'application.
    val context = LocalContext.current
    val notificationLauncher = rememberLauncherForActivityResult(
        ActivityResultContracts.RequestPermission(),
    ) { granted -> viewModel.onNotificationsPermissionResult(granted) }
    LaunchedEffect(Unit) {
        val granted = Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
            ContextCompat.checkSelfPermission(
                context,
                Manifest.permission.POST_NOTIFICATIONS,
            ) == PackageManager.PERMISSION_GRANTED
        if (!granted && !viewModel.state.value.notificationsDenied) {
            notificationLauncher.launch(Manifest.permission.POST_NOTIFICATIONS)
        }
    }

    // Item d'ancrage final (hauteur nulle) : cible de défilement pour atteindre le vrai bas du
    // contenu, même quand la bulle en cours devient plus haute que l'écran.
    val anchorIndex = state.messages.size + if (state.streaming) 1 else 0

    // Le fil suit la fin du flux tant que l'opérateur n'a pas remonté à la main : relire plus haut
    // ne doit pas provoquer de saut de défilement (même règle que le client de bureau).
    var followBottom by remember { mutableStateOf(true) }

    // Ouvrir une conversation ou démarrer une génération ramène le fil en bas.
    LaunchedEffect(state.conversation?.id) { followBottom = true }
    LaunchedEffect(state.streaming) { if (state.streaming) followBottom = true }

    // Un glissement de l'opérateur coupe le suivi ; revenir au bas le rétablit. Les défilements
    // programmatiques n'émettent pas de DragInteraction, donc le suivi ne se coupe pas tout seul.
    LaunchedEffect(listState) {
        listState.interactionSource.interactions.collect { interaction ->
            if (interaction is DragInteraction.Start) followBottom = false
        }
    }
    LaunchedEffect(listState) {
        snapshotFlow { listState.canScrollForward }.collect { canScrollForward ->
            if (!canScrollForward) followBottom = true
        }
    }

    // Défilement instantané (jamais animé : une animation relancée à chaque token empêche de
    // scroller pendant la génération) déclenché à chaque croissance de la bulle en cours.
    LaunchedEffect(
        state.conversation?.id,
        state.messages.size,
        state.streaming,
        state.streamingText.length,
        state.stage,
        state.progress,
    ) {
        if (followBottom) listState.requestScrollToItem(anchorIndex)
    }

    // L'ouverture du clavier redimensionne la liste sans changer son contenu : sans ce
    // déclencheur, le texte en cours de génération sortait par le haut du viewport.
    val keyboardOpen = WindowInsets.isImeVisible
    LaunchedEffect(keyboardOpen) {
        if (followBottom) listState.requestScrollToItem(anchorIndex)
    }

    Scaffold(
        // Insets gérés explicitement : le plein écran est imposé par targetSdk 36, et
        // laisser le Scaffold répartir lui-même encoche, barres et clavier donnait un
        // contenu écrasé à zéro quand le clavier s'ouvrait (fenêtre déjà redimensionnée
        // par le système, donc insets comptés deux fois).
        contentWindowInsets = WindowInsets(0, 0, 0, 0),
        topBar = {
            ChatTopBar(
                title = state.conversation?.title?.ifEmpty { "Sans titre" } ?: "Conversation",
                archived = state.conversation?.archived ?: false,
                onBack = viewModel::closeConversation,
                onArchiveToggle = {
                    state.conversation?.let {
                        viewModel.archive(it.id, !it.archived)
                    }
                },
                onDelete = {
                    state.conversation?.let { viewModel.delete(it.id) }
                },
            )
        },
    ) { padding ->
        // padding = hauteur de la barre supérieure (elle réserve elle-même l'encoche et
        // la barre d'état). Le composeur réserve la barre de navigation et le clavier.
        Column(
            modifier = Modifier
                .fillMaxSize()
                .padding(padding),
        ) {
            if (state.notificationsDenied) {
                NotificationPermissionBanner(onOpenSettings = viewModel::openNotificationSettings)
            }
            Box(
                modifier = Modifier
                    .weight(1f)
                    .fillMaxWidth(),
            ) {
                LazyColumn(
                    state = listState,
                    modifier = Modifier.fillMaxSize(),
                    verticalArrangement = Arrangement.spacedBy(8.dp),
                    contentPadding = androidx.compose.foundation.layout.PaddingValues(16.dp),
                ) {
                    items(state.messages, key = { it.id }) { message ->
                        MessageBubble(message = message, onRetry = { viewModel.retry(message.id) })
                    }

                    if (state.streaming) {
                        item {
                            StreamingBubble(state = state, onStop = viewModel::stop)
                        }
                    }

                    item { }
                }

                if (!followBottom) {
                    SmallFloatingActionButton(
                        onClick = {
                            followBottom = true
                            listState.requestScrollToItem(anchorIndex)
                        },
                        modifier = Modifier
                            .align(Alignment.BottomEnd)
                            .padding(16.dp),
                    ) {
                        Icon(
                            Icons.Filled.KeyboardArrowDown,
                            contentDescription = "Aller en bas",
                        )
                    }
                }
            }

            state.error?.let { message ->
                Text(
                    text = message,
                    color = MaterialTheme.colorScheme.error,
                    style = MaterialTheme.typography.bodySmall,
                    modifier = Modifier.padding(horizontal = 16.dp),
                )
            }

            SimilarSuggestions(
                similar = state.similar,
                onOpen = viewModel::openSimilar,
                onDismiss = viewModel::dismissSimilar,
            )

            Composer(
                modifier = Modifier
                    .navigationBarsPadding()
                    .imePadding(),
                draft = state.draft,
                streaming = state.streaming,
                preset = state.preset,
                onDraftChange = viewModel::onDraftChange,
                onPresetChange = viewModel::onPresetChange,
                onSend = viewModel::send,
            )
        }
    }
}

/** Barre supérieure du chat : retour, titre et menu archiver/supprimer. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun ChatTopBar(
    title: String,
    archived: Boolean,
    onBack: () -> Unit,
    onArchiveToggle: () -> Unit,
    onDelete: () -> Unit,
) {
    var menuOpen by remember { mutableStateOf(false) }
    TopAppBar(
        title = { Text(title) },
        navigationIcon = {
            IconButton(onClick = onBack) {
                Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Retour")
            }
        },
        actions = {
            IconButton(onClick = { menuOpen = true }) {
                Icon(Icons.Filled.MoreVert, contentDescription = "Menu")
            }
            DropdownMenu(expanded = menuOpen, onDismissRequest = { menuOpen = false }) {
                DropdownMenuItem(
                    text = { Text(if (archived) "Restaurer" else "Archiver") },
                    onClick = {
                        menuOpen = false
                        onArchiveToggle()
                    },
                )
                DropdownMenuItem(
                    text = { Text("Supprimer") },
                    leadingIcon = { Icon(Icons.Filled.Delete, contentDescription = null) },
                    onClick = {
                        menuOpen = false
                        onDelete()
                    },
                )
            }
        },
    )
}

/** Bulle d'un message existant (utilisateur ou assistant). */
@Composable
private fun MessageBubble(message: Message, onRetry: () -> Unit) {
    val isUser = message.role == "user"
    val alignment = if (isUser) Alignment.End else Alignment.Start
    val bubbleColor = if (isUser) {
        MaterialTheme.colorScheme.primary
    } else {
        MaterialTheme.colorScheme.surfaceVariant
    }
    val textColor = if (isUser) {
        MaterialTheme.colorScheme.onPrimary
    } else {
        MaterialTheme.colorScheme.onSurfaceVariant
    }
    val context = LocalContext.current

    Column(
        modifier = Modifier.fillMaxWidth(),
        horizontalAlignment = alignment,
    ) {
        Surface(
            shape = MaterialTheme.shapes.medium,
            color = bubbleColor,
            tonalElevation = 2.dp,
            modifier = Modifier.widthIn(max = 320.dp),
        ) {
            if (isUser) {
                Text(
                    text = message.content,
                    color = textColor,
                    style = MaterialTheme.typography.bodyMedium,
                    modifier = Modifier.padding(12.dp),
                )
            } else {
                MarkdownText(
                    text = message.content,
                    modifier = Modifier.padding(12.dp),
                )
            }
        }

        // Date, heure, copie du message et libellé « payload » (assistant uniquement,
        // quand le cœur expose les corps envoyés au middleware) : la copie porte sur le
        // texte brut reçu du serveur, pas sur le rendu markdown.
        val clipboard = LocalClipboardManager.current
        var copied by remember(message.id) { mutableStateOf(false) }
        LaunchedEffect(copied) {
            if (copied) {
                delay(1500)
                copied = false
            }
        }
        Row(
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp),
        ) {
            val date = relativeDateLabel(message.createdAt)
            val time = timeLabel(message.createdAt)
            val stamp = listOf(date, time).filter { it.isNotEmpty() }.joinToString(" · ")
            if (stamp.isNotEmpty()) {
                Text(
                    text = stamp,
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.padding(top = 2.dp),
                )
            }
            Text(
                text = if (copied) "Copié" else "Copier",
                style = MaterialTheme.typography.labelSmall,
                color = if (copied) {
                    MaterialTheme.colorScheme.primary
                } else {
                    MaterialTheme.colorScheme.onSurfaceVariant
                },
                modifier = Modifier
                    .padding(top = 2.dp)
                    .clickable {
                        clipboard.setText(AnnotatedString(message.content))
                        copied = true
                    }
                    .semantics { contentDescription = "Copier le message" },
            )
            // Libellé « payload » : uniquement pour un message assistant avec des corps
            // de requête exposés par le cœur ; l'affichage détaillé passe par le dialogue.
            var payloadOpen by remember(message.id) { mutableStateOf(false) }
            message.payload?.takeUnless { it is JsonArray && it.isEmpty() }?.let { payload ->
                val callCount = (payload as? JsonArray)?.size
                Text(
                    text = if (callCount != null && callCount > 1) "payload ($callCount appels)" else "payload",
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier
                        .padding(top = 2.dp)
                        .clickable { payloadOpen = true }
                        .semantics { contentDescription = "Afficher le payload envoyé au middleware" },
                )
                if (payloadOpen) {
                    PayloadDialog(payload = payload, onClose = { payloadOpen = false })
                }
            }
        }

        // Statut en français
        if (message.status.isNotEmpty() && message.status != "done") {
            Text(
                text = messageStatusLabel(message.status),
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(top = 4.dp),
            )
        }
        message.error?.let { errorText ->
            Text(
                text = "Erreur : $errorText",
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.error,
                modifier = Modifier.padding(top = 4.dp),
            )
            OutlinedButton(onClick = onRetry, modifier = Modifier.padding(top = 4.dp)) {
                Icon(Icons.Filled.Refresh, contentDescription = null)
                Spacer(Modifier.widthIn(min = 4.dp))
                Text("Réessayer")
            }
        }

        // Sources repliées : une ligne, dépliée au clic (voir SourcesSection).
        message.sources?.takeIf { it.isNotEmpty() }?.let { sources ->
            SourcesSection(sources = sources)
        }
    }
}

/**
 * Sources d'une réponse : repliées par défaut (une pastille par source occupait
 * plusieurs lignes d'écran), dépliées d'un clic sur le compteur.
 */
@Composable
private fun SourcesSection(sources: List<Source>, modifier: Modifier = Modifier) {
    if (sources.isEmpty()) return
    var expanded by remember { mutableStateOf(false) }
    val context = LocalContext.current
    Column(modifier = modifier.padding(top = 4.dp)) {
        Row(
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(4.dp),
            modifier = Modifier
                .clickable { expanded = !expanded }
                .semantics {
                    contentDescription = if (expanded) "Masquer les sources" else "Afficher les sources"
                },
        ) {
            Text(
                text = if (expanded) "\u25BE" else "\u25B8",
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            Text(
                text = "Sources (${sources.size})",
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        if (expanded) {
            sources.forEach { source ->
                AssistChip(
                    onClick = { openUrl(context, source.url) },
                    label = { Text(source.title.ifEmpty { source.url }) },
                    modifier = Modifier.padding(top = 2.dp),
                )
            }
        }
    }
}

/**
 * Dialogue du payload envoyé au middleware : JSON indenté, sélectionnable et
 * défilable verticalement.
 */
@Composable
private fun PayloadDialog(payload: JsonElement, onClose: () -> Unit) {
    val pretty = remember(payload) {
        Json { prettyPrint = true }.encodeToString(JsonElement.serializer(), payload)
    }
    AlertDialog(
        onDismissRequest = onClose,
        title = { Text("Payload envoyé au middleware") },
        text = {
            SelectionContainer {
                Text(
                    text = pretty,
                    style = MaterialTheme.typography.bodySmall,
                    modifier = Modifier
                        .fillMaxWidth()
                        .verticalScroll(rememberScrollState()),
                )
            }
        },
        confirmButton = {},
        dismissButton = {
            TextButton(onClick = onClose) { Text("Fermer") }
        },
    )
}

/** Bulle de génération en direct : étapes, progression lissée, texte du flux. */
@Composable
private fun StreamingBubble(state: ChatUiState, onStop: () -> Unit) {
    val context = LocalContext.current
    // ETA lissé : une horloge par génération (redémarre à chaque message en cours).
    val reporter = remember(state.streamingMessageId) { ProgressReporter() }

    Surface(
        shape = MaterialTheme.shapes.medium,
        color = MaterialTheme.colorScheme.surfaceVariant,
        tonalElevation = 2.dp,
        modifier = Modifier.widthIn(max = 320.dp),
    ) {
        Column(modifier = Modifier.padding(12.dp)) {
            // Suivi sur une seule ligne réécrite à chaque étape : le journal détaillé
            // empilait une ligne par étape reçue et repoussait le texte généré hors du
            // viewport (l'opérateur ne pouvait plus suivre le flux).
            val statusLine = listOfNotNull(
                state.stage?.takeIf { it.isNotBlank() },
                reporter.label(state.progress, state.etaSeconds),
            ).joinToString(" · ")
            if (statusLine.isNotEmpty()) {
                Text(
                    text = statusLine,
                    style = MaterialTheme.typography.labelMedium,
                    color = MaterialTheme.colorScheme.primary,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.fillMaxWidth(),
                )
            }

            if (state.progress != null) {
                LinearProgressIndicator(
                    progress = { (state.progress ?: 0L) / 100f },
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(top = 6.dp),
                )
            }
            if (state.streamingText.isNotEmpty()) {
                Box(
                    modifier = Modifier
                        .padding(top = 8.dp)
                        .background(MaterialTheme.colorScheme.surface, MaterialTheme.shapes.small)
                        .padding(8.dp)
                        .fillMaxWidth(),
                ) {
                    Text(
                        text = state.streamingText,
                        style = MaterialTheme.typography.bodyMedium,
                    )
                }
            }
            SourcesSection(
                sources = state.sources,
                modifier = Modifier.padding(top = 4.dp),
            )
            Spacer(Modifier.height(8.dp))
            Button(onClick = onStop) {
                Text("Arrêter")
            }
        }
    }
}

/** Suggestions de conversations proches du brouillon, au-dessus du composeur. */
@Composable
private fun SimilarSuggestions(
    similar: List<SimilarConversation>,
    onOpen: (SimilarConversation) -> Unit,
    onDismiss: () -> Unit,
) {
    if (similar.isEmpty()) return
    Surface(
        tonalElevation = 2.dp,
        shape = MaterialTheme.shapes.medium,
        color = MaterialTheme.colorScheme.surface,
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = 8.dp, vertical = 4.dp),
    ) {
        Column(modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(
                    text = "Cette question a déjà été posée",
                    style = MaterialTheme.typography.labelLarge,
                    modifier = Modifier.weight(1f),
                )
                IconButton(onClick = onDismiss) {
                    Icon(Icons.Filled.Close, contentDescription = "Masquer les suggestions")
                }
            }
            similar.forEach { candidate ->
                Row(
                    modifier = Modifier
                        .fillMaxWidth()
                        .clickable { onOpen(candidate) }
                        .padding(vertical = 6.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Column(modifier = Modifier.weight(1f)) {
                        Text(
                            text = candidate.title.ifEmpty { "Sans titre" },
                            style = MaterialTheme.typography.bodyMedium,
                            maxLines = 1,
                        )
                        val date = relativeDateLabel(candidate.updatedAt)
                        Text(
                            text = "${candidate.score} mots en commun" +
                                if (date.isNotEmpty()) " · $date" else "",
                            style = MaterialTheme.typography.labelSmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
            }
        }
    }
}

/** Zone de saisie : sélecteur de préréglages, champ de brouillon et bouton envoyer. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun Composer(
    modifier: Modifier = Modifier,
    draft: String,
    streaming: Boolean,
    preset: Preset,
    onDraftChange: (String) -> Unit,
    onPresetChange: (Preset) -> Unit,
    onSend: () -> Unit,
) {
    var menuOpen by remember { mutableStateOf(false) }
    Column(
        modifier = modifier
            .fillMaxWidth()
            .padding(8.dp),
    ) {
        Row(
            verticalAlignment = Alignment.Bottom,
            horizontalArrangement = Arrangement.spacedBy(4.dp),
        ) {
            // Sélecteur de mode réduit à son picto, comme le déclencheur du web : le
            // libellé du mode occupait la moitié de la largeur du champ de saisie.
            Box {
                IconButton(
                    onClick = { menuOpen = true },
                    enabled = !streaming,
                    modifier = Modifier.semantics {
                        contentDescription = "Mode ${preset.label} : ${preset.description}"
                    },
                ) {
                    Icon(
                        painter = painterResource(preset.iconRes()),
                        contentDescription = null,
                        modifier = Modifier.size(22.dp),
                        tint = MaterialTheme.colorScheme.primary,
                    )
                }
                DropdownMenu(expanded = menuOpen, onDismissRequest = { menuOpen = false }) {
                    Preset.entries.forEach { candidate ->
                        DropdownMenuItem(
                            text = {
                                Column {
                                    Text(candidate.label, style = MaterialTheme.typography.bodyMedium)
                                    Text(
                                        text = candidate.description,
                                        style = MaterialTheme.typography.labelSmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                                    )
                                }
                            },
                            leadingIcon = {
                                Icon(
                                    painter = painterResource(candidate.iconRes()),
                                    contentDescription = null,
                                    modifier = Modifier.size(18.dp),
                                )
                            },
                            trailingIcon = if (preset == candidate) {
                                { Icon(Icons.Filled.Check, contentDescription = "Mode courant") }
                            } else {
                                null
                            },
                            onClick = {
                                menuOpen = false
                                onPresetChange(candidate)
                            },
                        )
                    }
                }
            }
            OutlinedTextField(
                value = draft,
                onValueChange = onDraftChange,
                label = { Text("Votre message") },
                modifier = Modifier.weight(1f),
                enabled = !streaming,
                maxLines = 4,
            )
            IconButton(onClick = onSend, enabled = !streaming && draft.isNotBlank()) {
                Icon(Icons.AutoMirrored.Filled.Send, contentDescription = "Envoyer")
            }
        }
    }
}

/** Ouvre une URL dans le navigateur par défaut, en silence si aucune application ne l'accepte. */
private fun openUrl(context: android.content.Context, url: String) {
    if (url.isBlank()) return
    try {
        context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(url)))
    } catch (_: Exception) {
        // Aucune application pour ouvrir ce lien : on ignore.
    }
}

/**
 * Bandeau discret affiché quand la permission de notification (Android 13+) a été
 * refusée : la génération fonctionne, seule la notification de fin manque. Le bouton
 * ouvre les réglages de notification de l'application.
 */
@Composable
private fun NotificationPermissionBanner(onOpenSettings: () -> Unit) {
    Surface(
        color = MaterialTheme.colorScheme.surfaceVariant,
        modifier = Modifier.fillMaxWidth(),
    ) {
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .padding(horizontal = 16.dp, vertical = 8.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.SpaceBetween,
        ) {
            Text(
                text = "Notifications désactivées : la fin d'une génération ne sera pas signalée.",
                style = MaterialTheme.typography.bodySmall,
                modifier = Modifier.weight(1f),
            )
            TextButton(onClick = onOpenSettings) {
                Text("Réglages")
            }
        }
    }
}
