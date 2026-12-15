//! État de l'interface, indépendant d'egui : les écrans ne font que le dessiner, et les intentions
//! de l'opérateur sont décrites par [`Action`]. Ce découpage rend les transitions testables sans
//! fenêtre.

use std::collections::HashSet;
use std::time::Instant;

use minichat_core::{Conversation, Message, Preset, Quota, SimilarConversation, Source};

/// Les trois préréglages du composeur web (niveau local fusionné), dans son ordre d'affichage.
pub const PRESETS: [Preset; 3] = [Preset::Local, Preset::Assistant, Preset::Pro];

/// Écran courant. En fenêtre large, la liste et la conversation cohabitent : `Chat` ne sert qu'à la
/// disposition empilée.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Screen {
    Login,
    Conversations,
    Chat,
}

/// Section mise en avant dans le panneau d'inspection de droite.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum InspectorTab {
    /// Sources prioritaires et leur gestion.
    Sources,
    /// Mode de génération et état de la recherche en cours.
    Recherche,
}

/// Intention émise par un écran.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Action {
    Login,
    Logout,
    Refresh,
    ToggleArchived,
    Create,
    Open(i64),
    Archive { id: i64, archived: bool },
    AskDelete(i64),
    ConfirmDelete,
    DismissDialog,
    Send,
    Retry(i64),
    Stop,
    AddEngine(String),
    RemoveEngine(usize),
    SaveEngines,
    RefreshQuota,
    DismissSimilar,
    DismissError,
    /// Choix du préréglage du composeur, mémorisé comme le `localStorage` du web.
    Preset(Preset),
    /// Affiche ou masque le panneau d'inspection de droite.
    ToggleInspector,
    /// Ouvre le panneau d'inspection sur une section donnée.
    ShowInspector(InspectorTab),
    Back,
    /// Copie un texte brut dans le presse-papiers (contenu d'un message ou payload).
    Copy(String),
    /// Ouvre la fenêtre du payload envoyé au middleware, avec le JSON indenté en argument.
    ShowPayload(String),
}

/// Génération en cours d'affichage.
#[derive(Debug, Clone)]
pub struct Streaming {
    pub generation: u64,
    pub conversation_id: i64,
    pub message_id: Option<i64>,
    pub text: String,
    /// Dernière étape annoncée par le serveur (libellé de la ligne de suivi unique).
    /// Message d'information du serveur (trame `notice`), affiché en tête de la réponse en cours.
    pub notice: Option<String>,
    pub stage_label: Option<String>,
    pub progress: f32,
    /// Dernière valeur annoncée par le serveur, avant lissage.
    pub raw_progress: i64,
    pub eta_seconds: Option<i64>,
    pub started: Instant,
    pub sources: Vec<Source>,
    pub waiting: Option<String>,
}

impl Streaming {
    pub fn new(generation: u64, conversation_id: i64) -> Self {
        Self {
            generation,
            conversation_id,
            message_id: None,
            text: String::new(),
            notice: None,
            stage_label: None,
            progress: 0.0,
            raw_progress: 0,
            eta_seconds: None,
            started: Instant::now(),
            sources: Vec::new(),
            waiting: None,
        }
    }

    /// Enregistre une annonce de progression : la barre reste monotone et lissée.
    /// Message d'attente d'une relance automatique, avec le délai annoncé.
    pub fn set_waiting(&mut self, message: String, retry_seconds: i64) {
        self.waiting = Some(if retry_seconds > 0 {
            format!("{message} (nouvelle tentative dans {retry_seconds} s)")
        } else {
            message
        });
    }

    pub fn track_progress(&mut self, raw: i64, eta_seconds: Option<i64>) {
        self.progress = crate::format::smoothed_progress(Some(self.progress), raw);
        self.raw_progress = raw.clamp(0, 100);
        if eta_seconds.is_some() {
            self.eta_seconds = eta_seconds;
        }
    }

    /// Secondes écoulées depuis l'ouverture du flux.
    pub fn elapsed_seconds(&self) -> i64 {
        self.started.elapsed().as_secs() as i64
    }

