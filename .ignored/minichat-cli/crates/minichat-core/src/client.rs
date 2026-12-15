use std::io::{BufRead, BufReader};
use std::time::Duration;

use serde::de::DeserializeOwned;
use serde::Serialize;

use crate::cookies::CookieJar;
use crate::error::{Error, Result};
use crate::models::{
    normalise_engines, ChatPreferences, Conversation, ConversationDetail, ConversationList,
    LoginResponse, MessageRequest, PriorityEngines, Quota, SimilarConversation,
    SimilarConversationList, SimilarRequest, SessionResponse, SendAck,
};
use crate::sse::{SseDecoder, StreamEvent};

/// Délai maximal d'établissement de la connexion TCP/TLS.
pub const CONNECT_TIMEOUT: Duration = Duration::from_secs(10);
/// Délai maximal d'une requête REST classique.
pub const REQUEST_TIMEOUT: Duration = Duration::from_secs(30);
/// Inactivité tolérée sur un flux SSE. Le serveur envoie un `: keep-alive` toutes les 5 s ; au-delà
/// de ce délai, la génération est considérée comme perdue (cas du stop demandé avant démarrage du
/// worker, où aucune trame terminale n'est émise).
pub const STREAM_IDLE_TIMEOUT: Duration = Duration::from_secs(120);

/// Client de l'API du tableau de bord.
pub struct Client {
    base_url: String,
    agent: ureq::Agent,
    stream_agent: ureq::Agent,
    pub jar: CookieJar,
    /// Identité d'installation poussée, envoyée en `X-Push-Installation` sur les envois de message.
    push_installation: Option<String>,
}

impl Client {
    pub fn new(base_url: impl Into<String>) -> Self {
        Self::with_jar(base_url, CookieJar::default())
    }

    pub fn with_jar(base_url: impl Into<String>, jar: CookieJar) -> Self {
        let base_url = base_url.into().trim_end_matches('/').to_string();
        let agent = ureq::AgentBuilder::new()
            .timeout_connect(CONNECT_TIMEOUT)
            .timeout(REQUEST_TIMEOUT)
            .build();
        let stream_agent = ureq::AgentBuilder::new()
            .timeout_connect(CONNECT_TIMEOUT)
            .timeout_read(STREAM_IDLE_TIMEOUT)
            .build();
        Self {
            base_url,
            agent,
            stream_agent,
            jar,
            push_installation: None,
        }
    }

    pub fn base_url(&self) -> &str {
        &self.base_url
    }

    /// En-tête `X-Push-Installation` appliqué aux envois (`messages`, `messages/stream`, `retry`).
    pub fn push_installation(&self) -> Option<&str> {
        self.push_installation.as_deref()
    }

    /// Enregistre l'identité d'installation poussée. `None` la retire. Une valeur invalide (autre
    /// chose que 64 hexadécimaux minuscules) est refusée par `Error::Invalid`.
    pub fn set_push_installation(&mut self, value: Option<&str>) -> Result<()> {
        match value {
            Some(value) if is_push_installation(value) => {
                self.push_installation = Some(value.to_string());
            }
            Some(value) => {
                return Err(Error::Invalid(format!(
                    "identifiant d'installation invalide « {value} » : 64 hexadécimaux minuscules attendus"
                )))
            }
            None => self.push_installation = None,
        }
        Ok(())
    }

    // --- Authentification -------------------------------------------------------------------

    /// `POST /api/login`. Un corps `{"authenticated": true}` signifie que le serveur a accepté les
    /// identifiants et posé le cookie de session.
    pub fn login(
        &mut self,
        username: &str,
        password: &str,
        trust_device: bool,
        device_name: Option<&str>,
    ) -> Result<LoginResponse> {
        #[derive(Serialize)]
        struct Body<'a> {
            username: &'a str,
            password: &'a str,
            #[serde(rename = "trustDevice")]
            trust_device: bool,
            #[serde(rename = "deviceName", skip_serializing_if = "Option::is_none")]
            device_name: Option<&'a str>,
        }

