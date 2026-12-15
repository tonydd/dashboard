//! Tests d'intégration headless de l'interface graphique.
//!
//! Tout se passe sans fenêtre : les écrans sont dessinés dans un [`egui::Context`] par défaut,
//! les intentions passent par [`Action`] et les événements du fil de travail par [`Evt`].
//! La passerelle [`Backend::inert`] absorbe toutes les commandes : aucun réseau, aucun disque
//! (hors le répertoire de configuration, redirigé vers le répertoire temporaire par [`isoler_config`]).

use eframe::egui;
use minichat_core::{Conversation, Message, Source};
use minichat_gui::app::GuiApp;
use minichat_gui::backend::{Backend, Evt, Outcome, StreamMsg, Task};
use minichat_gui::settings::Settings;
use minichat_gui::state::{Action, AppState, Screen, Streaming};

/// Redirige la configuration du cœur vers le répertoire temporaire, pour ne jamais toucher la
/// configuration réelle de l'opérateur (les actions `Login` et `Preset` écrivent des préférences).
fn isoler_config() {
    std::env::set_var(
        "MINICHAT_CONFIG_DIR",
        std::env::temp_dir().join("minichat-gui-tests"),
    );
}

/// Application prête pour un test : passerelle inerte, aucun accès réseau.
fn app_avec_etat(state: AppState) -> GuiApp {
    GuiApp::with_state(state, Backend::inert(), Settings::default())
}

/// Une image headless complète à la largeur donnée.
fn rendre(app: &mut GuiApp, largeur: f32, hauteur: f32) {
    let ctx = egui::Context::default();
    let mut input = egui::RawInput::default();
    input.screen_rect = Some(egui::Rect::from_min_size(
        egui::Pos2::ZERO,
        egui::vec2(largeur, hauteur),
    ));
    let _output = ctx.run(input, |ctx| app.ui(ctx));
}

/// Conversation de test, avec dates au format triable lexicographiquement (ISO 8601).
fn conversation(id: i64, updated_at: &str) -> Conversation {
    Conversation {
        id,
        title: format!("Conversation {id}"),
        archived: false,
        created_at: updated_at.to_string(),
        updated_at: updated_at.to_string(),
        last_message_preview: None,
    }
}

/// Message de test.
fn message(id: i64, role: &str, content: &str) -> Message {
    Message {
        id,
        role: role.to_string(),
        content: content.to_string(),
        mode: "local".to_string(),
        level: "standard".to_string(),
        status: "done".to_string(),
        error: None,
        sources: None,
        created_at: String::new(),
        payload: None,
    }
}

/// État conversation ouverte, prêt à afficher le chat.
fn etat_chat_ouvert() -> AppState {
    let mut state = AppState::new();
    state.screen = Screen::Conversations;
    state.selected = Some(7);
    state.title = "Conversation 7".to_string();
    state
}

// ---------------------------------------------------------------------------
// 1 à 4 : rendu headless, sans panique, aux différentes dispositions.
// ---------------------------------------------------------------------------

/// 1. L'écran de connexion se dessine dans un contexte headless et produit des formes.
#[test]
fn rendu_ecran_de_connexion_produit_des_formes() {
    isoler_config();
    let mut app = app_avec_etat(AppState::new()); // screen = Login par défaut
    let ctx = egui::Context::default();
    let mut input = egui::RawInput::default();
    input.screen_rect = Some(egui::Rect::from_min_size(
        egui::Pos2::ZERO,
        egui::vec2(1000.0, 800.0),
    ));
    let output = ctx.run(input, |ctx| app.ui(ctx));
    assert!(
        !output.shapes.is_empty(),
        "l'écran de connexion doit produire au moins une forme dessinée"
    );
}

