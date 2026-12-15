//! Volet de navigation de gauche : marque, nouvelle conversation, recherche locale, navigation
//! (conversations / historique / sources prioritaires), liste des conversations puis quota.
//!
//! La liste reste le contenu principal du volet : chaque ligne montre un titre, une date relative
//! et un aperçu, et ne porte qu'un seul contrôle visible — son menu d'actions.

use eframe::egui;
use minichat_core::Conversation;

use crate::format;
use crate::state::{Action, AppState, InspectorTab};
use crate::theme;

/// Largeur maximale du volet, pour garder la conversation au premier plan.
const SIDEBAR_MAX_WIDTH: f32 = 290.0;
/// Largeur réservée au menu d'actions d'une ligne, exclue de la zone cliquable.
const ROW_MENU_WIDTH: f32 = 34.0;

/// Dessine le volet de navigation gauche.
pub fn draw(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    ui.set_width(ui.available_width().min(SIDEBAR_MAX_WIDTH));

    brand(state, actions, ui);
    ui.add_space(theme::SPACE_M);

    if ui
        .add_enabled(
            !state.busy,
            theme::primary_button("+ Nouvelle conversation"),
        )
        .on_hover_text("Créer une conversation et l'ouvrir")
        .clicked()
    {
        actions.push(Action::Create);
    }
    ui.add_space(theme::SPACE_M);

    ui.add(
        egui::TextEdit::singleline(&mut state.search)
            .desired_width(f32::INFINITY)
            .hint_text("Rechercher une conversation…"),
    );
    ui.add_space(theme::SPACE_M);

    navigation(state, actions, ui);
    ui.add_space(theme::SPACE_M);

    ui.label(theme::section_label(if state.showing_archived {
        "Archivées"
    } else {
        "Récent"
    }));
    ui.add_space(theme::SPACE_XS);

    conversation_list(state, actions, ui);

    footer(state, actions, ui);
}

/// Marque du produit et déconnexion.
fn brand(state: &AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    ui.horizontal(|ui| {
        ui.label(theme::title("Minichat"));
        ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
            if ui
                .add_enabled(
                    !state.busy,
                    egui::Button::new(theme::muted("Déconnexion")).frame(false),
                )
                .on_hover_text("Se déconnecter")
                .clicked()
            {
                actions.push(Action::Logout);
            }
        });
    });
}

/// Entrées de navigation : liste active, archives et sources prioritaires.
fn navigation(state: &AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    let sources_open = state.inspector_open && state.inspector_tab == InspectorTab::Sources;
    let entries: [(&str, bool); 3] = [
        ("Conversations", !state.showing_archived),
        ("Historique", state.showing_archived),
        ("Sources prioritaires", sources_open),
    ];
    for (label, active) in entries {
        if !ui.selectable_label(active, label).clicked() {
            continue;
        }
        match label {
            "Sources prioritaires" => actions.push(Action::ShowInspector(InspectorTab::Sources)),
            "Historique" if !state.showing_archived => actions.push(Action::ToggleArchived),
            "Conversations" if state.showing_archived => actions.push(Action::ToggleArchived),
            _ => {}
        }
    }
}

/// Liste défilante des conversations de l'onglet courant, filtrée par la recherche.
fn conversation_list(state: &AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    let now = format::now_epoch_secs();
    let streaming_conversation = state
        .streaming
        .as_ref()
        .map(|streaming| streaming.conversation_id);
    let mut pending: Option<Action> = None;

    egui::ScrollArea::vertical()
        .id_salt("conversations-liste")
        .auto_shrink([false, false])
        .show(ui, |ui| {
            let conversations = state.filtered_conversations();
            if conversations.is_empty() {
                ui.label(theme::muted(empty_label(state)));
                return;
            }
            for conversation in &conversations {
                let selected = state.selected == Some(conversation.id);
                let running = streaming_conversation == Some(conversation.id);
                row(ui, conversation, selected, running, now, &mut pending);
                ui.add_space(theme::SPACE_XS);
            }
        });

    if let Some(action) = pending {
        actions.push(action);
    }
}

