//! Plateau système (zone de notification) : un menu « Ouvrir » et « Quitter ».
//!
//! Implémentation en Rust pur via `ksni` (protocole StatusNotifierItem sur D-Bus, sans
//! dépendance C ni pkg-config). La construction peut échouer (Wayland sans StatusNotifier,
//! environnement sans plateau) : dans ce cas [`init`] rend une erreur et l'application continue
//! normalement, sans plateau. L'activation (clic gauche) rouvre la fenêtre, le menu propose
//! « Ouvrir Minichat » et « Quitter ».

use eframe::egui;

#[cfg(target_os = "linux")]
use std::sync::OnceLock;

#[cfg(target_os = "linux")]
static TRAY: OnceLock<ksni::blocking::Handle<MinichatTray>> = OnceLock::new();

/// Élément de plateau : la fenêtre egui est rouverte par activation du clic ou du menu.
#[cfg(target_os = "linux")]
struct MinichatTray {
    ctx: egui::Context,
}

#[cfg(target_os = "linux")]
impl ksni::Tray for MinichatTray {
    fn id(&self) -> String {
        "minichat-gui".into()
    }

    fn icon_name(&self) -> String {
        "minichat".into()
    }

    fn title(&self) -> String {
        "Minichat".into()
    }

    fn tool_tip(&self) -> ksni::ToolTip {
        ksni::ToolTip {
            title: "Minichat".into(),
            description: "Chat IA du tableau de bord".into(),
            ..Default::default()
        }
    }

    /// Activation du plateau (clic gauche habituel) : rouvre la fenêtre cachée.
    fn activate(&mut self, _x: i32, _y: i32) {
        super::notify::reveal_window(&self.ctx);
    }

    fn menu(&self) -> Vec<ksni::MenuItem<Self>> {
        use ksni::menu::*;
        vec![
            StandardItem {
                label: "Ouvrir Minichat".into(),
                activate: Box::new(|tray: &mut Self| super::notify::reveal_window(&tray.ctx)),
                ..Default::default()
            }
            .into(),
            MenuItem::Separator,
            StandardItem {
                label: "Quitter".into(),
                activate: Box::new(|tray: &mut Self| super::notify::request_quit(&tray.ctx)),
                ..Default::default()
            }
            .into(),
        ]
    }
}

/// Construit l'icône du plateau et lance son service en tâche de fond. Échoue sans bloquer
/// l'application si le bureau ne fournit pas de plateau (voir `docs/DESKTOP.md`,
/// « Limites connues »).
#[cfg(target_os = "linux")]
pub fn init(ctx: &egui::Context) -> Result<(), String> {
    use ksni::blocking::TrayMethods;
    let tray = MinichatTray {
        ctx: ctx.clone(),
    };
    // Le service tourne dans son propre fil (API bloquante de ksni) ; la poignée est conservée
    // pour toute la durée de la session : sa disparition couperait l'élément de plateau.
    let handle = tray.spawn().map_err(|error| error.to_string())?;
    let _ = TRAY.set(handle);
    Ok(())
}

/// Plateforme sans plateau pris en charge : aucune erreur, l'application tourne quand même en
/// tâche de fond et la notification de fin de génération reste active.
#[cfg(not(target_os = "linux"))]
pub fn init(_ctx: &egui::Context) -> Result<(), String> {
    Ok(())
}