/// 2. Disposition large (1200 pt) : liste + conversation côte à côte, assistant en markdown,
///    rendu sans panique.
#[test]
fn rendu_disposition_large_sans_panique() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.messages = vec![
        message(1, "user", "Explique-moi les itérateurs en Rust."),
        message(
            2,
            "assistant",
            "# Itérateurs\n\nUn **itérateur** est paresseux :\n\n- `map` transforme,\n- `filter` filtre,\n- `collect` matérialise.\n\n```rust\nlet somme: i32 = (1..=10).sum();\n```\n",
        ),
    ];
    let mut app = app_avec_etat(state);
    rendre(&mut app, 1200.0, 900.0);
    assert!(app.state.wide, "1200 pt doit activer la disposition large");
}

/// 3. Disposition étroite (480 pt) : d'abord la liste, puis l'écran `Chat` empilé, sans panique.
#[test]
fn rendu_disposition_etroite_sans_panique() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.conversations = vec![conversation(7, "2025-01-01T10:00:00Z")];
    state.messages = vec![message(1, "user", "Bonjour."), message(2, "assistant", "Salut !")];
    let mut app = app_avec_etat(state);
    rendre(&mut app, 480.0, 800.0);
    assert!(!app.state.wide, "480 pt doit garder la disposition étroite");
    assert_eq!(app.state.screen, Screen::Conversations);

    // Passage à l'écran empilé : le chat doit aussi se dessiner sans panique.
    app.state.screen = Screen::Chat;
    rendre(&mut app, 480.0, 800.0);
}

/// 4. Génération en cours : étapes, texte accumulé et sources se dessinent sans panique.
#[test]
fn rendu_generation_en_cours_sans_panique() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.screen = Screen::Chat;
    let mut streaming = Streaming::new(1, 7);
    streaming.stage_label = Some("Recherche web".to_string());
    streaming.push_links(vec![Source {
        id: Some(1),
        title: "Documentation Rust".to_string(),
        url: "https://doc.rust-lang.org".to_string(),
    }]);
    streaming.track_progress(40, Some(12));
    streaming.text.push_str("Voici le début de la réponse…");
    state.streaming = Some(streaming);
    let mut app = app_avec_etat(state);
    rendre(&mut app, 1000.0, 800.0);
}

// ---------------------------------------------------------------------------
// 5 et suivantes : machine à états, sans rendu.
// ---------------------------------------------------------------------------

/// 5. Envoi : un brouillon valide produit un message utilisateur optimiste et vide le brouillon ;
///    un brouillon vide renseigne l'erreur et n'ajoute rien.
#[test]
fn envoi_brouillon_valide_et_vide() {
    isoler_config();
    // Brouillon valide : message optimiste + brouillon vidé.
    let mut state = etat_chat_ouvert();
    state.draft = "  Bonjour le minichat  ".to_string();
    let mut app = app_avec_etat(state);
    app.dispatch(Action::Send);
    assert_eq!(app.state.messages.len(), 1);
    assert_eq!(app.state.messages[0].role, "user");
    assert_eq!(app.state.messages[0].content, "Bonjour le minichat");
    assert!(app.state.draft.is_empty());
    assert!(app.state.error.is_none());

    // Brouillon vide : erreur, aucun message ajouté.
    app.state.draft.clear();
    app.dispatch(Action::Send);
    assert!(app.state.error.is_some(), "un brouillon vide doit renseigner state.error");
    assert_eq!(app.state.messages.len(), 1, "aucun message ne doit être ajouté");
}

