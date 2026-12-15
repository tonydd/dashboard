//! Panneau d'inspection de droite : sources prioritaires et état de la recherche.
//!
//! Remplace l'ancien volet repliable « Sources prioritaires » : la liste des moteurs,
//! l'ajout manuel et l'état de la recherche sont réunis ici.

use eframe::egui;
use crate::format;
use crate::state::{Action, AppState, InspectorTab};
use crate::theme;

/// Dessine le panneau d'inspection dans la colonne de droite.
pub fn draw(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    inspecteur(ui, state, actions, true);
}

/// Dessine le panneau dans une fenêtre flottante (lorsque la colonne est trop étroite).
pub fn draw_overlay(ctx: &egui::Context, state: &mut AppState, actions: &mut Vec<Action>) {
    let mut ouvert = true;
    egui::Window::new("Inspection")
        .id(egui::Id::new("inspecteur-superpose"))
        .open(&mut ouvert)
        .collapsible(false)
        .resizable(false)
        .anchor(egui::Align2::RIGHT_TOP, [-8.0, 8.0])
        .show(ctx, |ui| inspecteur(ui, state, actions, false));
    if !ouvert {
        actions.push(Action::ToggleInspector);
    }
}

/// Contenu commun du panneau d'inspection.
///
/// `entete` est faux dans la fenêtre superposée : elle porte déjà son propre titre et sa croix.
fn inspecteur(
    ui: &mut egui::Ui,
    state: &mut AppState,
    actions: &mut Vec<Action>,
    entete: bool,
) {
    ui.set_min_width(280.0);

    if entete {
        ui.horizontal(|ui| {
            ui.label(theme::title("Inspection"));
            ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                let fermer = egui::Button::new(egui::RichText::new("×").size(13.0)).frame(false);
                if ui.add(fermer).on_hover_text("Masquer le panneau").clicked() {
                    actions.push(Action::ToggleInspector);
                }
            });
        });

        ui.add_space(theme::SPACE_XS);
        theme::hairline(ui);
        ui.add_space(theme::SPACE_XS);
    }

    // Onglets Sources / Recherche.
    ui.horizontal(|ui| {
        if ui
            .selectable_label(state.inspector_tab == InspectorTab::Sources, "Sources")
            .clicked()
        {
            actions.push(Action::ShowInspector(InspectorTab::Sources));
        }
        if ui
            .selectable_label(state.inspector_tab == InspectorTab::Recherche, "Recherche")
            .clicked()
        {
            actions.push(Action::ShowInspector(InspectorTab::Recherche));
        }
    });

    ui.add_space(theme::SPACE_M);

    match state.inspector_tab {
        InspectorTab::Sources => section_sources(ui, state, actions),
        InspectorTab::Recherche => section_recherche(ui, state, actions),
    }
}

/// Section Sources : liste des sources prioritaires et ajout.
fn section_sources(ui: &mut egui::Ui, state: &mut AppState, actions: &mut Vec<Action>) {
    // Titre + compteur de sources.
    ui.horizontal(|ui| {
        ui.label(theme::section_label("Sources prioritaires"));
        ui.label(theme::muted(format!("{}/10", state.engines_draft.len())));
    });
    ui.add_space(theme::SPACE_XS);
    ui.label(theme::muted(
        "Domaines et moteurs interrogés en priorité pendant la recherche web.",
    ));

    // Liste des sources du brouillon (hauteur limitée pour ne pas manger le panneau).
    egui::ScrollArea::vertical()
        .id_salt("inspecteur-sources")
        .max_height(180.0)
        .auto_shrink([false, false])
        .show(ui, |ui| {
            if state.engines_draft.is_empty() {
                ui.label(theme::muted(
                    "Aucune source prioritaire. Ajoutez un domaine pour orienter la recherche web.",
                ));
            } else {
                for index in 0..state.engines_draft.len() {
                    let brut = state.engines_draft[index].clone();
                    let affiche = match format::host_of(&brut) {
                        Some(domaine) => domaine.to_string(),
                        None => brut.clone(),
                    };
                    ui.horizontal(|ui| {
                        ui.label(theme::item_title(&affiche));
                        ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                            let retirer =
                                egui::Button::new(egui::RichText::new("×").size(13.0)).frame(false);
                            if ui.add(retirer).on_hover_text("Retirer cette source").clicked() {
                                actions.push(Action::RemoveEngine(index));
                            }
                        });
                    });
                }
            }
        });

    ui.add_space(theme::SPACE_S);
    theme::hairline(ui);
    ui.add_space(theme::SPACE_S);

    // Ajout d'une source.
    ui.label(theme::section_label("Ajouter"));
    ui.add_space(theme::SPACE_XS);
    let mut valeur = state.engines_input.clone();
    let mut ajoute = false;
    ui.horizontal(|ui| {
        let reponse = ui.add(
            egui::TextEdit::singleline(&mut valeur)
                .desired_width(180.0)
                .hint_text("wikipedia.org"),
        );
        if reponse.lost_focus() && ui.input(|i| i.key_pressed(egui::Key::Enter)) {
            ajoute = true;
        }
        let ajouter = egui::Button::new("Ajouter");
        if ui.add(ajouter).clicked() {
            ajoute = true;
        }
    });
    if !valeur.is_empty() && ajoute {
        actions.push(Action::AddEngine(valeur.clone()));
        state.engines_input = String::new();
    } else {
        state.engines_input = valeur;
    }

    ui.add_space(theme::SPACE_M);

    // Enregistrement du brouillon.
    if state.engines_busy {
        ui.horizontal(|ui| {
            ui.add(egui::Spinner::new().size(14.0));
            ui.label(theme::muted("Enregistrement"));
        });
    } else if ui.button("Enregistrer").clicked() {
        actions.push(Action::SaveEngines);
    }
}

