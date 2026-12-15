//! Écran de connexion : URL du serveur, identifiant, mot de passe, appareil de confiance.

use eframe::egui;

use crate::state::{Action, AppState};

/// Dessine le formulaire de connexion du minichat web, avec le champ « URL du serveur » du client
/// de bureau.
pub fn draw(state: &mut AppState, actions: &mut Vec<Action>, ui: &mut egui::Ui) {
    ui.add_space(12.0);
    ui.vertical_centered(|ui| {
        ui.heading("Minichat");
        ui.label(
            egui::RichText::new("Connectez-vous à votre serveur de chat.")
                .color(ui.visuals().weak_text_color()),
        );
    });
    ui.add_space(16.0);

    let width = ui.available_width().min(420.0);
    ui.vertical_centered(|ui| {
        ui.allocate_ui(egui::vec2(width, 0.0), |ui| {
            ui.label("URL du serveur");
            ui.add(
                egui::TextEdit::singleline(&mut state.server_url)
                    .desired_width(f32::INFINITY)
                    .hint_text("https://mon-serveur.exemple"),
            );
            ui.add_space(8.0);

            ui.label("Identifiant");
            ui.add(
                egui::TextEdit::singleline(&mut state.username)
                    .desired_width(f32::INFINITY)
                    .hint_text("tablet"),
            );
            ui.add_space(8.0);

            ui.label("Mot de passe");
            let password = ui.add(
                egui::TextEdit::singleline(&mut state.password)
                    .desired_width(f32::INFINITY)
                    .password(true),
            );
            let submit = password.lost_focus() && ui.input(|input| input.key_pressed(egui::Key::Enter));

            ui.add_space(8.0);
            ui.checkbox(&mut state.trust_device, "Faire confiance à cet appareil");
            ui.label(
                egui::RichText::new(
                    "Un appareil de confiance reste connecté sans mot de passe pendant 10 ans.",
                )
                .small()
                .color(ui.visuals().weak_text_color()),
            );
            if state.trust_device {
                ui.add_space(4.0);
                ui.label("Nom de l’appareil");
                ui.add(
                    egui::TextEdit::singleline(&mut state.device_name)
                        .desired_width(f32::INFINITY)
                        .hint_text("bureau"),
                );
            }

            ui.add_space(12.0);
            let busy = state.busy;
            if ui
                .add_enabled(!busy, egui::Button::new("Se connecter"))
                .clicked()
                || (submit && !busy)
            {
                actions.push(Action::Login);
            }
            if busy {
                ui.add_space(6.0);
                ui.horizontal(|ui| {
                    ui.add(egui::Spinner::new().size(14.0));
                    ui.label("Connexion…");
                });
            }
            if let Some(error) = state.error.as_ref() {
                ui.add_space(8.0);
                ui.label(
                    egui::RichText::new(error)
                        .color(ui.visuals().error_fg_color)
                        .strong(),
                );
            }
            if !state.ready {
                ui.add_space(8.0);
                ui.horizontal(|ui| {
                    ui.add(egui::Spinner::new().size(12.0));
                    ui.label(
                        egui::RichText::new("Vérification de la session enregistrée…")
                            .small()
                            .color(ui.visuals().weak_text_color()),
                    );
                });
            }
        });
    });
}
