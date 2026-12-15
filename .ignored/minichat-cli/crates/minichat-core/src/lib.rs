//! Client du minichat du tableau de bord.
//!
//! Le backend (projet `dashboard`) expose une API REST sous `/api/chat` protégée par une session
//! PHP : l'authentification se fait par `POST /api/login`, puis le cookie de session (et
//! éventuellement le cookie d'appareil de confiance) est renvoyé tel quel à chaque requête.
//! Les réponses de génération sont diffusées en SSE.
//!
//! Cette crate ne fait aucune hypothèse sur la cible : elle compile pour un binaire desktop comme
//! pour une bibliothèque embarquée dans une application Android (voir `docs/ANDROID.md`).

pub mod client;
pub mod config;
pub mod cookies;
pub mod error;
pub mod ffi;
/// Pont JNI vers l'application Android ; compilé seulement avec la caractéristique `jni`.
#[cfg(feature = "jni")]
pub mod jni_bridge;
pub mod models;
pub mod sse;

pub use client::{
    is_push_installation, Client, Control, CONNECT_TIMEOUT, REQUEST_TIMEOUT, STREAM_IDLE_TIMEOUT,
};
pub use config::Session;
pub use cookies::CookieJar;
pub use error::{Error, Result};
pub use models::{
    normalise_engines, ChatPreferences, Conversation, ConversationDetail, ConversationList, Level,
    LoginResponse, Message, MessageRequest, Mode, Preset, PriorityEngines, Quota, SendAck,
    SessionResponse, SimilarConversation, SimilarConversationList, SimilarRequest, Source,
};
pub use sse::{SseDecoder, StreamEvent};