        let body = Body {
            username,
            password,
            trust_device,
            device_name,
        };
        self.send_json("POST", "/api/login", &body, &[])
    }

    /// `GET /api/session` : ne renvoie jamais 401, seulement `authenticated: false`.
    pub fn session(&mut self) -> Result<SessionResponse> {
        self.get_json("/api/session")
    }

    /// `POST /api/logout` : exige le jeton CSRF de `GET /api/session`.
    pub fn logout(&mut self) -> Result<()> {
        let csrf_token = self.session()?.csrf_token;
        self.request(
            false,
            "POST",
            "/api/logout",
            None,
            "application/json",
            &[("X-CSRF-Token".to_string(), csrf_token)],
        )?;
        self.jar.clear();
        Ok(())
    }

    // --- Conversations ----------------------------------------------------------------------

    /// `GET /api/chat/conversations`.
    pub fn conversations(&mut self, archived: bool) -> Result<Vec<Conversation>> {
        let path = if archived {
            "/api/chat/conversations?archived=1"
        } else {
            "/api/chat/conversations"
        };
        let list: ConversationList = self.get_json(path)?;
        Ok(list.conversations)
    }

    /// `POST /api/chat/conversations`.
    pub fn create_conversation(&mut self, title: Option<&str>) -> Result<Conversation> {
        #[derive(Serialize)]
        struct Body<'a> {
            #[serde(skip_serializing_if = "Option::is_none")]
            title: Option<&'a str>,
        }
        self.send_json("POST", "/api/chat/conversations", &Body { title }, &[])
    }

    /// `GET /api/chat/conversations/{id}`.
    pub fn conversation(&mut self, id: i64) -> Result<ConversationDetail> {
        self.get_json(&format!("/api/chat/conversations/{id}"))
    }

    /// `PATCH /api/chat/conversations/{id}/archive`.
    pub fn archive(&mut self, id: i64, archived: bool) -> Result<Conversation> {
        #[derive(Serialize)]
        struct Body {
            archived: bool,
        }
        self.send_json(
            "PATCH",
            &format!("/api/chat/conversations/{id}/archive"),
            &Body { archived },
            &[],
        )
    }

    /// `DELETE /api/chat/conversations/{id}` : 409 si une génération est en cours.
    pub fn delete_conversation(&mut self, id: i64) -> Result<()> {
        self.request(
            false,
            "DELETE",
            &format!("/api/chat/conversations/{id}"),
            None,
            "application/json",
            &[],
        )?;
        Ok(())
    }

    /// `GET /api/chat/quota`.
    pub fn quota(&mut self) -> Result<Quota> {
        self.get_json("/api/chat/quota")
    }

    /// `GET /api/chat/preferences` : mode Minichat par défaut du profil utilisateur.
    pub fn preferences(&mut self) -> Result<ChatPreferences> {
        self.get_json("/api/chat/preferences")
    }

    // --- Messages ---------------------------------------------------------------------------

    /// `POST /api/chat/conversations/{id}/messages` (sans flux) : 202 et le message assistant à
    /// suivre via le flux ou `GET` de la conversation.
    pub fn send_message(&mut self, id: i64, request: &MessageRequest) -> Result<SendAck> {
        let headers = self.push_headers();
        self.send_json(
            "POST",
            &format!("/api/chat/conversations/{id}/messages"),
            request,
            &headers,
        )
    }

    /// `POST /api/chat/conversations/{id}/messages/stream` : génération suivie en SSE.
    pub fn send_message_stream(
        &mut self,
        id: i64,
        request: &MessageRequest,
        handler: &mut dyn FnMut(&StreamEvent),
    ) -> Result<()> {
        self.send_message_stream_controlled(id, request, &mut |event| {
            handler(event);
            Control::Continue
        })
    }

    /// Variante de [`Client::send_message_stream`] où le gestionnaire peut interrompre la lecture :
    /// l'application Android s'en sert quand l'écran qui écoutait le flux a été fermé.
    pub fn send_message_stream_controlled(
        &mut self,
        id: i64,
        request: &MessageRequest,
        handler: &mut dyn FnMut(&StreamEvent) -> Control,
    ) -> Result<()> {
        let body = serde_json::to_string(request)?;
        let headers = self.push_headers();
        self.stream(
            "POST",
            &format!("/api/chat/conversations/{id}/messages/stream"),
            Some(body),
            &headers,
            handler,
        )
    }

    /// `POST /api/chat/conversations/{id}/messages/{message_id}/retry`.
    pub fn retry_message_stream(
        &mut self,
        id: i64,
        message_id: i64,
        handler: &mut dyn FnMut(&StreamEvent),
    ) -> Result<()> {
        self.retry_message_stream_controlled(id, message_id, &mut |event| {
            handler(event);
            Control::Continue
        })
    }

    /// Variante contrôlable de [`Client::retry_message_stream`].
    pub fn retry_message_stream_controlled(
        &mut self,
        id: i64,
        message_id: i64,
        handler: &mut dyn FnMut(&StreamEvent) -> Control,
    ) -> Result<()> {
        let headers = self.push_headers();
        self.stream(
            "POST",
            &format!("/api/chat/conversations/{id}/messages/{message_id}/retry"),
            None,
            &headers,
            handler,
        )
    }

    /// `POST /api/chat/conversations/{id}/messages/{message_id}/stop`.
    pub fn stop_message(&mut self, id: i64, message_id: i64) -> Result<()> {
        self.request(
            false,
            "POST",
            &format!("/api/chat/conversations/{id}/messages/{message_id}/stop"),
            None,
            "application/json",
            &[],
        )?;
        Ok(())
    }

    /// `GET /api/chat/conversations/{id}/messages/{message_id}/stream` : ré-attachement à une
    /// génération déjà lancée (rejeu depuis le curseur 0 puis direct). Ne déclenche rien.
    pub fn attach_message_stream(
        &mut self,
        id: i64,
        message_id: i64,
        handler: &mut dyn FnMut(&StreamEvent),
    ) -> Result<()> {
        self.attach_message_stream_controlled(id, message_id, &mut |event| {
            handler(event);
            Control::Continue
        })
    }

    /// Variante contrôlable de [`Client::attach_message_stream`].
    pub fn attach_message_stream_controlled(
        &mut self,
        id: i64,
        message_id: i64,
        handler: &mut dyn FnMut(&StreamEvent) -> Control,
    ) -> Result<()> {
        self.stream(
            "GET",
            &format!("/api/chat/conversations/{id}/messages/{message_id}/stream"),
            None,
            &[],
            handler,
        )
    }

    // --- Préférences et suggestions ---------------------------------------------------------

    /// `GET /api/chat/priority-engines`.
    pub fn priority_engines(&mut self) -> Result<PriorityEngines> {
        self.get_json("/api/chat/priority-engines")
    }

    /// `PUT /api/chat/priority-engines` (liste normalisée avant envoi, 10 entrées max.).
    pub fn set_priority_engines(&mut self, engines: &[String]) -> Result<PriorityEngines> {
        let body = PriorityEngines {
            engines: normalise_engines(engines)?,
        };
        self.send_json("PUT", "/api/chat/priority-engines", &body, &[])
    }

    /// `POST /api/chat/similar-conversations`.
    pub fn similar_conversations(
        &mut self,
        request: &SimilarRequest,
    ) -> Result<Vec<SimilarConversation>> {
        let list: SimilarConversationList = self.send_json(
            "POST",
            "/api/chat/similar-conversations",
            request,
            &[],
        )?;
        Ok(list.conversations)
    }

    // --- Transport --------------------------------------------------------------------------

    fn url(&self, path: &str) -> String {
        format!("{}{}", self.base_url, path)
    }

    fn get_json<T: DeserializeOwned>(&mut self, path: &str) -> Result<T> {
        let response = self.request(false, "GET", path, None, "application/json", &[])?;
        decode(response)
    }

    fn send_json<B: Serialize, T: DeserializeOwned>(
        &mut self,
        verb: &str,
        path: &str,
        body: &B,
        headers: &[(String, String)],
    ) -> Result<T> {
        let body = serde_json::to_string(body)?;
        let response = self.request(false, verb, path, Some(body), "application/json", headers)?;
        decode(response)
    }

    /// Paire d'en-tête d'identité d'installation push, uniquement pour les envois de message.
    fn push_headers(&self) -> Vec<(String, String)> {
        self.push_installation
            .iter()
            .map(|value| ("X-Push-Installation".to_string(), value.clone()))
            .collect()
    }

    /// Exécute une requête et renvoie la réponse 2xx, en enregistrant les cookies reçus.
    fn request(
        &mut self,
        streaming: bool,
        verb: &str,
        path: &str,
        body: Option<String>,
        accept: &str,
        headers: &[(String, String)],
    ) -> Result<ureq::Response> {
        let url = self.url(path);
        let cookie = self.jar.header_value();
        let exchange = {
            let agent = if streaming {
                &self.stream_agent
            } else {
                &self.agent
            };
            perform(
                agent,
                &url,
                cookie.as_deref(),
                verb,
                body.as_deref(),
                accept,
                headers,
            )
        };

        match exchange {
            Exchange::Ok(response) => {
                self.jar.absorb(&response);
                Ok(response)
            }
            // Une réponse en erreur peut porter un `Set-Cookie` : c'est ainsi qu'un appareil de
            // confiance révoqué est signalé (`Set-Cookie: …=; Max-Age=0`). Les cookies sont donc
            // absorbés avant de transformer le statut en erreur.
            Exchange::Status(code, response) => {
                self.jar.absorb(&response);
                Err(Error::status(
                    code,
                    response.into_string().unwrap_or_default(),
                ))
            }
            Exchange::Failed(message) => Err(Error::Transport(message)),
        }
    }

    /// Ouvre un flux SSE et transmet chaque trame au gestionnaire jusqu'à la trame terminale, la
    /// fermeture par le serveur, ou une demande d'interruption du gestionnaire.
    fn stream(
        &mut self,
        verb: &str,
        path: &str,
        body: Option<String>,
        headers: &[(String, String)],
        handler: &mut dyn FnMut(&StreamEvent) -> Control,
    ) -> Result<()> {
        // L'agent de flux a un timeout de lecture dédié (`STREAM_IDLE_TIMEOUT`) et pas de timeout
        // global : une génération longue dure plusieurs minutes.
        let response = self.request(true, verb, path, body, "text/event-stream", headers)?;

        let reader = response.into_reader();
        let mut reader = BufReader::new(reader);
        let mut decoder = SseDecoder::new();
        let mut line = String::new();

        loop {
            line.clear();
            // Fin de flux : le serveur ferme après la trame terminale, et ferme aussi sans trame
            // terminale quand le message suivi a été supprimé ou que la génération est perdue.
            match reader.read_line(&mut line) {
                Ok(0) => return Err(Error::IncompleteStream),
                Ok(_) => {}
                Err(err) if err.kind() == std::io::ErrorKind::UnexpectedEof => {
                    return Err(Error::IncompleteStream)
                }
                Err(err) => return Err(Error::Io(err)),
            }

            let trimmed = line.trim_end_matches(['\r', '\n']);
            let Some((event, data)) = decoder.feed_line(trimmed) else {
                continue;
            };
            let parsed = StreamEvent::parse(&event, &data);
            let terminal = parsed.is_terminal();
            let control = handler(&parsed);
            if control == Control::Break || terminal {
                return Ok(());
            }
        }
    }
}

