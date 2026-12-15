//! Passerelle entre l'interface et `minichat-core`.
//!
//! Le cœur est **bloquant** (`ureq`) : chaque appel dure jusqu'à la fin de la requête, et un flux de
//! génération peut durer plusieurs minutes. L'interface ne doit donc jamais l'appeler directement :
//! un fil de travail possède le [`Client`] de session, exécute les commandes une par une et renvoie
//! des [`Evt`] par canal ; la trame graphique les draine à chaque image. Un flux SSE tourne dans son
//! propre fil, avec un client bâti sur la même jar de cookies, pour qu'un `stop`, un chargement de
//! quota ou un changement de conversation restent possibles pendant la génération.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{channel, Receiver, Sender};
use std::sync::Arc;
use std::thread;

use minichat_core::config::{self, Session};
use minichat_core::{
    Client, Control, Conversation, ConversationDetail, LoginResponse, MessageRequest, PriorityEngines,
    Quota, SimilarConversation, Source, StreamEvent,
};

/// Commande envoyée au fil de travail.
#[derive(Debug)]
pub enum Cmd {
    /// Valide la session enregistrée sur le disque, sans mot de passe.
    Restore,
    Login {
        base_url: String,
        username: String,
        password: String,
        trust_device: bool,
        device_name: Option<String>,
    },
    Logout,
    Conversations {
        archived: bool,
    },
    Create,
    Open(i64),
    Archive {
        id: i64,
        archived: bool,
    },
    Delete(i64),
    Quota,
    /// Préférences du profil (mode par défaut), pour le démarrage sans choix explicite.
    Preferences,
    Engines,
    SaveEngines(Vec<String>),
    Similar {
        content: String,
        exclude: Option<i64>,
    },
    Send {
        conversation_id: i64,
        content: String,
        mode: minichat_core::Mode,
        level: minichat_core::Level,
    },
    Retry {
        conversation_id: i64,
        message_id: i64,
    },
    /// Ré-attachement au flux d'une génération déjà lancée : ne déclenche rien côté serveur.
    Attach {
        conversation_id: i64,
        message_id: i64,
    },
    Stop {
        conversation_id: i64,
        message_id: i64,
    },
    /// Ferme le flux courant sans toucher à la génération serveur (changement de conversation).
    CancelStream,
}

/// Nature d'une commande, pour rattacher un échec à l'écran concerné.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Task {
    Restore,
    Login,
    Logout,
    Conversations,
    Create,
    Open,
    Archive,
    Delete,
    Quota,
    Preferences,
    Engines,
    SaveEngines,
    Similar,
    Stop,
}

/// Résultat d'une commande aboutie.
#[derive(Debug)]
pub enum Outcome {
    Restored {
        base_url: String,
        username: Option<String>,
    },
    NoSession,
    Logged(LoginResponse),
    LoggedOut,
    Conversations {
        archived: bool,
        conversations: Vec<Conversation>,
    },
    Created(Conversation),
    Opened(ConversationDetail),
    Archived(Conversation),
    Deleted(i64),
    Quota(Quota),
    Preferences(minichat_core::ChatPreferences),
    Engines(PriorityEngines),
    EnginesSaved(PriorityEngines),
    Similar(Vec<SimilarConversation>),
    Stopped,
}

