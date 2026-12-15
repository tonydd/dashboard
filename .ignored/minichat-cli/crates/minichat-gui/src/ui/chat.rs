//! Écran de conversation : en-tête, fil des messages, sources citées et composeur.
//!
//! La réponse est le contenu principal : elle occupe la largeur utile, avec une longueur de ligne
//! de lecture bornée. Les messages de l'opérateur sont alignés à droite dans une bulle teintée ;
//! les métadonnées (modèle, heure, statut) restent discrètes.

use eframe::egui;
use minichat_core::{Message, Mode, Source};

use crate::format;
use crate::markdown;
use crate::state::{Action, AppState, Streaming};
use crate::theme;
use crate::ui::common;

use std::collections::HashSet;

/// Dessine la conversation ouverte, ou son état vide.
pub fn draw(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    egui::TopBottomPanel::top("entete-conversation")
        .frame(
            egui::Frame::new()
                .fill(theme::SURFACE)
                .inner_margin(egui::Margin::symmetric(
                    theme::SPACE_L as i8,
                    theme::SPACE_M as i8,
                )),
        )
        .show_inside(ui, |ui| header(state, actions, ui));

    egui::TopBottomPanel::bottom("composeur")
        .frame(
            egui::Frame::new()
                .fill(theme::APP_BG)
                .inner_margin(egui::Margin::symmetric(
                    theme::SPACE_L as i8,
                    theme::SPACE_M as i8,
                )),
        )
        .show_inside(ui, |ui| composer(state, actions, ui));

    egui::CentralPanel::default()
        .frame(egui::Frame::new().fill(theme::SURFACE))
        .show_inside(ui, |ui| thread(state, actions, ui));
}

// ---------------------------------------------------------------------------
// En-tête
// ---------------------------------------------------------------------------

fn header(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    ui.horizontal(|ui| {
        ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
            inspector_toggle(state, actions, ui);
            conversation_actions(state, actions, ui);
            if !state.wide
                && ui
                    .button("<")
                    .on_hover_text("Revenir aux conversations")
                    .clicked()
            {
                actions.push(Action::Back);
            }
            ui.with_layout(egui::Layout::left_to_right(egui::Align::Center), |ui| {
                ui.spacing_mut().item_spacing.x = theme::SPACE_S;
                let title = egui::RichText::new(state.title_or_placeholder())
                    .size(20.0)
                    .strong()
                    .color(theme::TEXT_PRIMARY);
                ui.add(egui::Label::new(title).truncate());
                let (mode, _) = state.preset.parts();
                theme::badge(
                    ui,
                    format::mode_label(mode),
                    if mode == Mode::Local {
                        theme::SUCCESS
                    } else {
                        theme::ACCENT
                    },
                );
                mode_selector(state, actions, ui);
            });
        });
    });
}

/// Masque ou affiche le panneau d'inspection de droite.
fn inspector_toggle(state: &AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    let label = if state.inspector_open { "»" } else { "«" };
    let hint = if state.inspector_open {
        "Masquer l'inspection"
    } else {
        "Afficher l'inspection (sources et mode)"
    };
    if ui
        .add(egui::Button::new(label).frame(false))
        .on_hover_text(hint)
        .clicked()
    {
        actions.push(Action::ToggleInspector);
    }
}

/// Archivage et suppression, derrière un menu : le geste destructeur reste à deux clics.
fn conversation_actions(state: &AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    let Some(conversation) = state.selected_conversation() else {
        return;
    };
    let id = conversation.id;
    let archived = conversation.archived;
    let archive_label = if archived {
        "Désarchiver"
    } else {
        "Archiver"
    };
    if ui
        .button(archive_label)
        .on_hover_text(if archived {
            "Remettre la conversation dans la liste active"
        } else {
            "Ranger la conversation dans les archives"
        })
        .clicked()
    {
        actions.push(Action::Archive {
            id,
            archived: !archived,
        });
    }
    ui.menu_button("…", |ui| {
        if ui.button("Archiver / désarchiver").clicked() {
            actions.push(Action::Archive {
                id,
                archived: !archived,
            });
            ui.close();
        }
        if ui
            .button(egui::RichText::new("Supprimer la conversation").color(theme::DANGER))
            .clicked()
        {
            actions.push(Action::AskDelete(id));
            ui.close();
        }
    })
    .response
    .on_hover_text("Autres actions");
}

/// Sélecteur de mode du composeur : les trois préréglages réels, avec leur description.
fn mode_selector(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    let streaming = state.streaming_here();
    let selected = state.preset;
    let mut chosen = None;
    ui.add_enabled_ui(!streaming, |ui| {
        ui.menu_button(selected.label(), |ui| {
            for preset in state.presets() {
                if ui
                    .selectable_label(*preset == selected, preset.label())
                    .on_hover_text(preset.description())
                    .clicked()
                {
                    chosen = Some(*preset);
                    ui.close();
                }
            }
        })
        .response
        .on_hover_text(selected.description());
    });
    if let Some(preset) = chosen {
        actions.push(Action::Preset(preset));
    }
}

