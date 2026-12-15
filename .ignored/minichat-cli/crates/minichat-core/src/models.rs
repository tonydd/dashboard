use std::fmt;
use std::str::FromStr;

use serde::{Deserialize, Serialize};

use crate::error::{Error, Result};

/// Réponse de `POST /api/login`.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct LoginResponse {
    #[serde(default)]
    pub authenticated: bool,
    /// Vrai si le serveur a posé le cookie d'appareil de confiance.
    #[serde(rename = "trustedDevice", default)]
    pub trusted_device: bool,
}

/// Réponse de `GET /api/session`.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct SessionResponse {
    #[serde(default)]
    pub authenticated: bool,
    /// Jeton CSRF (id `api`), exigé seulement par `POST /api/logout`.
    #[serde(rename = "csrfToken", default)]
    pub csrf_token: String,
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct Conversation {
    pub id: i64,
    #[serde(default)]
    pub title: String,
    #[serde(default)]
    pub archived: bool,
    #[serde(rename = "createdAt", default)]
    pub created_at: String,
    #[serde(rename = "updatedAt", default)]
    pub updated_at: String,
    /// Aperçu du dernier message, présent uniquement dans la liste (120 caractères max.).
    #[serde(rename = "lastMessagePreview", default)]
    pub last_message_preview: Option<String>,
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct ConversationList {
    #[serde(default)]
    pub conversations: Vec<Conversation>,
}

/// Conversation avec ses messages, réponse de `GET /api/chat/conversations/{id}`.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct ConversationDetail {
    #[serde(flatten)]
    pub conversation: Conversation,
    #[serde(default)]
    pub messages: Vec<Message>,
}

#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq)]
pub struct Source {
    #[serde(default)]
    pub id: Option<i64>,
    #[serde(default)]
    pub title: String,
    #[serde(default)]
    pub url: String,
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct Message {
    pub id: i64,
    /// `user` ou `assistant`.
    #[serde(default)]
    pub role: String,
    #[serde(default)]
    pub content: String,
    #[serde(default)]
    pub mode: String,
    #[serde(default)]
    pub level: String,
    /// `pending`, `running`, `waiting`, `done`, `error` ou `stopped`.
    #[serde(default)]
    pub status: String,
    #[serde(default)]
    pub error: Option<String>,
    #[serde(default)]
    pub sources: Option<Vec<Source>>,
    /// Corps JSON envoyés au middleware LLM pendant la génération, exposé par le backend (nul si
    /// absent).
    #[serde(default)]
    pub payload: Option<serde_json::Value>,
    #[serde(rename = "createdAt", default)]
    pub created_at: String,
}

/// Moteur d'exécution demandé pour une génération.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Mode {
    Local,
    Pro,
}

impl Default for Mode {
    fn default() -> Self {
        Mode::Local
    }
}

impl Mode {
    pub fn as_str(self) -> &'static str {
        match self {
            Mode::Local => "local",
            Mode::Pro => "pro",
        }
    }
}

impl fmt::Display for Mode {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.as_str())
    }
}

impl FromStr for Mode {
    type Err = Error;

    fn from_str(value: &str) -> std::result::Result<Self, Self::Err> {
        match value.trim().to_ascii_lowercase().as_str() {
            "local" => Ok(Mode::Local),
            "pro" => Ok(Mode::Pro),
            other => Err(Error::Invalid(format!(
                "mode inconnu « {other} » : attendu « local » ou « pro »"
            ))),
        }
    }
}

/// Profondeur de recherche demandée pour une génération.
///
/// Le tableau de bord a fusionné ses trois niveaux locaux (`standard`, `deep`, `research`) en un
/// seul niveau `local` (priorité vie privée, plus lent). La valeur filaire envoyée est désormais
/// `local` ; le serveur accepte encore les anciennes valeurs comme alias. Les variantes
/// `Standard`, `Deep` et `Research` sont conservées pour la compatibilité (JNI, CLI), mais la
/// désérialisation JSON les ramène à [`Level::Local`] comme le fait le serveur.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum Level {
    Local,
    Assistant,
    /// Valeur historique : plus produite par les préréglages ni la désérialisation, conservée
    /// pour que les usages existants (JNI, tests) continuent de compiler.
    Standard,
    Deep,
    Research,
}