/// 6. Flux complet : `Started` crée le streaming, `Token` accumule, `Done` ajoute le message
///    assistant et referme le flux.
#[test]
fn flux_started_token_done() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.messages = vec![message(1, "user", "Salut.")];
    let mut app = app_avec_etat(state);

    app.apply(Evt::Stream {
        generation: 1,
        message: StreamMsg::Started { conversation_id: 7 },
    });
    assert!(app.state.streaming.is_some(), "`Started` doit créer state.streaming");

    app.apply(Evt::Stream {
        generation: 1,
        message: StreamMsg::Token {
            text: "Sal".to_string(),
            progress: 10,
            eta_seconds: Some(5),
        },
    });
    assert_eq!(
        app.state.streaming.as_ref().map(|s| s.text.as_str()),
        Some("Sal")
    );

    app.apply(Evt::Stream {
        generation: 1,
        message: StreamMsg::Done {
            message_id: Some(42),
            content: "Salut".to_string(),
            sources: vec![],
            payload: None,
        },
    });
    assert!(app.state.streaming.is_none(), "`Done` doit refermer le flux");
    let assistant = app
        .state
        .messages
        .iter()
        .find(|m| m.role == "assistant")
        .expect("le message assistant final doit être ajouté aux messages");
    assert_eq!(assistant.id, 42);
    assert_eq!(assistant.content, "Salut");
    assert_eq!(assistant.status, "done");
}

/// 7. Trames périmées : un flux de génération supérieure ne touche pas les messages du flux courant.
#[test]
fn trames_de_generation_perimees_ignorees() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());
    app.apply(Evt::Stream {
        generation: 1,
        message: StreamMsg::Started { conversation_id: 7 },
    });
    app.apply(Evt::Stream {
        generation: 1,
        message: StreamMsg::Token {
            text: "en cours".to_string(),
            progress: 10,
            eta_seconds: None,
        },
    });
    let avant = app.state.messages.len();

    // Trame terminale d'une génération plus récente : ignorée.
    app.apply(Evt::Stream {
        generation: 2,
        message: StreamMsg::Done {
            message_id: Some(99),
            content: "hors d'âge".to_string(),
            sources: vec![],
            payload: None,
        },
    });
    assert_eq!(app.state.messages.len(), avant, "les trames périmées ne doivent rien ajouter");
    assert!(
        app.state.messages.iter().all(|m| m.id != 99),
        "le message de la génération périmée ne doit pas apparaître"
    );
}

/// 8. Échecs silencieux : l'échec du quota ne dérange pas l'écran, celui d'une ouverture si.
#[test]
fn echecs_silencieux_et_verboeux() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());

    app.apply(Evt::Failed {
        task: Task::Quota,
        message: "boom".to_string(),
    });
    assert!(
        app.state.error.is_none(),
        "un échec de quota doit rester silencieux"
    );

    app.apply(Evt::Failed {
        task: Task::Open,
        message: "boom".to_string(),
    });
    assert_eq!(
        app.state.error.as_deref(),
        Some("boom"),
        "un échec d'ouverture doit renseigner state.error"
    );
}

/// 9. Liste reçue : tri par activité décroissante, puis ouverture automatique de la plus récente —
///    la conversation est sélectionnée avant l'envoi de la commande, sinon sa réponse serait
///    ignorée (voir `Outcome::Opened`).
#[test]
fn liste_triee_par_activite_decroissante() {
    isoler_config();
    let mut app = app_avec_etat(AppState::new());
    let ancienne = conversation(1, "2024-01-01T00:00:00Z");
    let recente = conversation(2, "2025-06-01T00:00:00Z");

    app.apply(Evt::Done(Outcome::Conversations {
        archived: false,
        conversations: vec![ancienne, recente],
    }));

    let ids: Vec<i64> = app.state.conversations.iter().map(|c| c.id).collect();
    assert_eq!(ids, vec![2, 1], "les conversations doivent être triées par updated_at décroissant");
    // L'ouverture automatique sélectionne la conversation la plus récente.
    assert_eq!(app.state.selected, Some(2));
}

/// 10. Arrêt sans identifiant de message : le flux local est refermé, avec un bandeau précisant
///     que la génération se poursuit côté serveur.
#[test]
fn arret_sans_identifiant_de_message() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());
    app.state.streaming = Some(Streaming::new(1, 7));
    assert!(app.state.streaming.as_ref().unwrap().message_id.is_none());

    app.dispatch(Action::Stop);
    assert!(app.state.streaming.is_none(), "le flux local doit être refermé");
    let notice = app
        .state
        .notice
        .as_ref()
        .expect("un bandeau doit expliquer l'arrêt anticipé");
    assert!(
        notice.text.contains("la génération se poursuit côté serveur."),
        "bandeau inattendu : {:?}", notice.text
    );
}

