use serde_json::Value;

use crate::models::Source;

/// Décodeur de flux SSE (`text/event-stream`).
///
/// Le backend émet des trames `event: <nom>` / `data: <JSON compact>` séparées par une ligne vide,
/// plus un commentaire `: keep-alive` toutes les cinq secondes. Un flux se termine par une trame
/// terminale (`done`, `error` ou `stopped`) ou par la fermeture de la connexion ; il n'y a pas de
/// marqueur `[DONE]`.
#[derive(Debug, Default)]
pub struct SseDecoder {
    event: Option<String>,
    data: String,
}

impl SseDecoder {
    pub fn new() -> Self {
        Self::default()
    }

    /// Consomme une ligne du flux (sans son terminateur) et renvoie une trame complète lorsque la
    /// ligne vide de séparation est atteinte.
    pub fn feed_line(&mut self, line: &str) -> Option<(String, String)> {
        if line.is_empty() {
            return self.flush();
        }
        if line.starts_with(':') {
            // Commentaire : sert de heartbeat, aucune donnée à traiter.
            return None;
        }
        if let Some(event) = line.strip_prefix("event:") {
            self.event = Some(event.trim().to_string());
            return None;
        }
        if let Some(data) = line.strip_prefix("data:") {
            let data = data.strip_prefix(' ').unwrap_or(data);
            if !self.data.is_empty() {
                self.data.push('\n');
            }
            self.data.push_str(data);
            return None;
        }
        None
    }

    fn flush(&mut self) -> Option<(String, String)> {
        if self.data.is_empty() {
            self.event = None;
            return None;
        }
        let event = self.event.take().unwrap_or_else(|| "message".to_string());
        let data = std::mem::take(&mut self.data);
        Some((event, data))
    }
}

/// Événement d'un flux de génération.
#[derive(Debug, Clone, PartialEq)]
pub enum StreamEvent {
    /// `created` : identifiant du message assistant en cours de génération.
    Created { message_id: Option<i64> },
    /// `notice` : message d'information émis juste après `created`, avant tout appel au modèle
    /// (niveaux lents : local, assistant). Purement informatif, jamais terminal.
    Notice { message: String },
    /// `stage` : étape de traitement annoncée par le worker.
    Stage {
        stage: String,
        message: String,
        progress: i64,
        eta_seconds: Option<i64>,
    },
    /// `links` : documents trouvés pendant une recherche.
    Links { links: Vec<Source> },
    /// `token` : fragment de texte généré.
    Token {
        text: String,
        progress: i64,
        tokens_estimated: Option<i64>,
        eta_seconds: Option<i64>,
    },
    /// `waiting` : relance automatique programmée (30 tentatives de 30 s côté backend).
    Waiting {
        message_id: Option<i64>,
        message: String,
        retry_seconds: i64,
    },
    /// `done` : trame terminale portant le contenu complet.
    Done {
        message_id: Option<i64>,
        content: String,
        sources: Vec<Source>,
        /// Corps JSON envoyés au middleware LLM pendant la génération (`payload`), s'ils sont
        /// exposés par le backend.
        payload: Option<Value>,
    },
    /// `error` : trame terminale d'échec.
    Error {
        message_id: Option<i64>,
        message: String,
    },
    /// `stopped` : trame terminale après un arrêt demandé.
    Stopped {
        message_id: Option<i64>,
        content: String,
        /// Corps JSON envoyés au middleware LLM pendant la génération (`payload`), s'ils sont
        /// exposés par le backend.
        payload: Option<Value>,
    },
    /// Trame d'un type inconnu de ce client : ignorée mais exposée pour le diagnostic.
    Unknown { event: String, data: String },
}

impl StreamEvent {
    pub fn parse(event: &str, data: &str) -> Self {
        let value: Value = match serde_json::from_str(data) {
            Ok(value) => value,
            Err(_) => {
                return StreamEvent::Unknown {
                    event: event.to_string(),
                    data: data.to_string(),
                }
            }
        };

        match event {
            "created" => StreamEvent::Created {
                message_id: int(&value, "messageId"),
            },
            "notice" => StreamEvent::Notice {
                message: text(&value, "message"),
            },
            "stage" => StreamEvent::Stage {
                stage: text(&value, "stage"),
                message: text(&value, "message"),
                progress: int(&value, "progress").unwrap_or_default(),
                eta_seconds: int(&value, "eta_seconds"),
            },
            "links" => StreamEvent::Links {
                links: sources(&value, "links"),
            },
            "token" => StreamEvent::Token {
                text: text(&value, "text"),
                progress: int(&value, "progress").unwrap_or_default(),
                tokens_estimated: int(&value, "tokens_estimated"),
                eta_seconds: int(&value, "eta_seconds"),
            },
            "waiting" => StreamEvent::Waiting {
                message_id: int(&value, "messageId"),
                message: text(&value, "message"),
                retry_seconds: int(&value, "retry_seconds").unwrap_or_default(),
            },
            "done" => StreamEvent::Done {
                message_id: int(&value, "messageId"),
                content: text(&value, "content"),
                sources: sources(&value, "sources"),
                payload: value.get("payload").cloned(),
            },
            "error" => StreamEvent::Error {
                message_id: int(&value, "messageId"),
                message: text(&value, "message"),
            },
            "stopped" => StreamEvent::Stopped {
                message_id: int(&value, "messageId"),
                content: text(&value, "content"),
                payload: value.get("payload").cloned(),
            },
            other => StreamEvent::Unknown {
                event: other.to_string(),
                data: data.to_string(),
            },
        }
    }

