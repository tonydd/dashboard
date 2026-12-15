//! Application egui : disposition adaptative, application des intentions de l'opérateur et
//! traduction des événements du fil de travail en état d'affichage.

use std::time::{Duration, Instant};

use eframe::egui;
use minichat_core::{Message, Preset, Source};

use crate::backend::{Backend, Cmd, Evt, Outcome, StreamMsg, Task};
use crate::format;
use crate::settings::Settings;
use crate::state::{Action, AppState, InspectorTab, Notice, Screen, Streaming};
use crate::theme;
use crate::ui;

/// Largeur à partir de laquelle la liste et la conversation sont affichées côte à côte.
const WIDE_THRESHOLD: f32 = 880.0;
/// Largeur à partir de laquelle le panneau d'inspection tient à côté de la conversation.
const INSPECTOR_THRESHOLD: f32 = 1180.0;
/// Délai d'affichage d'un bandeau d'information.
const NOTICE_DURATION: Duration = Duration::from_secs(4);
/// Temporisation de la recherche de conversations similaires, comme le web (400 ms).
const SIMILAR_DELAY: Duration = Duration::from_millis(400);

pub struct GuiApp {
    pub state: AppState,
    pub backend: Backend,
    settings: Settings,
    /// Dernier brouillon vu, pour ne relancer la recherche de similaires qu'au changement.
    last_draft: String,
    pending_similar: Option<Instant>,
    /// Vrai une fois les jetons de thème appliqués au contexte.
    themed: bool,
    /// Contexte du fil principal, pour cacher la fenêtre quand elle est fermée (égal à `None`
    /// dans les tests headless, qui n'ouvrent aucune fenêtre).
    main_ctx: Option<egui::Context>,
}

impl GuiApp {
    /// Construit l'application au démarrage : restaure la session enregistrée en tâche de fond.
    pub fn new(cc: &eframe::CreationContext<'_>) -> Self {
        let settings = Settings::load();
        let mut state = AppState::new();
        state.server_url = settings.server_url.clone();
        state.username = settings.username.clone();
        // Un préréglage explicite prime ; sinon, `None` et le mode du profil sera appliqué
        // dès que les préférences arrivent (voir `apply_default_mode`).
        state.preset = settings.preset.unwrap_or_default();
        state.trust_device = settings.trust_device;
        let backend = Backend::spawn(cc.egui_ctx.clone());
        backend.send(Cmd::Restore);
        // Intégration bureau : plateau système. Un échec (Wayland sans StatusNotifier…) n'est pas
        // bloquant : la fenêtre cachée garde le processus vivant et la notification fonctionne.
        if let Err(message) = crate::tray::init(&cc.egui_ctx) {
            eprintln!("Plateau système indisponible : {message}");
        }
        crate::notify::remember_main_context(&cc.egui_ctx);
        let mut app = Self::with_state(state, backend, settings);
        app.main_ctx = Some(cc.egui_ctx.clone());
        app
    }

    /// Assemble l'application avec un état et une passerelle donnés (utilisé par les tests
    /// headless, qui n'ouvrent aucune fenêtre).
    pub fn with_state(state: AppState, backend: Backend, settings: Settings) -> Self {
        Self {
            last_draft: state.draft.clone(),
            state,
            backend,
            settings,
            pending_similar: None,
            themed: false,
            main_ctx: None,
        }
    }

