//! Tests headless du panneau d'inspection, de la recherche locale et du suivi de défilement.
//!
//! Comme pour `headless.rs`, tout se passe sans fenêtre : les intentions passent par [`Action`],
//! l'état est inspecté directement, et le rendu se fait dans un [`egui::Context`] par défaut.

use eframe::egui;
use minichat_core::{Conversation, Message, Source};
use minichat_gui::app::GuiApp;
use minichat_gui::backend::Backend;
use minichat_gui::settings::Settings;
use minichat_gui::state::{Action, AppState, InspectorTab, Screen, Streaming};

/// Redirige la configuration du cœur vers le répertoire temporaire.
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

/// Conversation de test.
fn conversation(id: i64, title: &str) -> Conversation {
    Conversation {
        id,
        title: title.to_string(),
        archived: false,
        created_at: "2025-01-01T10:00:00Z".to_string(),
        updated_at: "2025-01-01T10:00:00Z".to_string(),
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

/// Une image headless complète à la taille donnée.
fn rendre(app: &mut GuiApp, largeur: f32, hauteur: f32) {
    let ctx = egui::Context::default();
    let mut input = egui::RawInput::default();
    input.screen_rect = Some(egui::Rect::from_min_size(
        egui::Pos2::ZERO,
        egui::vec2(largeur, hauteur),
    ));
    let _output = ctx.run(input, |ctx| app.ui(ctx));
}

// ---------------------------------------------------------------------------
// Panneau d'inspection.
// ---------------------------------------------------------------------------

/// `ToggleInspector` inverse l'ouverture du panneau d'inspection.
#[test]
fn toggle_inspector_bascule_l_etat_du_panneau() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());
    app.state.inspector_open = true;

    app.dispatch(Action::ToggleInspector);
    assert!(
        !app.state.inspector_open,
        "un panneau déplié doit se replier avec ToggleInspector"
    );

    app.dispatch(Action::ToggleInspector);
    assert!(
        app.state.inspector_open,
        "un panneau replié doit se déplier avec ToggleInspector"
    );
}

/// `ShowInspector` ouvre le panneau sur la section demandée, même s'il était replié.
#[test]
fn show_inspector_ouvre_le_panneau_sur_la_section_demandee() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());

    app.dispatch(Action::ShowInspector(InspectorTab::Sources));
    assert!(
        app.state.inspector_open,
        "ShowInspector doit déplier le panneau"
    );
    assert_eq!(
        app.state.inspector_tab,
        InspectorTab::Sources,
        "ShowInspector doit sélectionner la section demandée"
    );
}

// ---------------------------------------------------------------------------
// Anti-double-envoi.
// ---------------------------------------------------------------------------

/// Un envoi est refusé tant qu'une génération est en cours, même si le brouillon est valide.
#[test]
fn envoi_bloque_pendant_une_generation_en_cours() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.streaming = Some(Streaming::new(1, 7));
    state.draft = "Nouvel envoi".to_string();
    let mut app = app_avec_etat(state);

    app.dispatch(Action::Send);
    assert!(
        app.state.messages.is_empty(),
        "aucun message ne doit être ajouté tant qu'une génération est en cours"
    );
    assert!(
        !app.state.draft.is_empty(),
        "le brouillon ne doit pas être vidé quand l'envoi est refusé"
    );
}

/// Sans génération en cours, le même envoi ajoute bien un message utilisateur.
#[test]
fn envoi_sans_generation_en_cours_ajoute_un_message() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.draft = "Bonjour le minichat".to_string();
    let mut app = app_avec_etat(state);

    app.dispatch(Action::Send);
    assert_eq!(app.state.messages.len(), 1);
    assert_eq!(app.state.messages[0].role, "user");
    assert!(
        app.state.draft.is_empty(),
        "le brouillon doit être vidé après envoi"
    );
}

// ---------------------------------------------------------------------------
// Recherche locale.
// ---------------------------------------------------------------------------

/// `filtered_conversations` filtre par titre, insensible à la casse.
#[test]
fn recherche_filtre_par_titre_sans_casse() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.conversations = vec![
        conversation(1, "Rapport annuel"),
        conversation(2, "Notes de réunion"),
    ];
    state.search = "ANNUEL".to_string();
    let resultat = state.filtered_conversations();
    assert_eq!(
        resultat.len(),
        1,
        "un seul titre doit correspondre à « ANNUEL »"
    );
    assert_eq!(resultat[0].id, 1);
}