impl Default for Level {
    fn default() -> Self {
        Level::Local
    }
}

impl Level {
    pub fn as_str(self) -> &'static str {
        match self {
            Level::Local => "local",
            Level::Standard => "standard",
            Level::Deep => "deep",
            Level::Research => "research",
            Level::Assistant => "assistant",
        }
    }
}

impl<'de> Deserialize<'de> for Level {
    fn deserialize<D: serde::Deserializer<'de>>(deserializer: D) -> std::result::Result<Self, D::Error> {
        let value = String::deserialize(deserializer)?;
        // Comme le serveur : les anciens niveaux locaux sont des alias de `local`.
        match value.trim().to_ascii_lowercase().as_str() {
            "local" | "standard" | "deep" | "research" => Ok(Level::Local),
            "assistant" => Ok(Level::Assistant),
            other => Err(serde::de::Error::custom(format!(
                "niveau inconnu « {other} » : attendu « local » ou « assistant »"
            ))),
        }
    }
}

impl fmt::Display for Level {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.as_str())
    }
}

impl FromStr for Level {
    type Err = Error;

    fn from_str(value: &str) -> std::result::Result<Self, Self::Err> {
        // Contrat étendu (CLI et JNI) : les anciens noms restent acceptés.
        match value.trim().to_ascii_lowercase().as_str() {
            "local" | "standard" | "deep" | "research" => Ok(Level::Local),
            "assistant" => Ok(Level::Assistant),
            other => Err(Error::Invalid(format!(
                "niveau inconnu « {other} » : attendu « local » ou « assistant »"
            ))),
        }
    }
}

/// Corps de `POST /api/chat/conversations/{id}/messages`.
#[derive(Debug, Clone, Serialize)]
pub struct MessageRequest {
    pub content: String,
    pub mode: Mode,
    pub level: Level,
}

impl MessageRequest {
    pub fn new(content: impl Into<String>) -> Self {
        Self {
            content: content.into(),
            mode: Mode::default(),
            level: Level::default(),
        }
    }
}

/// Accusé de réception de `POST .../messages` (sans flux).
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct SendAck {
    #[serde(rename = "messageId")]
    pub message_id: i64,
    #[serde(default)]
    pub status: String,
}

/// Réponse de `GET /api/chat/quota`.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct Quota {
    #[serde(default)]
    pub mode: String,
    #[serde(default)]
    pub requests: i64,
    #[serde(rename = "inputTokens", default)]
    pub input_tokens: i64,
    #[serde(rename = "outputTokens", default)]
    pub output_tokens: i64,
    #[serde(rename = "updatedAt", default)]
    pub updated_at: Option<String>,
}

/// Réponse de `GET|PUT /api/chat/priority-engines`.
#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq, Default)]
pub struct PriorityEngines {
    #[serde(default)]
    pub engines: Vec<String>,
}

/// Préférences du profil utilisateur, réponse de `GET /api/chat/preferences`. Le `default_mode`
/// (`local:standard`, `local:deep`, `local:research`, `local:assistant` ou `pro`) est toujours une
/// valeur exploitable : le backend replie sur `local:standard` quand rien n'est configuré.
#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq, Default)]
pub struct ChatPreferences {
    #[serde(rename = "defaultMode", default)]
    pub default_mode: String,
    /// Vrai si le profil a explicitement choisi un mode.
    #[serde(default)]
    pub configured: bool,
    #[serde(default)]
    pub modes: Vec<String>,
    /// Libellés d'affichage par identifiant de mode (ex. `local:deep` → `Réflexion`).
    #[serde(default)]
    pub labels: std::collections::BTreeMap<String, String>,
}

/// Conversation proche d'un brouillon (`POST /api/chat/similar-conversations`).
#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq)]
pub struct SimilarConversation {
    pub id: i64,
    #[serde(default)]
    pub title: String,
    #[serde(rename = "updatedAt", default)]
    pub updated_at: String,
    /// Nombre de mots significatifs partagés ; jamais un pourcentage.
    #[serde(default)]
    pub score: i64,
}

#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq, Default)]
pub struct SimilarConversationList {
    #[serde(default)]
    pub conversations: Vec<SimilarConversation>,
}