    /// Dessine une image complète. Séparée de `eframe::App` pour être exécutable sans fenêtre.
    pub fn ui(&mut self, ctx: &egui::Context) {
        if !self.themed {
            theme::apply(ctx);
            self.themed = true;
        }
        self.drain_events();
        let width = ctx.available_rect().width();
        self.state.wide = width >= WIDE_THRESHOLD;
        self.tick();

        let mut actions: Vec<Action> = Vec::new();
        ui::common::status_bar(ctx, &self.state, &mut actions);

        match self.state.screen {
            Screen::Login => {
                egui::CentralPanel::default().show(ctx, |ui| {
                    egui::ScrollArea::vertical().show(ui, |ui| {
                        ui::login::draw(&mut self.state, &mut actions, ui);
                    });
                });
            }
            Screen::Conversations if !self.state.wide => {
                egui::CentralPanel::default().show(ctx, |ui| {
                    ui::conversations::draw(&mut self.state, &mut actions, ui);
                });
            }
            _ if self.state.wide => {
                egui::SidePanel::left("conversations")
                    .resizable(true)
                    .default_width(280.0)
                    .width_range(240.0..=340.0)
                    .show(ctx, |ui| {
                        ui::conversations::draw(&mut self.state, &mut actions, ui);
                    });
                if self.state.inspector_open && width >= INSPECTOR_THRESHOLD {
                    egui::SidePanel::right("inspecteur")
                        .resizable(true)
                        .default_width(288.0)
                        .width_range(260.0..=340.0)
                        .show(ctx, |ui| {
                            ui::inspector::draw(&mut self.state, &mut actions, ui);
                        });
                }
                egui::CentralPanel::default().show(ctx, |ui| {
                    ui::chat::draw(&mut self.state, &mut actions, ui);
                });
            }
            _ => {
                egui::CentralPanel::default().show(ctx, |ui| {
                    ui::chat::draw(&mut self.state, &mut actions, ui);
                });
            }
        }

        // Faute de place pour une troisième colonne, l'inspecteur devient un tiroir superposé,
        // mais seulement si l'opérateur l'a demandé : il ne s'ouvre jamais de lui-même au lancement.
        if self.state.inspector_open
            && self.state.inspector_requested
            && width < INSPECTOR_THRESHOLD
            && self.state.screen != Screen::Login
        {
            ui::inspector::draw_overlay(ctx, &mut self.state, &mut actions);
        }

        ui::common::confirm_delete(ctx, &mut self.state, &mut actions);
        self.payload_window(ctx, &mut actions);

        for action in actions {
            self.dispatch(action);
        }

        if self.state.streaming.is_some() {
            ctx.request_repaint_after(Duration::from_millis(250));
        } else if self.state.busy {
            ctx.request_repaint_after(Duration::from_millis(120));
        }
    }

    /// Applique les événements arrivés du fil de travail.
    fn drain_events(&mut self) {
        for evt in self.backend.drain() {
            self.apply(evt);
        }
    }

    /// Expire le bandeau d'information et déclenche la recherche de conversations similaires.
    fn tick(&mut self) {
        if let Some(notice) = self.state.notice.as_ref() {
            if notice.at.elapsed() > NOTICE_DURATION {
                self.state.notice = None;
            }
        }

        if self.state.draft != self.last_draft {
            self.last_draft = self.state.draft.clone();
            let has_word = self
                .state
                .draft
                .split(|c: char| !c.is_alphanumeric())
                .any(|word| word.chars().count() >= 4);
            self.pending_similar = if has_word && self.state.screen != Screen::Login {
                Some(Instant::now())
            } else {
                None
            };
        }

        if let Some(since) = self.pending_similar {
            if since.elapsed() >= SIMILAR_DELAY {
                self.pending_similar = None;
                let content = self.state.draft.trim().to_string();
                if !content.is_empty() && !self.state.similar_dismissed {
                    self.backend.send(Cmd::Similar {
                        content,
                        exclude: self.state.selected,
                    });
                }
            } else {
                // La temporisation doit pouvoir s'écouler sans mouvement de souris.
                    self.backend
                    .request_repaint_after(SIMILAR_DELAY - since.elapsed());
            }
        }
    }