/// Message d'un flux de génération, déjà traduit pour l'interface.
#[derive(Debug, Clone)]
pub enum StreamMsg {
    Started {
        conversation_id: i64,
    },
    Created {
        message_id: Option<i64>,
    },
    /// Message d'information émis juste après `created` (niveaux lents) : affiché en tête de la
    /// réponse en cours, sans toucher à aucun autre état ni être persisté.
    Notice {
        message: String,
    },
    Stage {
        message: String,
        progress: i64,
        eta_seconds: Option<i64>,
    },
    Links {
        links: Vec<Source>,
    },
    Token {
        text: String,
        progress: i64,
        eta_seconds: Option<i64>,
    },
    Waiting {
        message: String,
        retry_seconds: i64,
    },
    Done {
        message_id: Option<i64>,
        content: String,
        sources: Vec<Source>,
        /// Corps JSON envoyés au middleware pendant la génération, s'il est exposé.
        payload: Option<serde_json::Value>,
    },
    Stopped {
        message_id: Option<i64>,
        content: String,
        /// Corps JSON envoyés au middleware pendant la génération, s'il est exposé.
        payload: Option<serde_json::Value>,
    },
    Error {
        message_id: Option<i64>,
        message: String,
    },
    /// Flux coupé sans trame terminale (transport, inactivité de 120 s, génération perdue).
    Interrupted {
        message: String,
    },
    /// Flux fermé à la demande de l'interface, avant que le message n'existe côté serveur.
    Cancelled,
}

/// Événement remonté à l'interface.
#[derive(Debug)]
pub enum Evt {
    Done(Outcome),
    Failed { task: Task, message: String },
    Stream { generation: u64, message: StreamMsg },
}

/// Poignée de l'interface vers le fil de travail.
pub struct Backend {
    cmd_tx: Sender<Cmd>,
    evt_rx: Receiver<Evt>,
    ctx: eframe::egui::Context,
}

impl Backend {
    /// Démarre le fil de travail et rend la poignée utilisée par l'interface.
    pub fn spawn(ctx: eframe::egui::Context) -> Self {
        let (cmd_tx, cmd_rx) = channel::<Cmd>();
        let (evt_tx, evt_rx) = channel::<Evt>();
        let worker_ctx = ctx.clone();
        thread::Builder::new()
            .name("minichat-gui-api".to_string())
            .spawn(move || Worker::new(worker_ctx, evt_tx).run(cmd_rx))
            .expect("fil de travail de l'API");
        Self {
            cmd_tx,
            evt_rx,
            ctx,
        }
    }

    /// Passerelle inerte : les commandes sont absorbées sans aucun échange réseau ni disque.
    ///
    /// Elle sert aux tests headless, qui doivent dessiner les écrans sans session réelle.
    pub fn inert() -> Self {
        let (cmd_tx, cmd_rx) = channel::<Cmd>();
        let (evt_tx, evt_rx) = channel::<Evt>();
        // Le canal de retour est conservé pour que `drain` ne voie jamais de déconnexion.
        std::mem::forget(evt_tx);
        thread::Builder::new()
            .name("minichat-gui-inert".to_string())
            .spawn(move || {
                for _ in cmd_rx {}
            })
            .expect("fil inerte de l'API");
        Self {
            cmd_tx,
            evt_rx,
            ctx: eframe::egui::Context::default(),
        }
    }

    /// Envoie une commande et réveille la trame graphique pour afficher l'attente.
    pub fn send(&self, cmd: Cmd) {
        if self.cmd_tx.send(cmd).is_ok() {
            self.ctx.request_repaint();
        }
    }

    /// Demande une nouvelle image après un délai, sans bloquer l'appelant.
    pub fn request_repaint_after(&self, delay: std::time::Duration) {
        self.ctx.request_repaint_after(delay);
    }

    /// Récupère les événements disponibles sans bloquer.
    pub fn drain(&self) -> Vec<Evt> {
        let mut events = Vec::new();
        while let Ok(evt) = self.evt_rx.try_recv() {
            events.push(evt);
        }
        events
    }

    /// Copie un texte dans le presse-papiers du contexte graphique.
    pub fn copy_text(&self, text: String) {
        self.ctx.copy_text(text);
    }
}

/// Nature d'un flux à ouvrir.
enum StreamKind {
    Send {
        conversation_id: i64,
        request: MessageRequest,
    },
    Retry {
        conversation_id: i64,
        message_id: i64,
    },
    Attach {
        conversation_id: i64,
        message_id: i64,
    },
}