/// Corps de `POST /api/chat/similar-conversations`.
#[derive(Debug, Clone, Serialize)]
pub struct SimilarRequest {
    pub content: String,
    #[serde(rename = "excludeConversationId", skip_serializing_if = "Option::is_none")]
    pub exclude_conversation_id: Option<i64>,
}

/// Nombre maximal de moteurs prioritaires accepté par le serveur.
const MAX_ENGINES: usize = 10;

/// Normalise une liste de moteurs comme le serveur : minuscules, `trim`, doublons supprimés
/// (première occurrence conservée), ordre préservé. Erreur si plus de 10 entrées ou si une entrée
/// n'est pas un nom de moteur / domaine de 2 à 60 caractères (`[a-z0-9_.-]`).
pub fn normalise_engines(engines: &[String]) -> Result<Vec<String>> {
    if engines.len() > MAX_ENGINES {
        return Err(Error::Invalid(format!(
            "champ « engines » requis (tableau de {MAX_ENGINES} entrées max)."
        )));
    }
    let mut clean: Vec<String> = Vec::with_capacity(engines.len());
    for engine in engines {
        let engine = engine.trim().to_ascii_lowercase();
        if !is_valid_engine(&engine) {
            return Err(Error::Invalid(
                "entrée invalide (nom de moteur ou domaine, 2 à 60 caractères).".to_string(),
            ));
        }
        if !clean.contains(&engine) {
            clean.push(engine);
        }
    }
    Ok(clean)
}

/// Vrai pour un nom de moteur SearXNG ou un domaine accepté par le serveur.
fn is_valid_engine(engine: &str) -> bool {
    (2..=60).contains(&engine.len())
        && engine
            .chars()
            .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || matches!(c, '_' | '.' | '-'))
}

/// Préréglage de génération du composeur (équivalent des 3 cases du minichat web : le niveau
/// local fusionné, l'assistant et le mode Pro). La désérialisation accepte encore les anciens
/// noms (`recherche`, `reflexion`, `investigation` et les couples `local:…`), ramenés à
/// [`Preset::Local`] comme le fait le serveur.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum Preset {
    Local,
    Assistant,
    Pro,
}

impl<'de> Deserialize<'de> for Preset {
    fn deserialize<D: serde::Deserializer<'de>>(deserializer: D) -> std::result::Result<Self, D::Error> {
        let value = String::deserialize(deserializer)?;
        Preset::from_str(&value).map_err(serde::de::Error::custom)
    }
}

impl Default for Preset {
    fn default() -> Self {
        Preset::Local
    }
}

impl Preset {
    pub fn as_str(self) -> &'static str {
        match self {
            Preset::Local => "local",
            Preset::Assistant => "assistant",
            Preset::Pro => "pro",
        }
    }

    pub fn label(self) -> &'static str {
        match self {
            Preset::Local => "Local",
            Preset::Assistant => "Assistant",
            Preset::Pro => "Pro",
        }
    }

    pub fn description(self) -> &'static str {
        match self {
            Preset::Local => "Priorité vie privée · plus lent",
            Preset::Assistant => "Données réelles de la maison · peut créer des alertes",
            Preset::Pro => "Mistral · payant",
        }
    }

    pub fn parts(self) -> (Mode, Level) {
        match self {
            Preset::Local => (Mode::Local, Level::Local),
            Preset::Assistant => (Mode::Local, Level::Assistant),
            Preset::Pro => (Mode::Pro, Level::Standard),
        }
    }

    pub fn from_parts(mode: Mode, level: Level) -> Self {
        match mode {
            Mode::Pro => Preset::Pro,
            Mode::Local => match level {
                Level::Assistant => Preset::Assistant,
                Level::Local | Level::Standard | Level::Deep | Level::Research => Preset::Local,
            },
        }
    }
}

impl fmt::Display for Preset {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.as_str())
    }
}

impl FromStr for Preset {
    type Err = Error;

    fn from_str(value: &str) -> std::result::Result<Self, Self::Err> {
        // Accepte aussi les anciens préréglages et couples `mode:niveau` du composeur web.
        match value.trim().to_ascii_lowercase().as_str() {
            "local" | "recherche" | "reflexion" | "investigation" | "local:standard"
            | "local:deep" | "local:research" => Ok(Preset::Local),
            "assistant" | "local:assistant" => Ok(Preset::Assistant),
            "pro" => Ok(Preset::Pro),
            other => Err(Error::Invalid(format!(
                "préréglage inconnu « {other} » : attendu « local », « assistant » ou « pro »"
            ))),
        }
    }
}