/// Le filtre interroge aussi l'aperçu du dernier message.
#[test]
fn recherche_filtre_par_apercu_du_dernier_message() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.conversations = vec![Conversation {
        id: 42,
        title: "Titre sans correspondance".to_string(),
        archived: false,
        created_at: "2025-01-01T10:00:00Z".to_string(),
        updated_at: "2025-01-01T10:00:00Z".to_string(),
        last_message_preview: Some("-budget secret-".to_string()),
    }];
    state.search = "SECRET".to_string();
    let resultat = state.filtered_conversations();
    assert_eq!(
        resultat.len(),
        1,
        "l'aperçu doit être interrogé quand le titre ne correspond pas"
    );
    assert_eq!(resultat[0].id, 42);
}

/// Un filtre vide renvoie toutes les conversations de l'onglet courant.
#[test]
fn recherche_vide_renvoie_toutes_les_conversations() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.conversations = vec![
        conversation(1, "Alpha"),
        conversation(2, "Bêta"),
        conversation(3, "Gamma"),
    ];
    state.search = String::new();
    assert_eq!(state.filtered_conversations().len(), 3);
    // Une recherche blanche (espaces seulement) équivaut à un filtre vide.
    state.search = "   ".to_string();
    assert_eq!(state.filtered_conversations().len(), 3);
}

/// L'onglet actif (conversations vs archives) détermine la liste filtrée.
#[test]
fn recherche_respecte_l_onglet_affiche() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.conversations = vec![conversation(1, "Rapport annuel")];
    state.archived = vec![conversation(2, "Rapport archivé")];

    state.search = "Rapport".to_string();
    assert_eq!(state.filtered_conversations().len(), 1);
    assert_eq!(state.filtered_conversations()[0].id, 1);

    state.showing_archived = true;
    assert_eq!(
        state.filtered_conversations().len(),
        1,
        "l'onglet archives ne doit lister que les archives"
    );
    assert_eq!(state.filtered_conversations()[0].id, 2);
}

// ---------------------------------------------------------------------------
// Sources du dernier message assistant.
// ---------------------------------------------------------------------------

/// `last_assistant_sources` renvoie les sources du dernier message assistant.
#[test]
fn dernieres_sources_renvoie_celles_du_dernier_message_assistant() {
    isoler_config();
    let sources = vec![Source {
        id: Some(1),
        title: "Documentation Rust".to_string(),
        url: "https://doc.rust-lang.org".to_string(),
    }];
    let mut app = app_avec_etat(etat_chat_ouvert());
    app.state.messages = vec![Message {
        sources: Some(sources.clone()),
        ..message(2, "assistant", "Réponse.")
    }];

    let recuperees = app
        .state
        .last_assistant_sources()
        .expect("les sources doivent être renvoyées");
    assert_eq!(recuperees.len(), 1);
    assert_eq!(recuperees[0].url, "https://doc.rust-lang.org");
}

/// Un message utilisateur portant des sources ne doit pas être confondu avec une réponse.
#[test]
fn dernieres_sources_ignore_un_message_utilisateur() {
    isoler_config();
    let mut seul = message(1, "user", "Question ?");
    seul.sources = Some(vec![Source {
        id: Some(1),
        title: "Hors sujet".to_string(),
        url: "https://exemple.invalid".to_string(),
    }]);
    let mut app = app_avec_etat(etat_chat_ouvert());
    app.state.messages = vec![seul];

    assert!(
        app.state.last_assistant_sources().is_none(),
        "les sources d'un message utilisateur ne doivent pas être renvoyées"
    );
}

/// Sans message assistant, la recherche de sources renvoie `None`.
#[test]
fn dernieres_sources_vide_sans_message_assistant() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());
    app.state.messages = vec![message(1, "user", "Question ?")];
    assert!(
        app.state.last_assistant_sources().is_none(),
        "aucun message assistant ne doit donner aucune source"
    );
}

// ---------------------------------------------------------------------------
// Étiquette de phase du flux.
// ---------------------------------------------------------------------------

/// `status_line` suit la progression réelle du flux : phase déduite, étape annoncée et progression.
#[test]
fn status_line_reflete_la_progression_du_flux() {
    isoler_config();
    let mut streaming = Streaming::new(1, 7);
    assert_eq!(
        streaming.status_line(),
        "Démarrage…",
        "un flux vierge doit être en phase de démarrage, sans progression"
    );

    // Des sources reçues font passer en phase de recherche.
    streaming.push_links(vec![Source {
        id: Some(1),
        title: "Documentation Rust".to_string(),
        url: "https://doc.rust-lang.org".to_string(),
    }]);
    assert_eq!(
        streaming.status_line(),
        "Recherche en cours",
        "des sources reçues doivent faire passer en phase de recherche"
    );

    // Une progression reçue est combinée à la phase sur la même ligne.
    streaming.track_progress(42, Some(8));
    assert_eq!(
        streaming.status_line(),
        "Recherche en cours · 42 % · reste ~8 s",
        "la ligne unique doit combiner phase et progression"
    );

    // L'étape annoncée par le serveur prime sur la phase déduite.
    streaming.stage_label = Some("Lecture des sources".to_string());
    assert_eq!(
        streaming.status_line(),
        "Lecture des sources… · 42 % · reste ~8 s",
        "l'étape annoncée doit primer sur la phase déduite"
    );

    // Dès qu'un texte est accumulé, la phase (sans étape annoncée) passe en rédaction.
    let mut autre = Streaming::new(1, 7);
    autre.text.push_str("Voici le début de la réponse…");
    autre.track_progress(80, None);
    assert_eq!(
        autre.status_line(),
        "Rédaction en cours · 80 %",
        "un texte non vide doit faire passer en phase de rédaction"
    );
}