impl StreamKind {
    fn conversation_id(&self) -> i64 {
        match self {
            StreamKind::Send {
                conversation_id, ..
            }
            | StreamKind::Retry {
                conversation_id, ..
            }
            | StreamKind::Attach {
                conversation_id, ..
            } => *conversation_id,
        }
    }
}

struct Worker {
    ctx: eframe::egui::Context,
    evt_tx: Sender<Evt>,
    client: Option<Client>,
    username: Option<String>,
    push_installation: Option<String>,
    generation: u64,
    cancel: Option<Arc<AtomicBool>>,
}

impl Worker {
    fn new(ctx: eframe::egui::Context, evt_tx: Sender<Evt>) -> Self {
        let push_installation = std::env::var("MINICHAT_PUSH_INSTALLATION")
            .ok()
            .filter(|value| minichat_core::is_push_installation(value));
        Self {
            ctx,
            evt_tx,
            client: None,
            username: None,
            push_installation,
            generation: 0,
            cancel: None,
        }
    }

    fn run(mut self, commands: Receiver<Cmd>) {
        for command in commands {
            match command {
                Cmd::Restore => self.restore(),
                Cmd::Login {
                    base_url,
                    username,
                    password,
                    trust_device,
                    device_name,
                } => self.login(base_url, username, password, trust_device, device_name),
                Cmd::Logout => self.logout(),
                Cmd::Conversations { archived } => self.conversations(archived),
                Cmd::Create => self.create(),
                Cmd::Open(id) => self.open(id),
                Cmd::Archive { id, archived } => self.archive(id, archived),
                Cmd::Delete(id) => self.delete(id),
                Cmd::Quota => self.quota(),
                Cmd::Preferences => self.preferences(),
                Cmd::Engines => self.engines(),
                Cmd::SaveEngines(engines) => self.save_engines(engines),
                Cmd::Similar { content, exclude } => self.similar(content, exclude),
                Cmd::Send {
                    conversation_id,
                    content,
                    mode,
                    level,
                } => {
                    let mut request = MessageRequest::new(content);
                    request.mode = mode;
                    request.level = level;
                    self.start_stream(StreamKind::Send {
                        conversation_id,
                        request,
                    });
                }
                Cmd::Retry {
                    conversation_id,
                    message_id,
                } => self.start_stream(StreamKind::Retry {
                    conversation_id,
                    message_id,
                }),
                Cmd::Attach {
                    conversation_id,
                    message_id,
                } => self.start_stream(StreamKind::Attach {
                    conversation_id,
                    message_id,
                }),
                Cmd::Stop {
                    conversation_id,
                    message_id,
                } => self.stop(conversation_id, message_id),
                Cmd::CancelStream => {
                    if let Some(flag) = self.cancel.take() {
                        flag.store(true, Ordering::Relaxed);
                    }
                }
            }
        }
    }

    fn emit(&self, evt: Evt) {
        if self.evt_tx.send(evt).is_ok() {
            self.ctx.request_repaint();
        }
    }

    fn done(&self, outcome: Outcome) {
        self.emit(Evt::Done(outcome));
    }

    fn failed(&self, task: Task, error: minichat_core::Error) {
        self.emit(Evt::Failed {
            task,
            message: describe(&error),
        });
    }

    fn client(&mut self) -> Option<&mut Client> {
        self.client.as_mut()
    }

    fn restore(&mut self) {
        let session = match config::load() {
            Ok(session) => session,
            Err(error) => return self.failed(Task::Restore, error),
        };
        let Some(session) = session else {
            return self.done(Outcome::NoSession);
        };
        let mut client = Client::with_jar(session.base_url.clone(), session.cookies.clone());
        if let Some(push) = self.push_installation.as_deref() {
            let _ = client.set_push_installation(Some(push));
        }
        match client.session() {
            Ok(response) if response.authenticated => {
                self.username = session.username.clone();
                self.client = Some(client);
                self.done(Outcome::Restored {
                    base_url: session.base_url,
                    username: session.username,
                });
            }
            Ok(_) => {
                let _ = config::clear();
                self.done(Outcome::NoSession);
            }
            Err(error) => {
                self.client = None;
                self.failed(Task::Restore, error);
            }
        }
    }

