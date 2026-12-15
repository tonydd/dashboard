//! Notifications du système de bureau et drapeaux partagés entre les fils.
//!
//! Une génération peut durer plusieurs minutes : quand la fenêtre est cachée (fermeture vers le
//! plateau), le fil de flux SSE lève une notification du système pour prévenir de la fin. Le clic
//! sur la notification rouvre la fenêtre. Aucun service de poussée n'intervient : l'application
//! elle-même possède la notification.
//!
//! Sur les cibles autres que Linux, les fonctions se réduisent à des opérations neutres : pas de
//! notification, mais l'application continue de tourner en tâche de fond.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::OnceLock;

use eframe::egui;

/// Vrai quand la fenêtre principale est cachée (fermeture vers le plateau) : les notifications
/// ne sont levées que dans ce cas, pour ne pas déranger un opérateur déjà devant la fenêtre.
pub static WINDOW_HIDDEN: AtomicBool = AtomicBool::new(false);

/// Vrai quand l'opérateur a demandé la sortie réelle (élément « Quitter » du plateau) : la
/// fermeture suivante de la fenêtre doit alors réellement terminer le processus.
pub static QUIT_REQUESTED: AtomicBool = AtomicBool::new(false);

/// Contexte egui du fil principal, mémorisé au démarrage pour que les fils de fond (plateau,
/// notification) puissent rouvrir la fenêtre.
static MAIN_CTX: OnceLock<egui::Context> = OnceLock::new();

/// Mémorise le contexte egui du fil principal (appelé une seule fois au démarrage).
pub fn remember_main_context(ctx: &egui::Context) {
    let _ = MAIN_CTX.set(ctx.clone());
}

/// Demande la sortie réelle de l'application (élément « Quitter » du plateau) : la prochaine
/// fermeture de fenêtre n'est plus annulée et le processus se termine, génération en cours ou non.
pub fn request_quit(ctx: &egui::Context) {
    QUIT_REQUESTED.store(true, Ordering::Relaxed);
    WINDOW_HIDDEN.store(false, Ordering::Relaxed);
    ctx.send_viewport_cmd(egui::ViewportCommand::Close);
}

/// Rouvre la fenêtre principale, recentrée et au premier plan.
pub fn reveal_window(ctx: &egui::Context) {
    WINDOW_HIDDEN.store(false, Ordering::Relaxed);
    ctx.send_viewport_cmd(egui::ViewportCommand::Visible(true));
    ctx.send_viewport_cmd(egui::ViewportCommand::Focus);
}

/// Lève une notification quand une génération atteint son état final pendant que la fenêtre est
/// cachée. Ne fait rien si la fenêtre est visible ou si la plateforme ne notifie pas. Le clic sur
/// la notification rouvre la fenêtre quand la plateforme le permet.
pub fn generation_done(success: bool, detail: &str) {
    if !WINDOW_HIDDEN.load(Ordering::Relaxed) {
        return;
    }
    platform_notify(success, detail);
}

#[cfg(target_os = "linux")]
fn platform_notify(success: bool, detail: &str) {
    let summary = if success {
        "Minichat — réponse prête"
    } else {
        "Minichat — génération en erreur"
    };
    // Le fil de notification est dédié : `wait_for_action` bloque jusqu'à l'expiration ou au clic,
    // et ne doit jamais retarder le fil de flux. Un échec de D-Bus est silencieux : la réponse
    // reste consultable dans la fenêtre au retour.
    let body = detail.to_string();
    std::thread::Builder::new()
        .name("minichat-gui-notify".to_string())
        .spawn(move || {
            let handle = notify_rust::Notification::new()
                .appname("Minichat")
                .summary(summary)
                .body(&body)
                .action("open", "Ouvrir")
                .show();
            if let Ok(handle) = handle {
                handle.wait_for_action(|action| {
                    if action == "open" {
                        if let Some(ctx) = MAIN_CTX.get() {
                            reveal_window(ctx);
                        }
                    }
                });
            }
        })
        .ok();
}

#[cfg(not(target_os = "linux"))]
fn platform_notify(_success: bool, _detail: &str) {}