    /// Vrai pour les trames qui closent la génération côté serveur.
    pub fn is_terminal(&self) -> bool {
        matches!(
            self,
            StreamEvent::Done { .. } | StreamEvent::Error { .. } | StreamEvent::Stopped { .. }
        )
    }
}

fn text(value: &Value, key: &str) -> String {
    value
        .get(key)
        .and_then(Value::as_str)
        .unwrap_or_default()
        .to_string()
}

fn int(value: &Value, key: &str) -> Option<i64> {
    value.get(key).and_then(Value::as_i64)
}

fn sources(value: &Value, key: &str) -> Vec<Source> {
    value
        .get(key)
        .and_then(|links| serde_json::from_value(links.clone()).ok())
        .unwrap_or_default()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn decode(lines: &[&str]) -> Vec<(String, String)> {
        let mut decoder = SseDecoder::new();
        lines.iter().filter_map(|line| decoder.feed_line(line)).collect()
    }

    #[test]
    fn decodes_frames_and_ignores_keep_alive() {
        let frames = decode(&[
            ": keep-alive",
            "event: created",
            r#"data: {"messageId":42}"#,
            "",
            "event: token",
            r#"data: {"text":"Le ","progress":42,"tokens_estimated":120,"eta_seconds":8}"#,
            "",
        ]);

        assert_eq!(2, frames.len());
        assert_eq!("created", frames[0].0);
        assert_eq!(r#"{"messageId":42}"#, frames[0].1);
        assert_eq!(
            StreamEvent::Token {
                text: "Le ".to_string(),
                progress: 42,
                tokens_estimated: Some(120),
                eta_seconds: Some(8),
            },
            StreamEvent::parse(&frames[1].0, &frames[1].1)
        );
    }

    #[test]
    fn joins_multiline_data_fields() {
        let frames = decode(&["event: token", "data: one", "data: two", ""]);
        assert_eq!(1, frames.len());
        assert_eq!("one\ntwo", frames[0].1);
    }

    #[test]
    fn parses_terminal_frames() {
        let done = StreamEvent::parse(
            "done",
            r#"{"messageId":42,"status":"done","content":"Bonjour.","sources":[{"id":3,"title":"Doc","url":"https://example.test"}]}"#,
        );
        match &done {
            StreamEvent::Done {
                message_id,
                content,
                sources,
                ..
            } => {
                assert_eq!(Some(42), *message_id);
                assert_eq!("Bonjour.", content);
                assert_eq!(1, sources.len());
            }
            other => panic!("trame inattendue : {other:?}"),
        }
        assert!(done.is_terminal());

        let error = StreamEvent::parse("error", r#"{"message":"Indisponible."}"#);
        assert!(error.is_terminal());
        assert_eq!(
            StreamEvent::Error {
                message_id: None,
                message: "Indisponible.".to_string(),
            },
            error
        );

        let stopped = StreamEvent::parse("stopped", r#"{"messageId":42,"content":"Bon"}"#);
        assert!(stopped.is_terminal());
    }

    #[test]
    fn parses_done_frame_with_payload() {
        let event = StreamEvent::parse(
            "done",
            r#"{"messageId":42,"content":"Fini.","payload":[{"model":"local","messages":[]}]}"#,
        );
        match &event {
            StreamEvent::Done {
                payload: Some(payload),
                ..
            } => {
                let bodies = payload.as_array().expect("le payload doit être un tableau");
                assert_eq!(1, bodies.len());
                assert_eq!("local", bodies[0]["model"]);
            }
            other => panic!("trame inattendue : {other:?}"),
        }
    }

    #[test]
    fn payload_absent_renvoie_none() {
        for event in [
            StreamEvent::parse("done", r#"{"messageId":42,"content":"Fini."}"#),
            StreamEvent::parse("stopped", r#"{"messageId":42,"content":"Bon"}"#),
        ] {
            match &event {
                StreamEvent::Done { payload, .. } | StreamEvent::Stopped { payload, .. } => {
                    assert_eq!(None, *payload, "payload absent : trames sans clé « payload »");
                }
                other => panic!("trame inattendue : {other:?}"),
            }
        }
    }

    #[test]
    fn parses_notice_frame() {
        let event = StreamEvent::parse("notice", r#"{"message":"Niveau local : cela peut durer plusieurs minutes."}"#);
        assert_eq!(
            StreamEvent::Notice {
                message: "Niveau local : cela peut durer plusieurs minutes.".to_string(),
            },
            event
        );
        assert!(!event.is_terminal());
    }

    #[test]
    fn keeps_unknown_frames_for_diagnostics() {
        let event = StreamEvent::parse("progress", r#"{"percent":10}"#);
        assert!(!event.is_terminal());
        match event {
            StreamEvent::Unknown { event, data } => {
                assert_eq!("progress", event);
                assert_eq!(r#"{"percent":10}"#, data);
            }
            other => panic!("trame inattendue : {other:?}"),
        }

        let invalid = StreamEvent::parse("token", "not-json");
        assert!(matches!(invalid, StreamEvent::Unknown { .. }));
    }
}