    fn login(
        &mut self,
        base_url: String,
        username: String,
        password: String,
        trust_device: bool,
        device_name: Option<String>,
    ) {
        let mut client = Client::new(base_url);
        if let Some(push) = self.push_installation.as_deref() {
            let _ = client.set_push_installation(Some(push));
        }
        match client.login(
            &username,
            &password,
            trust_device,
            device_name.as_deref().filter(|name| !name.trim().is_empty()),
        ) {
            Ok(response) => {
                self.username = Some(username.clone());
                let session = Session {
                    base_url: client.base_url().to_string(),
                    username: Some(username),
                    cookies: client.jar.clone(),
                };
                if let Err(error) = config::save(&session) {
                    self.failed(Task::Login, error);
                }
                self.client = Some(client);
                self.done(Outcome::Logged(response));
            }
            Err(error) => self.failed(Task::Login, error),
        }
    }

    fn logout(&mut self) {
        let outcome = match self.client() {
            Some(client) => client.logout(),
            None => Ok(()),
        };
        match outcome {
            Ok(()) => {
                self.client = None;
                self.username = None;
                let _ = config::clear();
                self.done(Outcome::LoggedOut);
            }
            Err(error) => self.failed(Task::Logout, error),
        }
    }

    fn conversations(&mut self, archived: bool) {
        let outcome = match self.client() {
            Some(client) => client.conversations(archived).map(|conversations| {
                Outcome::Conversations {
                    archived,
                    conversations,
                }
            }),
            None => Ok(Outcome::Conversations {
                archived,
                conversations: Vec::new(),
            }),
        };
        self.outcome(Task::Conversations, outcome);
    }

    fn create(&mut self) {
        let outcome = self.client().map(|client| client.create_conversation(None));
        match outcome {
            Some(result) => self.outcome(Task::Create, result.map(Outcome::Created)),
            None => self.outcome(Task::Create, Err(no_session())),
        }
    }

    fn open(&mut self, id: i64) {
        let outcome = self.client().map(|client| client.conversation(id));
        match outcome {
            Some(result) => self.outcome(Task::Open, result.map(Outcome::Opened)),
            None => self.outcome(Task::Open, Err(no_session())),
        }
    }

    fn archive(&mut self, id: i64, archived: bool) {
        let outcome = self.client().map(|client| client.archive(id, archived));
        match outcome {
            Some(result) => self.outcome(Task::Archive, result.map(Outcome::Archived)),
            None => self.outcome(Task::Archive, Err(no_session())),
        }
    }

    fn delete(&mut self, id: i64) {
        let outcome = self.client().map(|client| client.delete_conversation(id));
        match outcome {
            Some(result) => self.outcome(Task::Delete, result.map(|()| Outcome::Deleted(id))),
            None => self.outcome(Task::Delete, Err(no_session())),
        }
    }

    fn quota(&mut self) {
        let outcome = self.client().map(|client| client.quota());
        match outcome {
            Some(result) => self.outcome(Task::Quota, result.map(Outcome::Quota)),
            None => self.outcome(Task::Quota, Err(no_session())),
        }
    }

    /// Préférences du profil : utilisées uniquement pour le mode par défaut au démarrage,
    /// un échec est donc silencieux.
    fn preferences(&mut self) {
        let outcome = match self.client() {
            Some(client) => client.preferences(),
            None => Err(no_session()),
        };
        match outcome {
            Ok(prefs) => self.done(Outcome::Preferences(prefs)),
            Err(_) => {}
        }
    }

    fn engines(&mut self) {
        let outcome = self.client().map(|client| client.priority_engines());
        match outcome {
            Some(result) => self.outcome(Task::Engines, result.map(Outcome::Engines)),
            None => self.outcome(Task::Engines, Err(no_session())),
        }
    }