    /// Phase lisible, déduite de ce que le flux a réellement produit jusqu'ici.
    pub fn phase_label(&self) -> &'static str {
        if !self.text.is_empty() {
            "Rédaction en cours"
        } else if !self.sources.is_empty() {
            "Recherche en cours"
        } else {
            "Démarrage…"
        }
    }

    /// Ligne de suivi unique : étape courante (annoncée par le serveur ou phase déduite)
    /// combinée avec la progression lissée, ex. « Recherche web… · 42 % · reste ~8 s ».
    pub fn status_line(&self) -> String {
        let mut line = match self.stage_label.as_ref() {
            Some(stage) if !stage.is_empty() => format!("{stage}…"),
            _ => self.phase_label().to_string(),
        };
        if self.raw_progress > 0 {
            line.push_str(" · ");
            line.push_str(&crate::format::progress_label(
                self.raw_progress,
                self.eta_seconds,
                self.elapsed_seconds(),
            ));
        }
        line
    }

    pub fn push_links(&mut self, links: Vec<Source>) {
        for source in links {
            if !self.sources.iter().any(|known| known.url == source.url) {
                self.sources.push(source);
            }
        }
    }
}

/// Bandeau d'information éphémère (toast du minichat web).
#[derive(Debug, Clone)]
pub struct Notice {
    pub text: String,
    pub at: Instant,
}

/// État complet de l'application.
pub struct AppState {
    pub screen: Screen,
    /// Vrai quand la fenêtre est assez large pour afficher liste et conversation côte à côte.
    pub wide: bool,
    pub server_url: String,
    pub username: String,
    pub password: String,
    pub trust_device: bool,
    pub device_name: String,
    pub busy: bool,
    pub error: Option<String>,
    pub notice: Option<Notice>,
    pub conversations: Vec<Conversation>,
    pub archived: Vec<Conversation>,
    pub showing_archived: bool,
    /// Filtre de saisie du volet des conversations (filtrage local, aucun appel réseau).
    pub search: String,
    /// Vrai quand le panneau d'inspection de droite est déplié.
    pub inspector_open: bool,
    /// Vrai dès que l'opérateur a demandé le panneau : en fenêtre étroite, le tiroir superposé
    /// n'apparaît qu'après cette demande, jamais au lancement.
    pub inspector_requested: bool,
    /// Section mise en avant dans le panneau d'inspection.
    pub inspector_tab: InspectorTab,
    /// Vrai quand le fil doit suivre la fin du flux ; faux quand l'opérateur relit plus haut.
    pub follow_bottom: bool,
    pub selected: Option<i64>,
    pub title: String,
    pub messages: Vec<Message>,
    /// Identifiants de messages dont les sources sont dépliées ; repliées par défaut.
    /// La bulle en cours de génération utilise la clé négative `-(generation)`.
    pub sources_open: HashSet<i64>,
    /// JSON indenté du payload affiché dans la fenêtre dédiée, s'il est ouvert.
    pub payload_window: Option<String>,
    pub streaming: Option<Streaming>,
    pub draft: String,
    pub preset: Preset,
    pub quota: Option<Quota>,
    pub engines: Vec<String>,
    pub engines_draft: Vec<String>,
    /// Saisie en cours dans le champ « Ajouter un moteur ».
    pub engines_input: String,
    pub engines_busy: bool,
    pub similar: Vec<SimilarConversation>,
    pub similar_dismissed: bool,
    pub confirm_delete: Option<i64>,
    /// Génération affichée : les trames d'un flux abandonné sont ignorées.
    pub generation: u64,
    /// Vrai dès que la session enregistrée a été vérifiée : l'écran de connexion peut s'afficher.
    pub ready: bool,
}

impl Default for AppState {
    fn default() -> Self {
        Self::new()
    }
}