    /// Traduit une intention d'écran en commande du fil de travail.
    pub fn dispatch(&mut self, action: Action) {
        match action {
            Action::Login => {
                if self.state.server_url.trim().is_empty() || self.state.username.trim().is_empty() {
                    self.state.error =
                        Some("Renseignez l'URL du serveur et l'identifiant.".to_string());
                    return;
                }
                self.state.busy = true;
                self.state.error = None;
                self.settings.server_url = self.state.server_url.clone();
                self.settings.username = self.state.username.clone();
                self.settings.trust_device = self.state.trust_device;
                let _ = self.settings.save();
                self.backend.send(Cmd::Login {
                    base_url: self.state.server_url.clone(),
                    username: self.state.username.trim().to_string(),
                    password: std::mem::take(&mut self.state.password),
                    trust_device: self.state.trust_device,
                    device_name: Some(self.state.device_name.clone()),
                });
            }
            Action::Logout => {
                self.state.busy = true;
                self.backend.send(Cmd::Logout);
            }
            Action::Refresh => {
                self.backend.send(Cmd::Conversations { archived: false });
                self.backend.send(Cmd::Conversations { archived: true });
                self.backend.send(Cmd::Quota);
            }
            Action::ToggleArchived => {
                self.state.showing_archived = !self.state.showing_archived;
                self.backend.send(Cmd::Conversations {
                    archived: self.state.showing_archived,
                });
            }
            Action::Create => {
                self.state.busy = true;
                self.backend.send(Cmd::Create);
            }
            Action::Open(id) => {
                if self.state.selected != Some(id) {
                    self.backend.send(Cmd::CancelStream);
                    self.state.streaming = None;
                }
                self.state.selected = Some(id);
                self.state.follow_bottom = true;
                self.state.error = None;
                self.state.similar.clear();
                self.state.similar_dismissed = false;
                self.backend.send(Cmd::Open(id));
            }
            Action::Archive { id, archived } => {
                self.backend.send(Cmd::Archive { id, archived });
            }
            Action::AskDelete(id) => self.state.confirm_delete = Some(id),
            Action::ConfirmDelete => {
                if let Some(id) = self.state.confirm_delete.take() {
                    self.state.busy = true;
                    self.backend.send(Cmd::Delete(id));
                }
            }
            Action::DismissDialog => self.state.confirm_delete = None,
            Action::Send => {
                // Une génération déjà en cours interdit une seconde soumission : les clics
                // répétés et les appuis maintenus sur Entrée sont ignorés sans message d'erreur.
                if self.state.streaming_here() {
                    return;
                }
                if let Err(message) = format::validate_draft(&self.state.draft) {
                    self.state.error = Some(message.to_string());
                    return;
                }
                let Some(conversation_id) = self.state.selected else {
                    self.state.error = Some("Aucune conversation sélectionnée.".to_string());
                    return;
                };
                let content = self.state.draft.trim().to_string();
                let (mode, level) = self.state.preset.parts();
                self.state.messages.push(Message {
                    id: 0,
                    role: "user".to_string(),
                    content: content.clone(),
                    mode: mode.as_str().to_string(),
                    level: level.as_str().to_string(),
                    status: "done".to_string(),
                    error: None,
                    sources: None,
                    created_at: String::new(),
                    payload: None,
                });
                self.state.draft.clear();
                self.last_draft.clear();
                self.pending_similar = None;
                self.state.similar.clear();
                self.state.similar_dismissed = false;
                self.state.error = None;
                self.state.notice = Some(Notice {
                    text: "Envoi…".to_string(),
                    at: Instant::now(),
                });
                self.backend.send(Cmd::Send {
                    conversation_id,
                    content,
                    mode,
                    level,
                });
            }
            Action::Retry(message_id) => {
                let Some(conversation_id) = self.state.selected else {
                    return;
                };
                self.state.error = None;
                self.state.notice = Some(Notice {
                    text: "Relance…".to_string(),
                    at: Instant::now(),
                });
                self.backend.send(Cmd::Retry {
                    conversation_id,
                    message_id,
                });
            }
            Action::Stop => {
                let Some(streaming) = self.state.streaming.as_ref() else {
                    return;
                };
                match streaming.message_id {
                    Some(message_id) => {
                        self.state.notice = Some(Notice {
                            text: "Arrêt de la génération…".to_string(),
                            at: Instant::now(),
                        });
                        self.backend.send(Cmd::Stop {
                            conversation_id: streaming.conversation_id,
                            message_id,
                        });
                    }
                    None => {
                        // Sans trame `created`, le serveur n'a pas d'identifiant à arrêter.
                        self.state.notice = Some(Notice {
                            text: "Arrêt demandé avant le démarrage : la génération se poursuit \
                                   côté serveur."
                                .to_string(),
                            at: Instant::now(),
                        });
                        self.backend.send(Cmd::CancelStream);
                        self.state.streaming = None;
                    }
                }
            }
            Action::ToggleInspector => {
                self.state.inspector_open = !self.state.inspector_open;
                self.state.inspector_requested = true;
                if self.state.inspector_open && self.state.inspector_tab == InspectorTab::Sources {
                    self.backend.send(Cmd::Engines);
                }
            }
            Action::ShowInspector(tab) => {
                self.state.inspector_open = true;
                self.state.inspector_requested = true;
                self.state.inspector_tab = tab;
                if tab == InspectorTab::Sources {
                    self.backend.send(Cmd::Engines);
                }
            }
            Action::AddEngine(engine) => {
                let engine = engine.trim().to_ascii_lowercase();
                let valid = (2..=60).contains(&engine.len())
                    && engine.chars().all(|c| {
                        c.is_ascii_lowercase() || c.is_ascii_digit() || matches!(c, '_' | '.' | '-')
                    });
                if !valid {
                    self.state.error =
                        Some("Entrée invalide (nom de moteur ou domaine, 2 à 60 caractères).".to_string());
                    return;
                }
                if self.state.engines_draft.len() >= 10 {
                    self.state.error =
                        Some("10 sources prioritaires au maximum.".to_string());
                    return;
                }
                if !self.state.engines_draft.iter().any(|known| known == &engine) {
                    self.state.engines_draft.push(engine);
                }
            }
            Action::RemoveEngine(index) => {
                if index < self.state.engines_draft.len() {
                    self.state.engines_draft.remove(index);
                }
            }
            Action::SaveEngines => {
                self.state.engines_busy = true;
                self.state.error = None;
                self.backend
                    .send(Cmd::SaveEngines(self.state.engines_draft.clone()));
            }
            Action::RefreshQuota => self.backend.send(Cmd::Quota),
            Action::DismissError => self.state.error = None,
            Action::Preset(preset) => {
                self.state.preset = preset;
                let chosen = Some(preset);
                if self.settings.preset != chosen {
                    // Un choix explicite garde la priorité sur le mode du profil.
                    self.settings.preset = chosen;
                    let _ = self.settings.save();
                }
            }
            Action::DismissSimilar => {
                self.state.similar.clear();
                self.state.similar_dismissed = true;
            }
            Action::Back => {
                self.backend.send(Cmd::CancelStream);
                self.state.streaming = None;
                self.state.screen = Screen::Conversations;
            }
            Action::Copy(text) => {
                self.backend.copy_text(text);
                self.state.notice = Some(Notice {
                    text: "Copié.".to_string(),
                    at: Instant::now(),
                });
            }
            Action::ShowPayload(json) => self.state.payload_window = Some(json),
        }
    }