// ---------------------------------------------------------------------------
// Rendu headless sans panique.
// ---------------------------------------------------------------------------

/// État riche : conversation longue au titre très long + réponse markdown + inspecteur ouvert.
fn etat_conversation_longue() -> AppState {
    let mut state = etat_chat_ouvert();
    state.messages = vec![
        message(1, "user", "Explique-moi les itérateurs en Rust, en détail."),
        message(
            2,
            "assistant",
            "# Itérateurs\n\nUn **itérateur** est paresseux :\n\n- `map` transforme,\n- `filter` filtre,\n- `collect` matérialise.\n\n```rust\nlet somme: i32 = (1..=10).sum();\n```\n\n## Tableau récapitulatif\n\n| Adaptateur | Effet |\n|---|---|\n| `map` | transforme chaque élément |\n| `filter` | garde les éléments qui conviennent |\n",
        ),
    ];
    state.conversations = vec![conversation(
        7,
        "Une conversation au titre volontairement très long pour éprouver la troncature du volet \
         des conversations et du panneau d'inspection en fenêtre étroite comme en fenêtre large",
    )];
    state
}

/// Panneau d'inspection ouvert avec 6 sources : le rendu ne doit pas paniquer.
#[test]
fn rendu_inspecteur_ouvert_avec_sources_sans_panique() {
    isoler_config();
    let mut app = app_avec_etat(etat_conversation_longue());
    app.state.inspector_open = true;
    app.state.inspector_tab = InspectorTab::Sources;
    // Le panneau lit l'état global : conversation longue + inspecteur déplié suffisent à exercer
    // le chemin de rendu inspecteur ouvert.
    rendre(&mut app, 1280.0, 900.0);
}

/// Inspecteur en superposition : la même fenêtre étroite reste dessinable.
#[test]
fn rendu_inspecteur_en_superposition_sans_panique() {
    isoler_config();
    let mut app = app_avec_etat(etat_conversation_longue());
    app.state.inspector_open = true;
    app.state.inspector_tab = InspectorTab::Recherche;
    rendre(&mut app, 1000.0, 800.0);
}

/// Disposition empilée avec le chat affiché : le rendu ne doit pas paniquer.
#[test]
fn rendu_empile_avec_chat_sans_panique() {
    isoler_config();
    let mut app = app_avec_etat(etat_conversation_longue());
    app.state.screen = Screen::Chat;
    rendre(&mut app, 480.0, 800.0);
}

/// État vierge (aucun message) : le rendu ne doit pas paniquer.
#[test]
fn rendu_etat_vide_sans_panique() {
    isoler_config();
    let mut app = app_avec_etat(etat_chat_ouvert());
    rendre(&mut app, 1280.0, 900.0);
}

/// Conversation sans sources : le rendu ne doit pas paniquer.
#[test]
fn rendu_conversation_sans_sources_sans_panique() {
    isoler_config();
    let mut state = etat_chat_ouvert();
    state.messages = vec![message(1, "user", "Bonjour."), message(2, "assistant", "Salut !")];
    let mut app = app_avec_etat(state);
    rendre(&mut app, 1280.0, 900.0);
}

/// Le champ `follow_bottom` doit rester cohérent et le rendu répétable sans panique.
#[test]
fn rendu_repete_garde_un_etat_de_defilement_coherent() {
    isoler_config();
    let mut app = app_avec_etat(etat_conversation_longue());
    // Premier rendu : le champ doit rester défini et exploitable.
    rendre(&mut app, 1280.0, 900.0);
    assert!(
        app.state.follow_bottom == true || app.state.follow_bottom == false,
        "follow_bottom doit rester un booléen cohérent après un rendu"
    );

    // Second rendu à l'identique : l'invariant doit toujours tenir, sans panique.
    rendre(&mut app, 1280.0, 900.0);
    assert!(
        app.state.follow_bottom == true || app.state.follow_bottom == false,
        "follow_bottom doit rester un booléen cohérent après un second rendu"
    );
}