/// Vrai pour une identité d'installation valide : exactement 64 hexadécimaux minuscules.
pub fn is_push_installation(value: &str) -> bool {
    value.len() == 64 && value.bytes().all(|b| b.is_ascii_hexdigit() && !b.is_ascii_uppercase())
}

/// Décision d'un gestionnaire d'événements après traitement d'une trame.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Control {
    /// Poursuivre la lecture du flux.
    Continue,
    /// Interrompre la lecture : la connexion est fermée, la génération continue côté serveur.
    Break,
}

/// Résultat brut d'un échange HTTP, avant transformation en [`Error`].
enum Exchange {
    Ok(ureq::Response),
    /// Statut non 2xx : le corps est encore lisible pour en tirer le message applicatif.
    Status(u16, ureq::Response),
    /// Échec de transport (DNS, TLS, connexion refusée ou interrompue).
    Failed(String),
}

fn perform(
    agent: &ureq::Agent,
    url: &str,
    cookie: Option<&str>,
    verb: &str,
    body: Option<&str>,
    accept: &str,
    headers: &[(String, String)],
) -> Exchange {
    let mut request = match verb {
        "GET" => agent.get(url),
        "PUT" => agent.put(url),
        "PATCH" => agent.patch(url),
        "DELETE" => agent.delete(url),
        _ => agent.post(url),
    };
    request = request
        .set("Accept", accept)
        .set("User-Agent", concat!("minichat/", env!("CARGO_PKG_VERSION")));
    if let Some(cookie) = cookie {
        request = request.set("Cookie", cookie);
    }
    for (name, value) in headers {
        request = request.set(name, value);
    }

    let result = match body {
        Some(body) => request.set("Content-Type", "application/json").send_string(body),
        None => request.call(),
    };

    match result {
        std::result::Result::Ok(response) => Exchange::Ok(response),
        Err(ureq::Error::Status(code, response)) => Exchange::Status(code, response),
        Err(err) => Exchange::Failed(err.to_string()),
    }
}