// ---------------------------------------------------------------------------
// Payload, copie et repli des sources.
// ---------------------------------------------------------------------------

/// La trame `Done` propage le payload du middleware jusqu'au message assistant finalisé.
#[test]
fn done_propage_le_payload_du_middleware() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.messages = vec![message(1, "user", "Salut.")];
    let mut app = app_avec_etat(state);

    app.apply(Evt::Stream {
        generation: 1,
        message: StreamMsg::Started { conversation_id: 7 },
    });
    app.apply(Evt::Stream {
        generation: 1,
        message: StreamMsg::Done {
            message_id: Some(42),
            content: "Réponse".to_string(),
            sources: vec![],
            payload: Some(serde_json::json!({"model": "local:standard"})),
        },
    });

    let assistant = app
        .state
        .messages
        .iter()
        .find(|m| m.role == "assistant")
        .expect("le message assistant final doit exister");
    assert_eq!(
        assistant.payload,
        Some(serde_json::json!({"model": "local:standard"})),
        "le payload de la trame Done doit être porté par le message final"
    );
}

/// `ShowPayload` ouvre la fenêtre du payload, avec le JSON indenté.
#[test]
fn show_payload_ouvre_la_fenetre_du_json() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());
    assert!(app.state.payload_window.is_none());

    app.dispatch(Action::ShowPayload("{\n  \"a\": 1\n}".to_string()));
    assert_eq!(
        app.state.payload_window.as_deref(),
        Some("{\n  \"a\": 1\n}"),
        "ShowPayload doit renseigner la fenêtre du payload"
    );

    // Le rendu avec la fenêtre ouverte ne doit pas paniquer.
    rendre(&mut app, 1280.0, 900.0);
}

/// `Copy` copie le texte (via le contexte egui) et affiche un retour discret.
#[test]
fn copy_affiche_un_retour_discret() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());

    app.dispatch(Action::Copy("Texte à copier".to_string()));
    let notice = app
        .state
        .notice
        .as_ref()
        .expect("une copie doit produire un retour discret");
    assert!(
        notice.text.contains("Copié"),
        "bandeau inattendu : {:?}",
        notice.text
    );
}

/// Les sources d'une réponse sont repliées par défaut : le rendu n'ouvre rien tout seul.
#[test]
fn sources_repliees_par_defaut() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    let mut assistant = message(2, "assistant", "Réponse avec sources.");
    assistant.sources = Some(vec![Source {
        id: Some(1),
        title: "Documentation Rust".to_string(),
        url: "https://doc.rust-lang.org".to_string(),
    }]);
    state.messages = vec![message(1, "user", "Question."), assistant];
    let mut app = app_avec_etat(state);

    assert!(
        app.state.sources_open.is_empty(),
        "aucune source ne doit être dépliée au départ"
    );
    rendre(&mut app, 1280.0, 900.0);
    assert!(
        app.state.sources_open.is_empty(),
        "le rendu ne doit pas déplier les sources tout seul"
    );
}

/// Le mode par défaut du profil s'applique seulement si aucun preset n'a été choisi
/// explicitement (settings.preset = None).
#[test]
fn preferences_appliquent_le_mode_par_defaut_du_profil() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());

    app.apply(Evt::Done(Outcome::Preferences(
        minichat_core::ChatPreferences {
            default_mode: "local:deep".to_string(),
            ..minichat_core::ChatPreferences::default()
        },
    )));
    assert_eq!(
        app.state.preset,
        minichat_core::Preset::Local,
        "le mode par défaut du profil doit devenir le préréglage actif"
    );
}
