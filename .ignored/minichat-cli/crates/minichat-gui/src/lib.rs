//! Bibliothèque de l'interface graphique du minichat.
//!
//! Le binaire `minichat-gui` n'ajoute que le démarrage de la fenêtre : tout le reste (état, écrans,
//! formats et passerelle vers le cœur) vit ici, ce qui rend les écrans dessinables et les
//! transitions testables sans ouvrir de fenêtre.

pub mod app;
pub mod backend;
pub mod format;
pub mod markdown;
pub mod notify;
pub mod settings;
pub mod state;
pub mod theme;
pub mod tray;
pub mod ui;