// ---------------------------------------------------------------------------
// Fil des messages
// ---------------------------------------------------------------------------

fn thread(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    if state.selected.is_none() {
        common::empty_state(
            ui,
            "Aucune conversation sélectionnée",
            "Choisissez une conversation dans le volet de gauche, ou lancez-en une nouvelle.",
        );
        ui.vertical_centered(|ui| {
            if ui.add(theme::primary_button("+ Nouvelle conversation")).clicked() {
                actions.push(Action::Create);
            }
        });
        return;
    }

    let empty = state.messages.is_empty() && state.streaming.is_none();
    let follow = state.follow_bottom;
    // Emprunts disjoint : l'ensemble de repli des sources d'un côté, les messages de l'autre.
    let sources_open = &mut state.sources_open;
    let output = egui::ScrollArea::vertical()
        .id_salt("messages")
        .auto_shrink([false, false])
        .stick_to_bottom(follow)
        .show(ui, |ui| {
            ui.add_space(theme::SPACE_L);
            if empty {
                common::empty_state(
                    ui,
                    "Posez votre première question",
                    "Une recherche web est effectuée, puis une réponse est synthétisée avec ses sources.",
                );
            }
            for message in &state.messages {
                message_item(ui, message, sources_open, actions);
            }
            if let Some(streaming) = state.streaming.as_ref() {
                streaming_item(ui, streaming, sources_open, actions);
            }
            ui.add_space(theme::SPACE_L);
        });

    // Le fil ne suit la fin du flux que si l'opérateur y était déjà : relire plus haut ne doit pas
    // provoquer de saut de défilement.
    let distance =
        output.content_size.y - output.state.offset.y - output.inner_rect.height();
    state.follow_bottom = distance <= 48.0;
}

fn message_item(
    ui: &mut egui::Ui,
    message: &Message,
    sources_open: &mut HashSet<i64>,
    actions: &mut Vec<Action>,
) {
    if message.role == "assistant" {
        assistant_item(ui, message, sources_open, actions);
    } else {
        user_item(ui, message, actions);
    }
    ui.add_space(theme::SPACE_L);
}

/// Action discrète « Copier » : même vocabulaire visuel que « Réessayer », retour par bandeau.
fn copy_button(ui: &mut egui::Ui, text: String, actions: &mut Vec<Action>) {
    if ui
        .add(
            egui::Button::new(
                egui::RichText::new("Copier")
                    .size(12.0)
                    .color(theme::TEXT_SECONDARY),
            )
            .frame(false),
        )
        .on_hover_text("Copier le texte du message")
        .clicked()
    {
        actions.push(Action::Copy(text));
    }
}

/// Message de l'opérateur : bulle teintée, alignée à droite, largeur bornée, copie discrète.
fn user_item(ui: &mut egui::Ui, message: &Message, actions: &mut Vec<Action>) {
    ui.with_layout(egui::Layout::right_to_left(egui::Align::TOP), |ui| {
        let max_width = theme::USER_BUBBLE_WIDTH.min(ui.available_width() * 0.78);
        egui::Frame::new()
            .fill(theme::ACCENT_SOFT)
            .corner_radius(egui::CornerRadius::same(theme::RADIUS_SURFACE))
            .inner_margin(egui::Margin::symmetric(
                theme::SPACE_M as i8,
                theme::SPACE_S as i8,
            ))
            .show(ui, |ui| {
                ui.set_max_width(max_width);
                ui.label(
                    egui::RichText::new(&message.content)
                        .size(15.0)
                        .color(theme::TEXT_PRIMARY),
                );
            });
        copy_button(ui, message.content.clone(), actions);
    });
}

/// Réponse assistée : pleine largeur utile, markdown, sources repliées et actions de reprise.
fn assistant_item(
    ui: &mut egui::Ui,
    message: &Message,
    sources_open: &mut HashSet<i64>,
    actions: &mut Vec<Action>,
) {
    ui.horizontal(|ui| {
        ui.vertical(|ui| {
            ui.set_max_width(theme::READING_WIDTH.min(ui.available_width()));
            meta_line(ui, message, actions);
            ui.add_space(theme::SPACE_XS);
            if !message.content.is_empty() {
                let blocks = markdown::parse(&message.content);
                markdown::render(ui, &blocks);
            }
            if let Some(sources) = message.sources.as_ref() {
                ui.add_space(theme::SPACE_S);
                sources_section(ui, message.id, sources, sources_open);
            }
            if let Some(error) = message.error.as_ref() {
                ui.add_space(theme::SPACE_XS);
                ui.label(
                    egui::RichText::new(format!("Erreur : {error}"))
                        .size(12.5)
                        .color(theme::DANGER),
                );
            }
            if message.status == "error" && message.id != 0 {
                ui.add_space(theme::SPACE_S);
                if ui.button("Réessayer").clicked() {
                    actions.push(Action::Retry(message.id));
                }
            }
        });
    });
}