impl AppState {
    pub fn new() -> Self {
        Self {
            screen: Screen::Login,
            wide: false,
            server_url: crate::settings::DEFAULT_SERVER_URL.to_string(),
            username: String::new(),
            password: String::new(),
            trust_device: true,
            device_name: String::new(),
            busy: false,
            error: None,
            notice: None,
            conversations: Vec::new(),
            archived: Vec::new(),
            showing_archived: false,
            search: String::new(),
            inspector_open: true,
            inspector_requested: false,
            inspector_tab: InspectorTab::Recherche,
            follow_bottom: true,
            selected: None,
            title: String::new(),
            messages: Vec::new(),
            sources_open: HashSet::new(),
            payload_window: None,
            streaming: None,
            draft: String::new(),
            preset: Preset::Local,
            quota: None,
            engines: Vec::new(),
            engines_draft: Vec::new(),
            engines_input: String::new(),
            engines_busy: false,
            similar: Vec::new(),
            similar_dismissed: false,
            confirm_delete: None,
            generation: 0,
            ready: false,
        }
    }

    /// Conversations de l'onglet courant, triées par activité décroissante.
    pub fn visible_conversations(&self) -> &[Conversation] {
        if self.showing_archived {
            &self.archived
        } else {
            &self.conversations
        }
    }

    /// Conversations de l'onglet courant restreintes par le filtre de saisie du volet.
    ///
    /// Le filtrage est local : il ne déclenche aucune commande et ne modifie donc pas la liste
    /// détenue par le cœur.
    pub fn filtered_conversations(&self) -> Vec<Conversation> {
        let needle = self.search.trim().to_lowercase();
        let visible = self.visible_conversations();
        if needle.is_empty() {
            return visible.to_vec();
        }
        visible
            .iter()
            .filter(|conversation| matches(&needle, conversation))
            .cloned()
            .collect()
    }

    /// Sources de la dernière réponse assistée, telles que le serveur les a renvoyées.
    pub fn last_assistant_sources(&self) -> Option<&[Source]> {
        self.messages
            .iter()
            .rev()
            .find(|message| message.role == "assistant")
            .and_then(|message| message.sources.as_deref())
    }

    /// Conversation ouverte, si elle figure encore dans la liste.
    pub fn selected_conversation(&self) -> Option<&Conversation> {
        let id = self.selected?;
        self.conversations
            .iter()
            .chain(self.archived.iter())
            .find(|conversation| conversation.id == id)
    }

    /// Titre affiché dans l'en-tête : « Sans titre » pour une conversation vide, comme le web.
    pub fn title_or_placeholder(&self) -> String {
        if self.title.trim().is_empty() {
            "Sans titre".to_string()
        } else {
            self.title.clone()
        }
    }

    /// Vrai si la génération en cours concerne la conversation ouverte.
    pub fn streaming_here(&self) -> bool {
        matches!(
            (&self.streaming, self.selected),
            (Some(streaming), Some(selected)) if streaming.conversation_id == selected
        )
    }

    /// Préréglages du composeur, dans l'ordre du minichat web.
    pub fn presets(&self) -> &'static [Preset] {
        &PRESETS
    }

    /// Conversation connue, quel que soit l'onglet.
    pub fn conversation(&self, id: i64) -> Option<&Conversation> {
        self.conversations
            .iter()
            .chain(self.archived.iter())
            .find(|conversation| conversation.id == id)
    }

    /// Mode et niveau de la dernière demande de l'utilisateur, pour étiqueter la réponse.
    pub fn last_request_parts(&self) -> (minichat_core::Mode, minichat_core::Level) {
        self.messages
            .iter()
            .rev()
            .find(|message| message.role == "user")
            .and_then(|message| {
                let mode = message.mode.parse().ok()?;
                let level = message.level.parse().ok()?;
                Some((mode, level))
            })
            .unwrap_or_else(|| self.preset.parts())
    }
}

/// Vrai si le titre ou l'aperçu de la conversation contient le filtre (déjà en minuscules).
fn matches(needle: &str, conversation: &Conversation) -> bool {
    conversation.title.to_lowercase().contains(needle)
        || conversation
            .last_message_preview
            .as_deref()
            .is_some_and(|preview| preview.to_lowercase().contains(needle))
}

