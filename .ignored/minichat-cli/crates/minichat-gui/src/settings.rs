//! Préférences de l'interface, persistées à côté de la session du CLI.
//!
//! Le fichier ne contient **aucun secret** : l'URL du serveur, l'identifiant (comme la mémorisation
//! du nom d'utilisateur du formulaire web), le préréglage du composeur et le choix d'appareil de
//! confiance. Les cookies restent dans `session.json`, partagé avec le binaire `minichat`.

use std::path::PathBuf;

use minichat_core::{config, Preset};
use serde::{Deserialize, Serialize};

/// URL par défaut, identique à celle du CLI et de l'application Android.
pub const DEFAULT_SERVER_URL: &str = "https://dendrijver.duckdns.org";

/// Nom du fichier de préférences dans le répertoire de configuration.
const FILE_NAME: &str = "gui-settings.json";

#[derive(Debug, Clone, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Settings {
    #[serde(default = "default_server_url")]
    pub server_url: String,
    #[serde(default)]
    pub username: String,
    /// Préréglage choisi explicitement par l'opérateur : `None` laisse le mode par défaut du
    /// profil (`client.preferences()`) s'appliquer au démarrage. Un fichier existant avec une
    /// valeur donne `Some`, et ce choix garde la priorité.
    #[serde(default)]
    pub preset: Option<Preset>,
    #[serde(default = "default_trust_device")]
    pub trust_device: bool,
}

impl Default for Settings {
    fn default() -> Self {
        Self {
            server_url: default_server_url(),
            username: String::new(),
            preset: None,
            trust_device: true,
        }
    }
}

impl Settings {
    /// Lit les préférences ; un fichier absent ou illisible donne les valeurs par défaut.
    pub fn load() -> Self {
        let Ok(raw) = std::fs::read_to_string(path()) else {
            return Self::default();
        };
        serde_json::from_str(&raw).unwrap_or_default()
    }

    /// Enregistre les préférences, en créant le répertoire de configuration si besoin.
    pub fn save(&self) -> std::io::Result<()> {
        let path = path();
        if let Some(parent) = path.parent() {
            std::fs::create_dir_all(parent)?;
        }
        let body = serde_json::to_string_pretty(self)
            .map_err(|error| std::io::Error::new(std::io::ErrorKind::InvalidData, error))?;
        std::fs::write(path, body)
    }
}

/// Chemin du fichier de préférences, dans le répertoire de configuration du cœur.
pub fn path() -> PathBuf {
    config::dir().join(FILE_NAME)
}

fn default_server_url() -> String {
    DEFAULT_SERVER_URL.to_string()
}

fn default_trust_device() -> bool {
    true
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn valeurs_par_defaut_et_serde() {
        let settings: Settings = serde_json::from_str("{}").unwrap();
        assert_eq!(settings.server_url, DEFAULT_SERVER_URL);
        assert!(
            settings.preset.is_none(),
            "sans valeur, le preset du profil doit s'appliquer au démarrage"
        );
        assert!(settings.trust_device);

        // Compatibilité ascendante : un fichier existant avec une valeur donne Some
        // (Preset est sérialisé par nom de variante, comme avant).
        let ancien: Settings = serde_json::from_str(r#"{"preset":"Pro"}"#).unwrap();
        assert_eq!(ancien.preset, Some(Preset::Pro));

        let raw = serde_json::to_string(&Settings {
            preset: Some(Preset::Pro),
            username: "anthony".to_string(),
            ..Settings::default()
        })
        .unwrap();
        let round_trip: Settings = serde_json::from_str(&raw).unwrap();
        assert_eq!(round_trip.preset, Some(Preset::Pro));
        assert_eq!(round_trip.username, "anthony");
        assert!(raw.contains("\"serverUrl\""));
    }
}
