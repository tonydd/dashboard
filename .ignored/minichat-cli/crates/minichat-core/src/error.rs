use std::fmt;

/// Erreur du client minichat.
#[derive(Debug)]
pub enum Error {
    /// Erreur de transport (DNS, TLS, connexion interrompue).
    Transport(String),
    /// Réponse HTTP non 2xx. Le corps est conservé brut : le backend renvoie
    /// `{"error": "..."}` pour les erreurs applicatives.
    Status { code: u16, body: String },
    /// Corps JSON illisible.
    Json(serde_json::Error),
    /// Entrées/sorties locales (fichier de session, lecture du flux).
    Io(std::io::Error),
    /// Valeur refusée par le client avant tout appel réseau.
    Invalid(String),
    /// Le flux SSE s'est fermé sans trame terminale (`done`, `error` ou `stopped`) : le backend
    /// fait cela quand le message suivi a été supprimé, ou quand l'arrêt est demandé avant le
    /// démarrage du worker.
    IncompleteStream,
}

impl Error {
    pub fn status(code: u16, body: String) -> Self {
        Error::Status { code, body }
    }

    /// Message d'erreur applicatif renvoyé par le backend, si le corps est du JSON
    /// `{"error": "..."}`.
    pub fn server_message(&self) -> Option<&str> {
        match self {
            Error::Status { body, .. } => body
                .split_once("\"error\"")
                .and_then(|(_, rest)| rest.split_once('"'))
                .and_then(|(_, rest)| rest.split_once('"'))
                .map(|(message, _)| message),
            _ => None,
        }
    }
}

impl fmt::Display for Error {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Error::Transport(message) => write!(f, "erreur de transport : {message}"),
            Error::Status { code, body } => match self.server_message() {
                Some(message) if !message.is_empty() => {
                    write!(f, "HTTP {code} : {message}")
                }
                _ if body.trim().is_empty() => write!(f, "HTTP {code}"),
                _ => write!(f, "HTTP {code} : {}", body.trim()),
            },
            Error::Json(err) => write!(f, "réponse JSON invalide : {err}"),
            Error::Io(err) => write!(f, "erreur d'entrée/sortie : {err}"),
            Error::Invalid(message) => write!(f, "{message}"),
            Error::IncompleteStream => f.write_str(
                "flux interrompu sans trame terminale : génération perdue côté serveur",
            ),
        }
    }
}

impl std::error::Error for Error {
    fn source(&self) -> Option<&(dyn std::error::Error + 'static)> {
        match self {
            Error::Json(err) => Some(err),
            Error::Io(err) => Some(err),
            _ => None,
        }
    }
}

impl From<serde_json::Error> for Error {
    fn from(err: serde_json::Error) -> Self {
        Error::Json(err)
    }
}

impl From<std::io::Error> for Error {
    fn from(err: std::io::Error) -> Self {
        Error::Io(err)
    }
}

pub type Result<T> = std::result::Result<T, Error>;

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn exposes_server_error_message() {
        let err = Error::status(
            409,
            r#"{"error":"Une réponse est déjà en cours de génération."}"#.to_string(),
        );
        assert_eq!(
            Some("Une réponse est déjà en cours de génération."),
            err.server_message()
        );
        assert_eq!(
            "HTTP 409 : Une réponse est déjà en cours de génération.",
            err.to_string()
        );
    }

    #[test]
    fn falls_back_to_raw_body() {
        let err = Error::status(403, "<html>Forbidden</html>".to_string());
        assert_eq!(None, err.server_message());
        assert_eq!("HTTP 403 : <html>Forbidden</html>", err.to_string());
    }
}
