use std::path::{Path, PathBuf};

use serde::{Deserialize, Serialize};

use crate::cookies::CookieJar;
use crate::error::{Error, Result};

/// Session persistée : URL de base du tableau de bord et cookies d'authentification.
///
/// Le backend n'émet pas de jeton porteur : l'identité est portée par le cookie de session PHP et,
/// si l'appareil est marqué de confiance, par le cookie `dashboard_trusted_device` (10 ans), ce qui
/// évite de ressaisir le mot de passe à chaque invocation.
#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Session {
    pub base_url: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub username: Option<String>,
    #[serde(default)]
    pub cookies: CookieJar,
}

impl Session {
    pub fn new(base_url: impl Into<String>) -> Self {
        Self {
            base_url: base_url.into(),
            username: None,
            cookies: CookieJar::default(),
        }
    }
}

/// Répertoire de configuration : `MINICHAT_CONFIG_DIR`, sinon `XDG_CONFIG_HOME/minichat`, sinon
/// `~/.config/minichat`.
pub fn dir() -> PathBuf {
    if let Some(explicit) = std::env::var_os("MINICHAT_CONFIG_DIR") {
        return PathBuf::from(explicit);
    }
    if let Some(xdg) = std::env::var_os("XDG_CONFIG_HOME") {
        return PathBuf::from(xdg).join("minichat");
    }
    if let Some(home) = std::env::var_os("HOME") {
        return PathBuf::from(home).join(".config").join("minichat");
    }
    PathBuf::from(".minichat")
}

pub fn path() -> PathBuf {
    dir().join("session.json")
}

/// Charge la session enregistrée ; `Ok(None)` si le fichier n'existe pas.
pub fn load() -> Result<Option<Session>> {
    match std::fs::read_to_string(path()) {
        Ok(contents) => Ok(Some(serde_json::from_str(&contents)?)),
        Err(err) if err.kind() == std::io::ErrorKind::NotFound => Ok(None),
        Err(err) => Err(Error::Io(err)),
    }
}

/// Écrit la session avec des permissions restreintes (0600 sous Unix).
pub fn save(session: &Session) -> Result<PathBuf> {
    let directory = dir();
    std::fs::create_dir_all(&directory)?;
    let path = directory.join("session.json");
    let contents = serde_json::to_string_pretty(session)?;
    std::fs::write(&path, contents)?;
    restrict_permissions(&path)?;
    Ok(path)
}

/// Supprime le fichier de session s'il existe.
pub fn clear() -> Result<()> {
    match std::fs::remove_file(path()) {
        Ok(()) => Ok(()),
        Err(err) if err.kind() == std::io::ErrorKind::NotFound => Ok(()),
        Err(err) => Err(Error::Io(err)),
    }
}

#[cfg(unix)]
fn restrict_permissions(path: &Path) -> Result<()> {
    use std::os::unix::fs::PermissionsExt;

    let mut permissions = std::fs::metadata(path)?.permissions();
    permissions.set_mode(0o600);
    std::fs::set_permissions(path, permissions)?;
    Ok(())
}

#[cfg(not(unix))]
fn restrict_permissions(_path: &Path) -> Result<()> {
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn session_round_trips_through_json() {
        let mut session = Session::new("https://dashboard.example");
        session.username = Some("anthony".to_string());
        session.cookies.store("PHPSESSID=abc123; Path=/");

        let encoded = serde_json::to_string(&session).unwrap();
        let decoded: Session = serde_json::from_str(&encoded).unwrap();

        assert_eq!("https://dashboard.example", decoded.base_url);
        assert_eq!(Some("anthony"), decoded.username.as_deref());
        assert_eq!(
            Some("PHPSESSID=abc123"),
            decoded.cookies.header_value().as_deref()
        );
    }

    #[test]
    fn config_dir_honours_override() {
        // Le test ne touche au disque : il vérifie seulement la précédence de la variable.
        std::env::set_var("MINICHAT_CONFIG_DIR", "/tmp/minichat-test");
        assert_eq!(PathBuf::from("/tmp/minichat-test"), dir());
        std::env::remove_var("MINICHAT_CONFIG_DIR");
    }

}