impl Message {
    /// Vrai pour `pending`, `running` ou `waiting` : la génération n'est pas terminée.
    pub fn is_generation_active(&self) -> bool {
        matches!(self.status.as_str(), "pending" | "running" | "waiting")
    }

    /// Vrai pour `done`, `error` ou `stopped`.
    pub fn is_terminal(&self) -> bool {
        matches!(self.status.as_str(), "done" | "error" | "stopped")
    }

    /// Libellé français du statut.
    pub fn status_label(&self) -> &'static str {
        match self.status.as_str() {
            "pending" => "en attente…",
            "running" => "génération en cours…",
            "waiting" => "modèle indisponible, en attente…",
            "error" => "erreur",
            "stopped" => "arrêtée",
            "done" => "terminé",
            _ => "",
        }
    }

    /// Libellé français du statut, ou le statut brut s'il est inconnu.
    pub fn status_label_or(&self) -> &str {
        match self.status_label() {
            "" => &self.status,
            label => label,
        }
    }
}

impl ConversationDetail {
    /// Dernier message assistant encore en cours, s'il y en a un (cas où il faut se ré-attacher
    /// au flux SSE ou basculer en interrogation périodique).
    pub fn running_assistant(&self) -> Option<&Message> {
        self.messages
            .iter()
            .rev()
            .find(|m| m.role == "assistant" && m.is_generation_active())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_conversation_list() {
        let json = r#"{"conversations":[{"id":7,"title":"Courses","archived":false,
            "createdAt":"2026-12-08T14:32:07+01:00","updatedAt":"2026-12-08T14:35:11+01:00",
            "lastMessagePreview":"Le paragraphe 3 annonce un délai."}]}"#;
        let list: ConversationList = serde_json::from_str(json).unwrap();
        assert_eq!(1, list.conversations.len());
        let conversation = &list.conversations[0];
        assert_eq!(7, conversation.id);
        assert_eq!("Courses", conversation.title);
        assert!(!conversation.archived);
        assert_eq!(
            Some("Le paragraphe 3 annonce un délai."),
            conversation.last_message_preview.as_deref()
        );
    }

    #[test]
    fn parses_conversation_detail_with_messages() {
        let json = r#"{"id":7,"title":"Courses","archived":true,
            "createdAt":"2026-12-08T14:32:07+01:00","updatedAt":"2026-12-08T14:35:11+01:00",
            "messages":[{"id":1,"role":"user","content":"Bonjour","mode":"local",
            "level":"standard","status":"done","createdAt":"2026-12-08T14:32:08+01:00"},
            {"id":2,"role":"assistant","content":"Salut","mode":"local","level":"deep",
            "status":"done","sources":[{"id":3,"title":"Doc","url":"https://example.test"}],
            "createdAt":"2026-12-08T14:32:09+01:00"}]}"#;
        let detail: ConversationDetail = serde_json::from_str(json).unwrap();
        assert_eq!(7, detail.conversation.id);
        assert!(detail.conversation.archived);
        assert_eq!(2, detail.messages.len());
        assert_eq!("assistant", detail.messages[1].role);
        let sources = detail.messages[1].sources.as_ref().unwrap();
        assert_eq!("https://example.test", sources[0].url);
    }

    #[test]
    fn mode_and_level_round_trip() {
        assert_eq!(Mode::Pro, "pro".parse().unwrap());
        assert_eq!(Level::Local, "local".parse().unwrap());
        // Valeurs historiques du tableau de bord, alias du niveau local fusionné.
        assert_eq!(Level::Local, "standard".parse().unwrap());
        assert_eq!(Level::Local, "deep".parse().unwrap());
        assert_eq!(Level::Local, "research".parse().unwrap());
        assert!("turbo".parse::<Mode>().is_err());
        assert!("exhaustif".parse::<Level>().is_err());
    }

    #[test]
    fn serializes_message_request_as_backend_expects() {
        let request = MessageRequest {
            content: "Bonjour".to_string(),
            mode: Mode::Pro,
            level: Level::Research,
        };
        assert_eq!(
            r#"{"content":"Bonjour","mode":"pro","level":"research"}"#,
            serde_json::to_string(&request).unwrap()
        );
    }

    #[test]
    fn serializes_merged_local_level() {
        let request = MessageRequest {
            content: "Bonjour".to_string(),
            mode: Mode::Local,
            level: Level::Local,
        };
        assert_eq!(
            r#"{"content":"Bonjour","mode":"local","level":"local"}"#,
            serde_json::to_string(&request).unwrap()
        );
    }

    #[test]
    fn serialises_similar_request_without_null_exclude() {
        let request = SimilarRequest {
            content: "Bonjour".to_string(),
            exclude_conversation_id: None,
        };
        assert_eq!(
            r#"{"content":"Bonjour"}"#,
            serde_json::to_string(&request).unwrap()
        );
        let request = SimilarRequest {
            content: "Bonjour".to_string(),
            exclude_conversation_id: Some(7),
        };
        assert_eq!(
            r#"{"content":"Bonjour","excludeConversationId":7}"#,
            serde_json::to_string(&request).unwrap()
        );
    }

    #[test]
    fn normalises_engines_like_the_server() {
        let engines = vec![
            "  Wikipedia.Org ".to_string(),
            "qwant".to_string(),
            "wikipedia.org".to_string(),
        ];
        assert_eq!(
            vec!["wikipedia.org".to_string(), "qwant".to_string()],
            normalise_engines(&engines).unwrap()
        );
        assert!(normalise_engines(&["a".to_string()]).is_err());
        assert!(normalise_engines(&["mauvais nom !".to_string()]).is_err());
        let too_many: Vec<String> = (0..11).map(|i| format!("moteur-{i}")).collect();
        assert!(normalise_engines(&too_many).is_err());
    }

    #[test]
    fn preset_round_trip() {
        assert_eq!(Preset::Local, Preset::from_parts(Mode::Local, Level::Local));
        assert_eq!(Preset::Assistant, Preset::from_parts(Mode::Local, Level::Assistant));
        assert_eq!(Preset::Pro, Preset::from_parts(Mode::Pro, Level::Local));
        for preset in [Preset::Local, Preset::Assistant, Preset::Pro] {
            let (mode, level) = preset.parts();
            assert_eq!(preset, Preset::from_parts(mode, level));
            assert_eq!(preset, preset.as_str().parse().unwrap());
        }
        assert_eq!(Preset::default(), Preset::Local);
        assert!("turbo".parse::<Preset>().is_err());
        assert_eq!("Assistant", Preset::Assistant.label());
        assert_eq!(
            "Mistral · payant",
            Preset::Pro.description()
        );
    }

    #[test]
    fn parses_preset_with_legacy_names() {
        // Anciens préréglages du composeur web, ramenés au niveau local fusionné.
        assert_eq!(Preset::Local, "recherche".parse().unwrap());
        assert_eq!(Preset::Local, "investigation".parse().unwrap());
        assert_eq!(Preset::Local, "local:research".parse().unwrap());
        assert!(Preset::Local == serde_json::from_str::<Preset>("\"Recherche\"").unwrap());
        assert!(Preset::Local == serde_json::from_str::<Preset>("\"local:deep\"").unwrap());
    }

    #[test]
    fn message_status_labels() {
        let message = |status: &str| Message {
            id: 1,
            role: "assistant".to_string(),
            content: String::new(),
            mode: String::new(),
            level: String::new(),
            status: status.to_string(),
            error: None,
            sources: None,
            payload: None,
            created_at: String::new(),
        };
        assert!(message("running").is_generation_active());
        assert!(!message("running").is_terminal());
        assert_eq!("génération en cours…", message("running").status_label());
        assert_eq!("en attente…", message("pending").status_label());
        assert_eq!(
            "modèle indisponible, en attente…",
            message("waiting").status_label()
        );
        assert_eq!("erreur", message("error").status_label());
        assert_eq!("arrêtée", message("stopped").status_label());
        assert_eq!("terminé", message("done").status_label());
        assert!(message("done").is_terminal());
        assert_eq!("bizarre", message("bizarre").status_label_or());
    }
}