    /// Demande les préférences du profil quand aucun préréglage n'a été choisi explicitement :
    /// au démarrage (session restaurée) et après une connexion. Un échec est silencieux.
    fn apply_default_mode(&mut self) {
        if self.settings.preset.is_none() {
            self.backend.send(Cmd::Preferences);
        }
    }

    /// Fenêtre du payload envoyé au middleware : JSON indenté, texte sélectionnable, copie.
    fn payload_window(&mut self, ctx: &egui::Context, actions: &mut Vec<Action>) {
        let Some(json) = self.state.payload_window.as_ref() else {
            return;
        };
        let mut open = true;
        let mut body = json.clone();
        egui::Window::new("Payload envoyé au middleware")
            .resizable(true)
            .default_width(520.0)
            .open(&mut open)
            .show(ctx, |ui| {
                ui.add_space(theme::SPACE_XS);
                egui::ScrollArea::vertical().show(ui, |ui| {
                    ui.add(
                        egui::TextEdit::multiline(&mut body)
                            .desired_rows(14)
                            .desired_width(480.0)
                            .code_editor(),
                    );
                });
                ui.add_space(theme::SPACE_XS);
                if ui.button("Copier").clicked() {
                    actions.push(Action::Copy(json.clone()));
                }
            });
        if !open {
            self.state.payload_window = None;
        }
    }

    /// Applique un événement du fil de travail à l'état affiché.
    pub fn apply(&mut self, evt: Evt) {
        match evt {
            Evt::Done(outcome) => self.apply_outcome(outcome),
            Evt::Failed { task, message } => self.apply_failure(task, message),
            Evt::Stream { generation, message } => self.apply_stream(generation, message),
        }
    }