/// Message d'état vide, adapté à l'onglet et à la recherche en cours.
fn empty_label(state: &AppState) -> String {
    let search = state.search.trim();
    match (state.showing_archived, search.is_empty()) {
        (false, true) => "Aucune conversation pour le moment. Créez-en une ci-dessus.".to_string(),
        (false, false) => format!("Aucune conversation ne correspond à « {search} »."),
        (true, true) => "Aucune conversation archivée.".to_string(),
        (true, false) => format!("Aucune conversation archivée ne correspond à « {search} »."),
    }
}

/// Une ligne de conversation : titre, date relative, aperçu et menu d'actions.
fn row(
    ui: &mut egui::Ui,
    conversation: &Conversation,
    selected: bool,
    running: bool,
    now: i64,
    pending: &mut Option<Action>,
) {
    let id = conversation.id;
    let archived = conversation.archived;
    let title = if conversation.title.trim().is_empty() {
        "Sans titre".to_string()
    } else {
        conversation.title.clone()
    };
    let fill = if selected {
        theme::ACCENT_SOFT
    } else {
        theme::SURFACE
    };

    let frame = egui::Frame::new()
        .fill(fill)
        .corner_radius(egui::CornerRadius::same(theme::RADIUS_CONTROL))
        .inner_margin(egui::Margin::symmetric(
            theme::SPACE_S as i8,
            theme::SPACE_S as i8,
        ))
        .show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.horizontal(|ui| {
                ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                    ui.menu_button("…", |ui| {
                        let archive_label = if archived { "Désarchiver" } else { "Archiver" };
                        if ui.button(archive_label).clicked() {
                            *pending = Some(Action::Archive {
                                id,
                                archived: !archived,
                            });
                            ui.close();
                        }
                        if ui
                            .button(
                                egui::RichText::new("Supprimer").color(theme::DANGER),
                            )
                            .clicked()
                        {
                            *pending = Some(Action::AskDelete(id));
                            ui.close();
                        }
                    })
                    .response
                    .on_hover_text("Actions de la conversation");

                    ui.label(theme::muted(format::relative_date(
                        &conversation.updated_at,
                        now,
                    )));
                    if running {
                        theme::badge(ui, "en cours", theme::SUCCESS);
                    }
                    ui.with_layout(
                        egui::Layout::left_to_right(egui::Align::Center),
                        |ui| {
                            ui.add(egui::Label::new(theme::item_title(title)).truncate());
                        },
                    );
                });
            });
            if let Some(preview) = conversation.last_message_preview.as_ref() {
                ui.add(egui::Label::new(theme::muted(preview)).truncate());
            }
        });

    let rect = frame.response.rect;
    if selected {
        // Fin trait d'accent à gauche, hors de la zone cliquable.
        let bar = egui::Rect::from_min_size(
            egui::pos2(rect.left() + 1.0, rect.top() + theme::SPACE_S),
            egui::vec2(3.0, rect.height() - 2.0 * theme::SPACE_S),
        );
        ui.painter()
            .rect_filled(bar, egui::CornerRadius::same(2), theme::ACCENT);
    }

    // Le clic couvre la ligne sauf la colonne du menu : ouvrir une conversation ne doit jamais
    // passer devant ses actions.
    let clickable = egui::Rect::from_min_max(
        rect.min,
        egui::pos2(rect.right() - ROW_MENU_WIDTH, rect.max.y),
    );
    let response = ui.interact(
        clickable,
        ui.id().with(("conversation", id)),
        egui::Sense::click(),
    );
    if response.clicked() {
        *pending = Some(Action::Open(id));
    }
    response.on_hover_cursor(egui::CursorIcon::PointingHand);
}

/// Pied du volet : quota réel et serveur configuré.
fn footer(state: &AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    ui.add_space(theme::SPACE_S);
    theme::hairline(ui);
    ui.horizontal(|ui| {
        let quota = match state.quota.as_ref() {
            Some(quota) => format::quota_label(quota),
            None => "Quota indisponible.".to_string(),
        };
        ui.add(egui::Label::new(theme::muted(quota)).truncate());
        ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
            if ui
                .add(egui::Button::new(theme::muted("Actualiser")).frame(false))
                .on_hover_text("Actualiser le quota")
                .clicked()
            {
                actions.push(Action::RefreshQuota);
            }
        });
    });
    let host = format::host_of(&state.server_url)
        .map(str::to_string)
        .unwrap_or_else(|| state.server_url.clone());
    ui.label(theme::muted(host));
}