    fn save_engines(&mut self, engines: Vec<String>) {
        let outcome = match self.client() {
            Some(client) => client.set_priority_engines(&engines),
            None => Err(no_session()),
        };
        match outcome {
            Ok(saved) => self.done(Outcome::EnginesSaved(saved)),
            Err(error) => self.failed(Task::SaveEngines, error),
        }
    }

    fn similar(&mut self, content: String, exclude: Option<i64>) {
        let request = minichat_core::SimilarRequest {
            content,
            exclude_conversation_id: exclude,
        };
        let outcome = match self.client() {
            Some(client) => client.similar_conversations(&request),
            None => Err(no_session()),
        };
        self.outcome(Task::Similar, outcome.map(Outcome::Similar));
    }

    fn stop(&mut self, conversation_id: i64, message_id: i64) {
        let outcome = match self.client() {
            Some(client) => client.stop_message(conversation_id, message_id),
            None => Err(no_session()),
        };
        match outcome {
            Ok(()) => self.done(Outcome::Stopped),
            Err(error) => self.failed(Task::Stop, error),
        }
    }

    /// Renvoie un résultat, ou rattache l'échec à la commande concernée.
    fn outcome(&self, task: Task, result: minichat_core::Result<Outcome>) {
        match result {
            Ok(outcome) => self.done(outcome),
            Err(error) => self.failed(task, error),
        }
    }