    fn apply_outcome(&mut self, outcome: Outcome) {
        self.state.busy = false;
        match outcome {
            Outcome::Restored { base_url, username } => {
                self.state.server_url = base_url;
                if let Some(username) = username {
                    self.state.username = username;
                }
                self.state.screen = Screen::Conversations;
                self.state.ready = true;
                self.apply_default_mode();
                self.refresh_all();
            }
            Outcome::NoSession => {
                self.state.screen = Screen::Login;
                self.state.ready = true;
            }
            Outcome::Logged(login) => {
                self.state.error = None;
                self.state.screen = Screen::Conversations;
                self.state.ready = true;
                self.state.notice = Some(Notice {
                    text: if login.trusted_device {
                        "Connexion établie : cet appareil est enregistré comme appareil de confiance."
                            .to_string()
                    } else {
                        "Connexion établie : la session expirera sans renouvellement.".to_string()
                    },
                    at: Instant::now(),
                });
                self.settings.username = self.state.username.clone();
                let _ = self.settings.save();
                self.apply_default_mode();
                self.refresh_all();
            }
            Outcome::LoggedOut => {
                let server_url = self.state.server_url.clone();
                let username = self.state.username.clone();
                let preset = self.state.preset;
                let trust_device = self.state.trust_device;
                self.state = AppState::new();
                self.state.server_url = server_url;
                self.state.username = username;
                self.state.preset = preset;
                self.state.trust_device = trust_device;
                self.state.ready = true;
                self.state.notice = Some(Notice {
                    text: "Déconnecté.".to_string(),
                    at: Instant::now(),
                });
            }
            Outcome::Conversations {
                archived,
                conversations,
            } => {
                let mut sorted = conversations;
                sorted.sort_by(|left, right| right.updated_at.cmp(&left.updated_at));
                if archived {
                    self.state.archived = sorted;
                } else {
                    let auto_open = self.state.selected.is_none();
                    self.state.conversations = sorted;
                    if auto_open {
                        if let Some(first) = self.state.conversations.first() {
                            let id = first.id;
                            self.state.selected = Some(id);
                            self.backend.send(Cmd::Open(id));
                        }
                    }
                }
            }
            Outcome::Created(conversation) => {
                let id = conversation.id;
                self.state.notice = Some(Notice {
                    text: "Nouvelle conversation créée.".to_string(),
                    at: Instant::now(),
                });
                self.backend.send(Cmd::Conversations { archived: false });
                self.state.selected = Some(id);
                self.state.title = conversation.title;
                self.state.messages.clear();
                self.state.screen = Screen::Chat;
                self.backend.send(Cmd::Open(id));
            }
            Outcome::Opened(detail) => {
                let id = detail.conversation.id;
                if self.state.selected != Some(id) {
                    return;
                }
                self.state.title = detail.conversation.title.clone();
                let running = detail.running_assistant().map(|message| message.id);
                self.state.messages = detail.messages;
                self.state.screen = Screen::Chat;
                if let Some(message_id) = running {
                    // Ré-attachement au flux d'une génération déjà lancée : rien n'est déclenché.
                    self.backend.send(Cmd::Attach {
                        conversation_id: id,
                        message_id,
                    });
                }
            }
            Outcome::Archived(conversation) => {
                self.state.notice = Some(Notice {
                    text: if conversation.archived {
                        "Conversation archivée.".to_string()
                    } else {
                        "Conversation désarchivée.".to_string()
                    },
                    at: Instant::now(),
                });
                self.backend.send(Cmd::Conversations { archived: false });
                self.backend.send(Cmd::Conversations { archived: true });
            }
            Outcome::Deleted(id) => {
                self.state.notice = Some(Notice {
                    text: "Conversation supprimée.".to_string(),
                    at: Instant::now(),
                });
                if self.state.selected == Some(id) {
                    self.state.selected = None;
                    self.state.title.clear();
                    self.state.messages.clear();
                    self.state.streaming = None;
                    self.state.screen = Screen::Conversations;
                }
                self.backend.send(Cmd::Conversations { archived: false });
                self.backend.send(Cmd::Conversations { archived: true });
            }
            Outcome::Quota(quota) => self.state.quota = Some(quota),
            Outcome::Preferences(prefs) => {
                // Un préréglage explicitement choisi par l'opérateur n'est jamais écrasé.
                if self.settings.preset.is_none() {
                    if let Ok(preset) = prefs.default_mode.parse::<Preset>() {
                        self.state.preset = preset;
                    }
                }
            }
            Outcome::Engines(engines) => {
                self.state.engines = engines.engines.clone();
                self.state.engines_draft = engines.engines;
            }
            Outcome::EnginesSaved(engines) => {
                self.state.engines_busy = false;
                self.state.engines = engines.engines.clone();
                self.state.engines_draft = engines.engines;
                self.state.notice = Some(Notice {
                    text: "Sources prioritaires enregistrées.".to_string(),
                    at: Instant::now(),
                });
            }
            Outcome::Similar(conversations) => {
                if !self.state.similar_dismissed {
                    self.state.similar = conversations;
                }
            }
            Outcome::Stopped => {
                self.state.notice = Some(Notice {
                    text: "Arrêt de la génération demandé.".to_string(),
                    at: Instant::now(),
                });
            }
        }
    }

