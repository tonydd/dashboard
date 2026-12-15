package com.anthony.minichat.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.KeyboardArrowDown
import androidx.compose.material.icons.filled.KeyboardArrowUp
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.anthony.minichat.data.Conversation

/**
 * Écran des conversations : liste (titre, aperçu, date), bascule archives,
 * création, archivage/restauration et suppression avec confirmation,
 * quota affiché discrètement et tirer-pour-rafraîchir.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ConversationsScreen(viewModel: MinichatViewModel) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    var conversationToDelete by remember { mutableStateOf<Conversation?>(null) }

    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text("Conversations") },
                actions = {
                    TextButton(onClick = viewModel::logout) {
                        Text("Déconnexion")
                    }
                },
            )
        },
        floatingActionButton = {
            if (!state.showingArchived) {
                ExtendedFloatingActionButton(onClick = viewModel::createConversation) {
                    Text("Nouvelle conversation")
                }
            }
        },
    ) { padding ->
        PullToRefreshBox(
            isRefreshing = state.busy,
            onRefresh = viewModel::refresh,
            modifier = Modifier
                .fillMaxSize()
                .padding(padding),
        ) {
            Column(modifier = Modifier.fillMaxSize()) {
                // Bascule archives
                Row(
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(horizontal = 16.dp, vertical = 8.dp),
                ) {
                    FilterChip(
                        selected = state.showingArchived,
                        onClick = viewModel::toggleArchived,
                        label = { Text("Archives") },
                    )
                }

                EnginesPanel(
                    state = state,
                    onOpen = viewModel::openEngines,
                    onClose = viewModel::closeEngines,
                    onAdd = viewModel::onEngineDraftAdd,
                    onRemove = viewModel::onEngineDraftRemove,
                    onSave = viewModel::saveEngines,
                )

                state.error?.let { message ->
                    Text(
                        text = message,
                        color = MaterialTheme.colorScheme.error,
                        style = MaterialTheme.typography.bodySmall,
                        modifier = Modifier.padding(horizontal = 16.dp),
                    )
                }

                if (state.conversations.isEmpty()) {
                    Text(
                        text = if (state.showingArchived) {
                            "Aucune conversation archivée."
                        } else {
                            "Aucune conversation. Créez-en une pour commencer !"
                        },
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.padding(16.dp),
                    )
                }

                LazyColumn(
                    modifier = Modifier.fillMaxSize(),
                    verticalArrangement = Arrangement.spacedBy(4.dp),
                ) {
                    items(state.conversations, key = { it.id }) { conversation ->
                        ConversationRow(
                            conversation = conversation,
                            showingArchived = state.showingArchived,
                            onClick = { viewModel.openConversation(conversation.id) },
                            onArchiveToggle = {
                                viewModel.archive(conversation.id, !conversation.archived)
                            },
                            onDelete = { conversationToDelete = conversation },
                        )
                    }

                    // Quota affiché discrètement en bas de liste
                    item {
                        state.quota?.let { quota ->
                            Text(
                                text = "Quota — mode ${quota.mode.ifEmpty { "n/a" }} : " +
                                    "${quota.requests} requêtes, " +
                                    "${quota.inputTokens} jetons d'entrée, " +
                                    "${quota.outputTokens} jetons de sortie",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                modifier = Modifier.padding(16.dp),
                            )
                        }
                    }
                }
            }
        }
    }

    // Confirmation de suppression
    conversationToDelete?.let { conversation ->
        AlertDialog(
            onDismissRequest = { conversationToDelete = null },
            title = { Text("Supprimer la conversation ?") },
            text = { Text("« ${conversation.title.ifEmpty { "Sans titre" }} » sera supprimée définitivement. Cette action est irréversible.") },
            confirmButton = {
                TextButton(
                    onClick = {
                        viewModel.delete(conversation.id)
                        conversationToDelete = null
                    },
                ) {
                    Text("Supprimer")
                }
            },
            dismissButton = {
                TextButton(onClick = { conversationToDelete = null }) {
                    Text("Annuler")
                }
            },
        )
    }
}

/** Ligne d'une conversation : titre, aperçu du dernier message, date et actions. */
@Composable
private fun ConversationRow(
    conversation: Conversation,
    showingArchived: Boolean,
    onClick: () -> Unit,
    onArchiveToggle: () -> Unit,
    onDelete: () -> Unit,
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .clickable(onClick = onClick)
            .padding(horizontal = 16.dp, vertical = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(8.dp),
    ) {
        Column(modifier = Modifier.weight(1f)) {
            Text(
                text = conversation.title.ifEmpty { "Sans titre" },
                style = MaterialTheme.typography.titleMedium,
            )
            conversation.lastMessagePreview?.let { preview ->
                Text(
                    text = preview,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    maxLines = 1,
                )
            }
            Text(
                text = relativeDateLabel(
                    conversation.updatedAt.ifEmpty { conversation.createdAt },
                ).ifEmpty { conversation.updatedAt.ifEmpty { conversation.createdAt } },
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        TextButton(onClick = onArchiveToggle) {
            Text(if (showingArchived) "Restaurer" else "Archiver")
        }
        IconButton(onClick = onDelete) {
            Icon(
                imageVector = Icons.Filled.Delete,
                contentDescription = "Supprimer",
            )
        }
    }
}

/**
 * Panneau « Sources prioritaires » : repliable, liste des moteurs enregistrés,
 * brouillon d'ajout/retrait et enregistrement. Les actions délèguent au ViewModel.
 */
@Composable
private fun EnginesPanel(
    state: ChatUiState,
    onOpen: () -> Unit,
    onClose: () -> Unit,
    onAdd: (String) -> Unit,
    onRemove: (String) -> Unit,
    onSave: () -> Unit,
) {
    var engineInput by remember { mutableStateOf("") }

    Surface(
        tonalElevation = 2.dp,
        shape = MaterialTheme.shapes.medium,
        color = MaterialTheme.colorScheme.surface,
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = 16.dp, vertical = 4.dp),
    ) {
        Column(modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp)) {
            Row(
                verticalAlignment = Alignment.CenterVertically,
                modifier = Modifier
                    .fillMaxWidth()
                    .clickable { if (state.enginesOpen) onClose() else onOpen() },
            ) {
                Text(
                    text = "Sources prioritaires",
                    style = MaterialTheme.typography.titleSmall,
                    modifier = Modifier.weight(1f),
                )
                Icon(
                    imageVector = if (state.enginesOpen) {
                        Icons.Filled.KeyboardArrowUp
                    } else {
                        Icons.Filled.KeyboardArrowDown
                    },
                    contentDescription = if (state.enginesOpen) {
                        "Replier les sources prioritaires"
                    } else {
                        "Déplier les sources prioritaires"
                    },
                )
            }

            if (state.enginesOpen) {
                if (state.enginesBusy) {
                    LinearProgressIndicator(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(vertical = 4.dp),
                    )
                }
                if (state.engines.isEmpty()) {
                    Text(
                        text = "Aucune source prioritaire enregistrée.",
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.padding(vertical = 4.dp),
                    )
                }
                state.engines.forEach { engine ->
                    Row(
                        verticalAlignment = Alignment.CenterVertically,
                        modifier = Modifier.fillMaxWidth(),
                    ) {
                        Text(
                            text = engine,
                            style = MaterialTheme.typography.bodyMedium,
                            modifier = Modifier.weight(1f),
                        )
                        IconButton(onClick = { onRemove(engine) }, enabled = !state.enginesBusy) {
                            Icon(Icons.Filled.Delete, contentDescription = "Retirer $engine")
                        }
                    }
                }

                // Brouillon : le retrait se fait sur les entrées du brouillon
                state.enginesDraft.forEach { entry ->
                    if (entry !in state.engines) {
                        Row(
                            verticalAlignment = Alignment.CenterVertically,
                            modifier = Modifier.fillMaxWidth(),
                        ) {
                            Text(
                                text = entry,
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.primary,
                                modifier = Modifier.weight(1f),
                            )
                            IconButton(
                                onClick = { onRemove(entry) },
                                enabled = !state.enginesBusy,
                            ) {
                                Icon(
                                    Icons.Filled.Delete,
                                    contentDescription = "Retirer $entry",
                                )
                            }
                        }
                    }
                }

                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(top = 4.dp),
                ) {
                    OutlinedTextField(
                        value = engineInput,
                        onValueChange = { engineInput = it },
                        label = { Text("Ajouter un moteur") },
                        singleLine = true,
                        enabled = !state.enginesBusy && state.enginesDraft.size < 10,
                        modifier = Modifier.weight(1f),
                    )
                    Button(
                        onClick = {
                            onAdd(engineInput.trim())
                            engineInput = ""
                        },
                        enabled = !state.enginesBusy &&
                            engineInput.isNotBlank() &&
                            state.enginesDraft.size < 10,
                    ) {
                        Text("Ajouter")
                    }
                }
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(top = 4.dp),
                ) {
                    Text(
                        text = "Noms de moteur ou domaines, 2 à 60 caractères, 10 maximum.",
                        style = MaterialTheme.typography.labelSmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.weight(1f),
                    )
                    Button(
                        onClick = onSave,
                        enabled = !state.enginesBusy && state.enginesDraft != state.engines,
                    ) {
                        Text("Enregistrer")
                    }
                }
            }
        }
    }
}