    /// Ouvre un flux SSE dans un fil dédié, en annulant le précédent.
    fn start_stream(&mut self, kind: StreamKind) {
        let Some(client) = self.client.as_ref() else {
            self.emit(Evt::Failed {
                task: Task::Open,
                message: "Aucune session ouverte.".to_string(),
            });
            return;
        };
        if let Some(flag) = self.cancel.take() {
            flag.store(true, Ordering::Relaxed);
        }
        self.generation += 1;
        let generation = self.generation;
        let cancel = Arc::new(AtomicBool::new(false));
        self.cancel = Some(Arc::clone(&cancel));

        let jar = client.jar.clone();
        let base_url = client.base_url().to_string();
        let push = client.push_installation().map(|value| value.to_string());
        let conversation_id = kind.conversation_id();
        let evt_tx = self.evt_tx.clone();
        let ctx = self.ctx.clone();

        let spawned = thread::Builder::new()
            .name(format!("minichat-gui-stream-{generation}"))
            .spawn(move || {
                let send = |message: StreamMsg| {
                    // État terminal atteint pendant que la fenêtre est cachée (fermée vers le
                    // plateau) : notification du système, cliquable pour rouvrir la conversation.
                    match &message {
                        StreamMsg::Done { content, .. } => crate::notify::generation_done(
                            true,
                            &truncated_body(content, "La réponse est prête."),
                        ),
                        StreamMsg::Error { .. } => crate::notify::generation_done(
                            false,
                            "La génération s'est terminée en erreur.",
                        ),
                        _ => {}
                    }
                    if evt_tx
                        .send(Evt::Stream {
                            generation,
                            message,
                        })
                        .is_ok()
                    {
                        ctx.request_repaint();
                    }
                };
                send(StreamMsg::Started { conversation_id });
                let mut stream_client = Client::with_jar(base_url, jar);
                if let Some(push) = push.as_deref() {
                    let _ = stream_client.set_push_installation(Some(push));
                }

                let mut message_id: Option<i64> = None;
                let mut cancelled = false;
                let mut handler = |event: &StreamEvent| -> Control {
                    match event {
                        StreamEvent::Created {
                            message_id: created,
                        } => {
                            message_id = *created;
                            send(StreamMsg::Created {
                                message_id: *created,
                            });
                        }
                        StreamEvent::Notice { message } => send(StreamMsg::Notice {
                            message: message.clone(),
                        }),
                        StreamEvent::Stage {
                            message,
                            progress,
                            eta_seconds,
                            ..
                        } => send(StreamMsg::Stage {
                            message: message.clone(),
                            progress: *progress,
                            eta_seconds: *eta_seconds,
                        }),
                        StreamEvent::Links { links } => send(StreamMsg::Links {
                            links: links.clone(),
                        }),
                        StreamEvent::Token {
                            text,
                            progress,
                            eta_seconds,
                            ..
                        } => send(StreamMsg::Token {
                            text: text.clone(),
                            progress: *progress,
                            eta_seconds: *eta_seconds,
                        }),
                        StreamEvent::Waiting {
                            message,
                            retry_seconds,
                            ..
                        } => send(StreamMsg::Waiting {
                            message: message.clone(),
                            retry_seconds: *retry_seconds,
                        }),
                        StreamEvent::Done {
                            message_id,
                            content,
                            sources,
                            payload,
                            ..
                        } => send(StreamMsg::Done {
                            message_id: *message_id,
                            content: content.clone(),
                            sources: sources.clone(),
                            payload: payload.clone(),
                        }),
                        StreamEvent::Error {
                            message_id,
                            message,
                        } => send(StreamMsg::Error {
                            message_id: *message_id,
                            message: message.clone(),
                        }),
                        StreamEvent::Stopped {
                            message_id,
                            content,
                            payload,
                            ..
                        } => send(StreamMsg::Stopped {
                            message_id: *message_id,
                            content: content.clone(),
                            payload: payload.clone(),
                        }),
                        StreamEvent::Unknown { .. } => {}
                    }
                    // Avant la trame `created`, l'interface ne peut pas demander d'arrêt côté
                    // serveur : on ferme alors la lecture, la génération se poursuit.
                    if cancel.load(Ordering::Relaxed) && message_id.is_none() {
                        cancelled = true;
                        return Control::Break;
                    }
                    Control::Continue
                };

                let result = match kind {
                    StreamKind::Send {
                        conversation_id,
                        request,
                    } => stream_client.send_message_stream_controlled(
                        conversation_id,
                        &request,
                        &mut handler,
                    ),
                    StreamKind::Retry {
                        conversation_id,
                        message_id,
                    } => stream_client.retry_message_stream_controlled(
                        conversation_id,
                        message_id,
                        &mut handler,
                    ),
                    StreamKind::Attach {
                        conversation_id,
                        message_id,
                    } => stream_client.attach_message_stream_controlled(
                        conversation_id,
                        message_id,
                        &mut handler,
                    ),
                };

                if cancelled {
                    send(StreamMsg::Cancelled);
                    return;
                }
                if let Err(error) = result {
                    crate::notify::generation_done(
                        false,
                        &format!("Flux interrompu : {}", describe(&error)),
                    );
                    send(StreamMsg::Interrupted {
                        message: describe(&error),
                    });
                }
            });

        if spawned.is_err() {
            self.emit(Evt::Failed {
                task: Task::Open,
                message: "Impossible de démarrer le fil de génération.".to_string(),
            });
        }
    }
}

fn no_session() -> minichat_core::Error {
    minichat_core::Error::Invalid("Aucune session ouverte.".to_string())
}

/// Corps de notification : le début du contenu reçu, ou le texte de repli s'il est vide.
fn truncated_body(content: &str, fallback: &str) -> String {
    let content = content.trim();
    if content.is_empty() {
        return fallback.to_string();
    }
    let mut body: String = content.chars().take(120).collect();
    if content.chars().count() > 120 {
        body.push('…');
    }
    body
}

/// Message d'erreur affichable : le message applicatif du serveur prime sur le statut HTTP.
fn describe(error: &minichat_core::Error) -> String {
    match error {
        minichat_core::Error::Transport(message) => format!("Impossible de joindre le serveur : {message}"),
        minichat_core::Error::Status { code, .. } => match error.server_message() {
            Some(message) => message.to_string(),
            None => format!("HTTP {code}"),
        },
        other => other.to_string(),
    }
}
