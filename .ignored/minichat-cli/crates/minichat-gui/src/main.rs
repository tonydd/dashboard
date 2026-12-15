//! `minichat-gui` — interface graphique de bureau du minichat du tableau de bord.
//!
//! Le binaire s'appuie sur le même cœur que le CLI (`minichat-core`), sans FFI : la seule addition
//! est une couche d'affichage egui et un fil de travail qui absorbe les appels bloquants du cœur.
//! La session est celle du CLI (`session.json`, partagée), et les préférences d'affichage vivent
//! dans `gui-settings.json`, à côté.

// Pas de fenêtre de console sous Windows : l'application est une fenêtre graphique.
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

use eframe::egui;
use minichat_gui::app::GuiApp;

fn main() -> eframe::Result {
    let options = eframe::NativeOptions {
        viewport: egui::ViewportBuilder::default()
            .with_title("Minichat")
            .with_app_id("minichat-gui")
            .with_inner_size([1120.0, 780.0])
            .with_min_inner_size([420.0, 520.0]),
        ..Default::default()
    };

    eframe::run_native(
        "Minichat",
        options,
        Box::new(|cc| {
            // Les jetons du thème clair sont appliqués par l'application elle-même, une fois par
            // contexte (voir `theme::apply`).
            Ok(Box::new(GuiApp::new(cc)))
        }),
    )
}