/// Libellé cliquable du payload envoyé au middleware, s'il est renseigné.
fn payload_label(ui: &mut egui::Ui, message: &Message, actions: &mut Vec<Action>) {
    let Some(payload) = message.payload.as_ref() else {
        return;
    };
    if payload.is_null() {
        return;
    }
    // Plusieurs appels au middleware = un tableau JSON : le compte est affiché.
    let label = match payload {
        serde_json::Value::Array(items) if items.len() > 1 => {
            format!("payload ({})", items.len())
        }
        _ => "payload".to_string(),
    };
    if ui
        .link(egui::RichText::new(label).size(12.5))
        .on_hover_text("Voir le JSON envoyé au middleware")
        .clicked()
    {
        if let Ok(json) = serde_json::to_string_pretty(payload) {
            actions.push(Action::ShowPayload(json));
        }
    }
}

/// Métadonnées discrètes : identité, moteur, heure, payload et copie du message.
fn meta_line(ui: &mut egui::Ui, message: &Message, actions: &mut Vec<Action>) {
    ui.horizontal(|ui| {
        ui.spacing_mut().item_spacing.x = theme::SPACE_S;
        ui.label(
            egui::RichText::new("Minichat")
                .size(12.5)
                .strong()
                .color(theme::TEXT_SECONDARY),
        );
        if let Ok(mode) = message.mode.parse::<Mode>() {
            ui.label(theme::muted(format::mode_label(mode)));
        }
        let stamp = format::time_of_day(&message.created_at);
        if !stamp.is_empty() {
            ui.label(theme::muted(stamp));
        }
        let status = message.status_label();
        if !status.is_empty() && status != "terminé" {
            let color = if message.status == "error" {
                theme::DANGER
            } else {
                theme::WARNING
            };
            ui.label(egui::RichText::new(status).size(12.5).color(color));
        }
        payload_label(ui, message, actions);
        copy_button(ui, message.content.clone(), actions);
    });
}

/// Sources repliées par défaut : une ligne cliquable « Sources (n) ▸/▾ » par message,
/// l'état de dépliage étant mémorisé par identifiant de message dans `AppState.sources_open`.
fn sources_section(
    ui: &mut egui::Ui,
    key: i64,
    sources: &[Source],
    sources_open: &mut HashSet<i64>,
) {
    if sources.is_empty() {
        return;
    }
    let open = sources_open.contains(&key);
    let chevron = if open { "▾" } else { "▸" };
    if ui
        .add(
            egui::Button::new(
                egui::RichText::new(format!("Sources ({}) {chevron}", sources.len()))
                    .size(12.5)
                    .strong()
                    .color(theme::TEXT_SECONDARY),
            )
            .frame(false),
        )
        .on_hover_text(if open {
            "Replier les sources"
        } else {
            "Déplier les sources"
        })
        .clicked()
    {
        if open {
            sources_open.remove(&key);
        } else {
            sources_open.insert(key);
        }
    }
    if open {
        common::source_list(ui, sources);
    }
}

/// Génération en cours : suivi monoligne, texte déjà reçu et sources repliées.
fn streaming_item(
    ui: &mut egui::Ui,
    streaming: &Streaming,
    sources_open: &mut HashSet<i64>,
    actions: &mut Vec<Action>,
) {
    ui.horizontal(|ui| {
        ui.vertical(|ui| {
            ui.set_max_width(theme::READING_WIDTH.min(ui.available_width()));
            // Message d'information du serveur (niveau lent) : ligne discrète, persistante tant
            // que la bulle de génération est affichée — même cycle de vie que cette bulle.
            if let Some(notice) = streaming.notice.as_ref() {
                if !notice.is_empty() {
                    ui.add(
                        egui::Label::new(
                            egui::RichText::new(notice.as_str())
                                .size(12.0)
                                .italics()
                                .color(theme::TEXT_SECONDARY),
                        )
                        .truncate(),
                    );
                    ui.add_space(theme::SPACE_XS);
                }
            }
            ui.horizontal(|ui| {
                ui.spacing_mut().item_spacing.x = theme::SPACE_S;
                ui.add(egui::Spinner::new().size(12.0));
                // Une seule ligne dynamique : étape courante et progression combinées.
                ui.add(
                    egui::Label::new(
                        egui::RichText::new(streaming.status_line())
                            .size(12.5)
                            .strong()
                            .color(theme::TEXT_SECONDARY),
                    )
                    .truncate(),
                );
                ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                    if ui
                        .button("Arrêter")
                        .on_hover_text("Interrompre la génération en cours")
                        .clicked()
                    {
                        actions.push(Action::Stop);
                    }
                });
            });
            common::progress(ui, streaming);
            if !streaming.text.is_empty() {
                ui.add_space(theme::SPACE_S);
                let blocks = markdown::parse(&streaming.text);
                markdown::render(ui, &blocks);
                ui.add_space(theme::SPACE_XS);
                copy_button(ui, streaming.text.clone(), actions);
            }
            if !streaming.sources.is_empty() {
                ui.add_space(theme::SPACE_S);
                // Clé négative : la bulle en cours n'a pas encore d'identifiant de message.
                sources_section(
                    ui,
                    -(streaming.generation as i64),
                    &streaming.sources,
                    sources_open,
                );
            }
        });
    });
}