fn decode<T: DeserializeOwned>(response: ureq::Response) -> Result<T> {    let body = response.into_string().map_err(Error::Io)?;
    serde_json::from_str(&body).map_err(Error::Json)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::models::{Level, Mode};

    #[test]
    fn normalises_base_url() {
        let client = Client::new("https://dashboard.example/");
        assert_eq!("https://dashboard.example", client.base_url());
        assert_eq!(
            "https://dashboard.example/api/session",
            client.url("/api/session")
        );
    }

    #[test]
    fn serialises_message_request_body() {
        let request = MessageRequest {
            content: "Bonjour".to_string(),
            mode: Mode::Local,
            level: Level::Standard,
        };
        assert_eq!(
            r#"{"content":"Bonjour","mode":"local","level":"standard"}"#,
            serde_json::to_string(&request).unwrap()
        );
    }

    #[test]
    fn recognises_push_installation_ids() {
        let valid = "a".repeat(64);
        assert!(is_push_installation(&valid));
        assert!(!is_push_installation(&"a".repeat(63)));
        assert!(!is_push_installation(&"A".repeat(64)));
        assert!(!is_push_installation(&format!("{}g", "a".repeat(63))));
        let mut client = Client::new("https://dashboard.example");
        assert_eq!(None, client.push_installation());
        client.set_push_installation(Some(&valid)).unwrap();
        assert_eq!(Some(valid.as_str()), client.push_installation());
        client.set_push_installation(None).unwrap();
        assert_eq!(None, client.push_installation());
        assert!(client.set_push_installation(Some("PAS-VALIDE")).is_err());
    }
}