/// Section Recherche : mode de génération, état réel et quota.
fn section_recherche(ui: &mut egui::Ui, state: &mut AppState, actions: &mut Vec<Action>) {
    // Mode de génération.
    ui.label(theme::section_label("Mode de génération"));
    ui.add_space(theme::SPACE_XS);

    let mut selection = state.preset;
    egui::ComboBox::from_id_salt("inspecteur-mode")
        .selected_text(selection.label())
        .width(220.0)
        .show_ui(ui, |ui| {
            for preset in state.presets() {
                ui.selectable_value(&mut selection, *preset, preset.label());
            }
        });
    if selection != state.preset {
        actions.push(Action::Preset(selection));
    }
    ui.add_space(theme::SPACE_S);

    // Ligne d'information en lecture seule.
    let (mode, level) = state.preset.parts();
    ui.label(format!(
        "Moteur : {} · Profondeur : {}",
        format::mode_label(mode),
        format::level_label(level)
    ));

    ui.add_space(theme::SPACE_M);
    theme::hairline(ui);
    ui.add_space(theme::SPACE_S);

    // État réel, par ordre de priorité.
    ui.label(theme::section_label("État"));
    ui.add_space(theme::SPACE_XS);
    if let Some(erreur) = state.error.as_ref() {
        ui.label(
            egui::RichText::new(erreur.as_str())
                .color(theme::DANGER),
        );
    } else if let Some(flux) = state.streaming.as_ref().filter(|_| state.streaming_here()) {
            theme::badge(ui, flux.phase_label(), theme::ACCENT);
            ui.add_space(theme::SPACE_XS);
            ui.label(theme::muted(format::progress_label(
                flux.raw_progress,
                flux.eta_seconds,
                flux.elapsed_seconds(),
            )));
            if !flux.sources.is_empty() {
                ui.label(theme::muted(format!(
                    "{} source(s) consultée(s)",
                    flux.sources.len()
                )));
            }
            if let Some(attente) = flux.waiting.as_ref() {
                ui.add_space(theme::SPACE_XS);
                ui.label(egui::RichText::new(attente.as_str()).color(theme::WARNING));
            }
    } else if let Some(sources) = state.last_assistant_sources() {
        if !sources.is_empty() {
            ui.label(theme::muted(format!(
                "Dernière réponse · {} source(s) citée(s)",
                sources.len()
            )));
        } else {
            ui.label(theme::muted("Aucune recherche en cours."));
        }
    } else {
        ui.label(theme::muted("Aucune recherche en cours."));
    }

    ui.add_space(theme::SPACE_M);

    // Quota réel.
    ui.horizontal(|ui| {
        ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
            let actualiser = egui::Button::new(theme::muted("Actualiser")).frame(false);
            if ui
                .add(actualiser)
                .on_hover_text("Actualiser le quota")
                .clicked()
            {
                actions.push(Action::RefreshQuota);
            }
            let quota = match state.quota.as_ref() {
                Some(quota) => format::quota_label(quota),
                None => "Quota indisponible.".to_string(),
            };
            ui.add(egui::Label::new(theme::muted(quota)).truncate());
        });
    });
}