// ---------------------------------------------------------------------------
// Composeur
// ---------------------------------------------------------------------------

fn composer(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    if state.selected.is_none() {
        return;
    }

    similar_panel(state, actions, ui);

    let streaming = state.streaming_here();
    let mut submitted = false;
    egui::Frame::new()
        .fill(theme::SURFACE)
        .stroke(egui::Stroke::new(1.0_f32, theme::BORDER))
        .corner_radius(egui::CornerRadius::same(theme::RADIUS_SURFACE))
        .inner_margin(egui::Margin::symmetric(
            theme::SPACE_M as i8,
            theme::SPACE_S as i8,
        ))
        .show(ui, |ui| {
            let send_shortcut = ui.input(|input| {
                input.key_pressed(egui::Key::Enter)
                    && !input.modifiers.shift
                    && !input.modifiers.ctrl
                    && !input.modifiers.command
            });
            let editor = ui.add_enabled(
                !streaming,
                egui::TextEdit::multiline(&mut state.draft)
                    .desired_rows(2)
                    .desired_width(f32::INFINITY)
                    .frame(false)
                    .hint_text("Posez une question ou lancez une recherche…"),
            );

            ui.add_space(theme::SPACE_XS);
            ui.horizontal(|ui| {
                ui.spacing_mut().item_spacing.x = theme::SPACE_S;
                mode_selector(state, actions, ui);
                let used = state.draft.chars().count();
                // Le compteur n'apparaît qu'à l'approche de la limite réellement appliquée.
                if used * 10 >= format::MAX_MESSAGE * 9 {
                    ui.label(theme::muted(format::counter_label(&state.draft)));
                }
                ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                    if streaming {
                        if ui
                            .button("Arrêter")
                            .on_hover_text("Interrompre la génération en cours")
                            .clicked()
                        {
                            actions.push(Action::Stop);
                        }
                    } else {
                        let ready = format::validate_draft(&state.draft).is_ok();
                        let button = theme::primary_button("Envoyer");
                        if ui
                            .add_enabled(ready, button)
                            .on_hover_text("Envoyer le message (Entrée)")
                            .clicked()
                        {
                            submitted = true;
                        }
                    }
                });
            });

            if send_shortcut && editor.has_focus() && !streaming {
                // `TextEdit` a déjà inséré le saut de ligne : on le retire avant l'envoi.
                while state.draft.ends_with('\n') {
                    state.draft.pop();
                }
                submitted = true;
            }
        });

    ui.add_space(theme::SPACE_XS);
    ui.horizontal_wrapped(|ui| {
        ui.spacing_mut().item_spacing.x = theme::SPACE_M;
        ui.label(theme::muted(state.preset.description()));
        ui.label(theme::muted(
            "Les réponses peuvent contenir des erreurs — sources affichées après la réponse.",
        ));
    });

    if submitted {
        actions.push(Action::Send);
    }
}

/// Conversations similaires proposées pendant la saisie, comme le minichat web.
fn similar_panel(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    if state.similar.is_empty() {
        return;
    }
    ui.add_space(theme::SPACE_S);
    theme::card().show(ui, |ui| {
        ui.horizontal(|ui| {
            ui.label(
                egui::RichText::new("Conversations similaires — peut-être déjà répondues :")
                    .size(12.5)
                    .strong(),
            );
            ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                if ui.small_button("Masquer").clicked() {
                    actions.push(Action::DismissSimilar);
                }
            });
        });
        let mut opened: Option<i64> = None;
        for similar in &state.similar {
            let label = format!(
                "{} · {} · {}",
                similar.title,
                format::score_label(similar.score),
                format::relative_date(&similar.updated_at, format::now_epoch_secs())
            );
            if ui.link(egui::RichText::new(label).size(13.0)).clicked() {
                opened = Some(similar.id);
            }
        }
        if let Some(id) = opened {
            actions.push(Action::Open(id));
        }
    });
}
