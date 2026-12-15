//! Éléments d'interface partagés : bandeau d'information, liste des sources, progression d'une
//! génération et confirmation de suppression.

use eframe::egui;
use minichat_core::Source;

use crate::format;
use crate::state::{Action, AppState, Streaming};
use crate::theme;

/// Bandeau supérieur : information éphémère et erreur applicative.
pub fn status_bar(ctx: &egui::Context, state: &AppState, actions: &mut Vec<Action>) {
    let has_error = state.error.is_some();
    let has_notice = state.notice.is_some();
    if !has_error && !has_notice && !state.busy {
        return;
    }
    let mut dismissed = false;
    egui::TopBottomPanel::top("minichat-status")
        .frame(
            egui::Frame::new()
                .fill(theme::SURFACE_SUBTLE)
                .inner_margin(egui::Margin::symmetric(theme::SPACE_M as i8, theme::SPACE_XS as i8)),
        )
        .show(ctx, |ui| {
            ui.horizontal_wrapped(|ui| {
                if state.busy {
                    ui.add(egui::Spinner::new().size(13.0));
                }
                if let Some(notice) = state.notice.as_ref() {
                    ui.label(theme::muted(&notice.text));
                }
                if let Some(error) = state.error.as_ref() {
                    ui.label(
                        egui::RichText::new(error)
                            .size(12.5)
                            .strong()
                            .color(theme::DANGER),
                    );
                    if ui
                        .small_button("Fermer")
                        .on_hover_text("Masquer ce message d'erreur")
                        .clicked()
                    {
                        dismissed = true;
                    }
                }
            });
        });
    if dismissed {
        actions.push(Action::DismissError);
    }
}

/// Boîte de confirmation de suppression, avec le titre de la conversation visée.
pub fn confirm_delete(ctx: &egui::Context, state: &mut AppState, actions: &mut Vec<Action>) {
    let Some(id) = state.confirm_delete else {
        return;
    };
    let title = state
        .conversation(id)
        .map(|conversation| conversation.title.clone())
        .unwrap_or_default();
    let title = if title.trim().is_empty() {
        "Sans titre".to_string()
    } else {
        title
    };
    let mut open = true;
    egui::Window::new("Supprimer la conversation ?")
        .collapsible(false)
        .resizable(false)
        .anchor(egui::Align2::CENTER_CENTER, [0.0, 0.0])
        .open(&mut open)
        .show(ctx, |ui| {
            ui.set_max_width(360.0);
            ui.label(format!(
                "« {title} » et tous ses messages seront supprimés définitivement. Cette action est irréversible."
            ));
            ui.add_space(theme::SPACE_M);
            ui.horizontal(|ui| {
                let delete = egui::Button::new(egui::RichText::new("Supprimer").color(theme::SURFACE).strong())
                    .fill(theme::DANGER)
                    .corner_radius(egui::CornerRadius::same(theme::RADIUS_CONTROL));
                if ui.add(delete).clicked() {
                    actions.push(Action::ConfirmDelete);
                }
                if ui.button("Annuler").clicked() {
                    actions.push(Action::DismissDialog);
                }
            });
        });
    if !open {
        actions.push(Action::DismissDialog);
    }
}

/// Sources d'une réponse : en-tête « Sources · N » repliable et une ligne par source.
///
/// Les entrées proviennent uniquement des données renvoyées par le serveur : ni le domaine, ni le
/// titre, ni le nombre ne sont calculés ailleurs.
pub fn source_list(ui: &mut egui::Ui, sources: &[Source]) {
    if sources.is_empty() {
        return;
    }
    let count = sources.len();
    let salt = sources
        .first()
        .map(|source| source.url.clone())
        .unwrap_or_default();
    egui::CollapsingHeader::new(
        egui::RichText::new(format!("Sources · {count}"))
            .size(12.5)
            .strong()
            .color(theme::TEXT_SECONDARY),
    )
    .id_salt(("sources", salt))
    .default_open(count <= 3)
    .show(ui, |ui| {
        for (index, source) in sources.iter().enumerate() {
            source_row(ui, index, source);
        }
    });
}

/// Une source : numéro, titre tronqué, domaine et action d'ouverture externe.
fn source_row(ui: &mut egui::Ui, index: usize, source: &Source) {
    ui.horizontal(|ui| {
        ui.spacing_mut().item_spacing.x = theme::SPACE_S;
        let number = source.id.unwrap_or(index as i64 + 1);
        ui.label(theme::muted(format!("{number}")));
        let title = if source.title.trim().is_empty() {
            source.url.clone()
        } else {
            source.title.clone()
        };
        let title_width = (ui.available_width() - 150.0).max(80.0);
        ui.allocate_ui_with_layout(
            egui::vec2(title_width, 18.0),
            egui::Layout::left_to_right(egui::Align::Center),
            |ui| {
                ui.add(
                    egui::Label::new(egui::RichText::new(title).size(13.0).color(theme::TEXT_PRIMARY))
                        .truncate(),
                );
            },
        );
        if let Some(host) = format::host_of(&source.url) {
            ui.label(theme::muted(host));
        }
        if source.url.is_empty() {
            return;
        }
        ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
            ui.hyperlink_to(egui::RichText::new("↗").size(13.0).color(theme::ACCENT), &source.url)
                .on_hover_text("Ouvrir la source dans le navigateur");
        });
    });
}

/// Barre de progression et message d'attente d'une génération (le suivi d'étape est désormais
/// porté par la ligne unique du fil, voir `Streaming::status_line`).
pub fn progress(ui: &mut egui::Ui, streaming: &Streaming) {
    let label = format::progress_label(
        streaming.raw_progress,
        streaming.eta_seconds,
        streaming.elapsed_seconds(),
    );
    ui.add_space(theme::SPACE_XS);
    ui.add(
        egui::ProgressBar::new(streaming.progress / 100.0)
            .desired_width(ui.available_width().min(theme::READING_WIDTH))
            .text(egui::RichText::new(label).size(12.0)),
    );

    if let Some(waiting) = streaming.waiting.as_ref() {
        ui.label(
            egui::RichText::new(waiting)
                .size(12.5)
                .color(theme::WARNING),
        );
    }
}

/// État vide centré, avec un titre et une explication actionnable.
pub fn empty_state(ui: &mut egui::Ui, title: &str, body: &str) {
    ui.add_space(theme::SPACE_XL);
    ui.vertical_centered(|ui| {
        ui.label(theme::title(title));
        ui.add_space(theme::SPACE_XS);
        ui.label(theme::muted(body));
    });
    ui.add_space(theme::SPACE_L);
}