    fn apply_failure(&mut self, task: Task, message: String) {
        self.state.busy = false;
        self.state.engines_busy = false;
        match task {
            // Le quota, les préférences et les suggestions sont informatifs : un échec ne doit
            // pas masquer le chat.
            Task::Quota | Task::Preferences | Task::Similar => {}
            Task::Restore => {
                self.state.screen = Screen::Login;
                self.state.ready = true;
            }
            Task::Login => {
                self.state.screen = Screen::Login;
                self.state.error = Some(message);
            }
            _ => self.state.error = Some(message),
        }
    }

    fn apply_stream(&mut self, generation: u64, message: StreamMsg) {
        if let StreamMsg::Started { conversation_id } = message {
            self.state.generation = generation;
            self.state.streaming = Some(Streaming::new(generation, conversation_id));
            return;
        }
        let Some(streaming) = self.state.streaming.as_mut() else {
            return;
        };
        if streaming.generation != generation {
            return;
        }
        let end = update_streaming(streaming, message);
        match end {
            None => {}
            Some(End::Done {
                message_id,
                content,
                sources,
                payload,
            }) => self.finish_assistant(message_id, content, sources, "done", None, payload),
            Some(End::Stopped {
                message_id,
                content,
                payload,
            }) => self.finish_assistant(message_id, content, Vec::new(), "stopped", None, payload),
            Some(End::Error {
                message_id,
                message,
            }) => {
                self.state.error = Some(message.clone());
                self.finish_assistant(
                    message_id,
                    String::new(),
                    Vec::new(),
                    "error",
                    Some(message),
                    None,
                );
            }
            Some(End::Interrupted(message)) => {
                self.state.error = Some(format!("Flux interrompu : {message}"));
                self.state.streaming = None;
                self.backend.send(Cmd::Conversations { archived: false });
            }
            Some(End::Cancelled) => self.state.streaming = None,
        }
    }

    /// Remplace le message assistant en cours par son état final.
    fn finish_assistant(
        &mut self,
        id: i64,
        content: String,
        sources: Vec<Source>,
        status: &str,
        error: Option<String>,
        payload: Option<serde_json::Value>,
    ) {
        let streaming = self.state.streaming.take();
        let content = if content.is_empty() {
            streaming
                .as_ref()
                .map(|streaming| streaming.text.clone())
                .unwrap_or_default()
        } else {
            content
        };
        if !content.is_empty() || error.is_some() {
            let (mode, level) = self.state.last_request_parts();
            let sources = if sources.is_empty() {
                streaming
                    .as_ref()
                    .map(|streaming| streaming.sources.clone())
                    .unwrap_or_default()
            } else {
                sources
            };
            let message = Message {
                id,
                role: "assistant".to_string(),
                content,
                mode: mode.as_str().to_string(),
                level: level.as_str().to_string(),
                status: status.to_string(),
                error,
                sources: if sources.is_empty() {
                    None
                } else {
                    Some(sources)
                },
                created_at: String::new(),
                payload,
            };
            match self
                .state
                .messages
                .iter()
                .position(|known| known.role == "assistant" && known.id != 0 && known.id == id)
            {
                Some(index) => self.state.messages[index] = message,
                None => self.state.messages.push(message),
            }
        }
        self.backend.send(Cmd::Conversations { archived: false });
        self.backend.send(Cmd::Quota);
    }

    /// Recharge listes, quota et sources prioritaires après une connexion.
    fn refresh_all(&mut self) {
        self.backend.send(Cmd::Conversations { archived: false });
        self.backend.send(Cmd::Conversations { archived: true });
        self.backend.send(Cmd::Quota);
        self.backend.send(Cmd::Engines);
    }
}

impl eframe::App for GuiApp {
    fn update(&mut self, ctx: &egui::Context, _frame: &mut eframe::Frame) {
        // Fermeture de la fenêtre : une génération en cours (ou à venir) doit survivre, la fenêtre
        // est donc seulement cachée — le processus continue en tâche de fond, avec le plateau quand
        // il est disponible et une notification à la fin de la génération. Seule la sortie demandée
        // par l'élément « Quitter » du plateau termine réellement le processus.
        // eframe 0.32 n'expose pas de crochet de fermeture : la demande est annulée ici même.
        if ctx.input(|i| i.viewport().close_requested()) {
            if !crate::notify::QUIT_REQUESTED.load(std::sync::atomic::Ordering::Relaxed) {
                crate::notify::WINDOW_HIDDEN.store(true, std::sync::atomic::Ordering::Relaxed);
                ctx.send_viewport_cmd(egui::ViewportCommand::CancelClose);
                ctx.send_viewport_cmd(egui::ViewportCommand::Visible(false));
            }
        }
        self.ui(ctx);
    }
}

/// Issue d'un flux SSE traduite en état final.
enum End {
    Done {
        message_id: i64,
        content: String,
        sources: Vec<Source>,
        payload: Option<serde_json::Value>,
    },
    Stopped {
        message_id: i64,
        content: String,
        payload: Option<serde_json::Value>,
    },
    Error {
        message_id: i64,
        message: String,
    },
    Interrupted(String),
    Cancelled,
}

/// Applique une trame non initiale à une génération en cours et rend son éventuelle issue.
fn update_streaming(streaming: &mut Streaming, message: StreamMsg) -> Option<End> {
    let message_id = |value: Option<i64>| value.or(streaming.message_id).unwrap_or(0);
    match message {
        StreamMsg::Started { .. } => None,
        StreamMsg::Created {
            message_id: created,
        } => {
            streaming.message_id = created;
            None
        }
        StreamMsg::Notice { message } => {
            // Purement informatif : affiché en tête de la réponse en cours, rien d'autre.
            streaming.notice = Some(message);
            None
        }
        StreamMsg::Stage {
            message,
            progress,
            eta_seconds,
            ..
        } => {
            // Le suivi est désormais monoligne : seule la dernière étape est affichée.
            streaming.stage_label = Some(message);
            streaming.track_progress(progress, eta_seconds);
            None
        }
        StreamMsg::Links { links } => {
            streaming.push_links(links);
            None
        }
        StreamMsg::Token {
            text,
            progress,
            eta_seconds,
        } => {
            streaming.text.push_str(&text);
            streaming.track_progress(progress, eta_seconds);
            None
        }
        StreamMsg::Waiting {
            message,
            retry_seconds,
        } => {
            streaming.set_waiting(message, retry_seconds);
            None
        }
        StreamMsg::Done {
            message_id: value,
            content,
            sources,
            payload,
        } => Some(End::Done {
            message_id: message_id(value),
            content,
            sources,
            payload,
        }),
        StreamMsg::Stopped {
            message_id: value,
            content,
            payload,
        } => Some(End::Stopped {
            message_id: message_id(value),
            content,
            payload,
        }),
        StreamMsg::Error {
            message_id: value,
            message,
        } => Some(End::Error {
            message_id: message_id(value),
            message,
        }),
        StreamMsg::Interrupted { message } => Some(End::Interrupted(message)),
        StreamMsg::Cancelled => Some(End::Cancelled),
    }
}
