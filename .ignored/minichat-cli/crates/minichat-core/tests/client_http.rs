//! Tests d'intégration de `minichat_core::Client` contre un faux serveur HTTP écrit à la main
//! avec `std::net::TcpListener` (aucune dépendance ajoutée).
//!
//! Chaque faux serveur écoute sur `127.0.0.1:0`, traite le nombre de connexions attendu puis
//! s'arrête ; le fil serveur est joint à la fin du test (`Drop` sur `FakeServer`). Les réponses
//! HTTP/1.1 sont codées en dur avec `Connection: close`, une connexion par requête.

use std::io::{BufRead, BufReader, Read, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::{Arc, Mutex};
use std::thread::JoinHandle;

use minichat_core::{
    Client, Control, Error, MessageRequest, Mode, SimilarRequest, Source, StreamEvent,
};

// -------------------------------------------------------------------------------------------
// Faux serveur HTTP
// -------------------------------------------------------------------------------------------

/// Requête lue en clair sur la socket, capturée pour les assertions.
#[derive(Debug, Clone)]
struct CapturedRequest {
    method: String,
    /// Chemin avec sa chaîne de requête, tel qu'envoyé par le client.
    target: String,
    headers: Vec<(String, String)>,
    body: String,
}

impl CapturedRequest {
    fn header(&self, name: &str) -> Option<&str> {
        self.headers
            .iter()
            .find(|(key, _)| key.eq_ignore_ascii_case(name))
            .map(|(_, value)| value.as_str())
    }
}

/// Faux serveur : un fil, une connexion à la fois, réponses écrites par le gestionnaire.
struct FakeServer {
    url: String,
    requests: Arc<Mutex<Vec<CapturedRequest>>>,
    handle: Option<JoinHandle<()>>,
}

impl FakeServer {
    /// Démarre un serveur qui traitera exactement `expected_connections` connexions avant de
    /// fermer son écoute et de rendre la main.
    fn start<F>(expected_connections: usize, handler: F) -> Self
    where
        F: Fn(&CapturedRequest, &mut TcpStream) + Send + 'static,
    {
        let listener = TcpListener::bind("127.0.0.1:0").expect("liaison 127.0.0.1:0");
        let url = format!("http://{}", listener.local_addr().unwrap());
        let requests: Arc<Mutex<Vec<CapturedRequest>>> = Arc::new(Mutex::new(Vec::new()));
        let shared_requests = Arc::clone(&requests);

        let handle = std::thread::spawn(move || {
            for stream in listener.incoming() {
                let mut stream = stream.expect("connexion acceptée");
                let request = read_request(&stream).expect("requête lisible");
                shared_requests.lock().unwrap().push(request.clone());
                handler(&request, &mut stream);
                // Le gestionnaire peut avoir gardé la socket ouverte (cas SSE) : elle meurt ici.
                drop(stream);
                if shared_requests.lock().unwrap().len() >= expected_connections {
                    break;
                }
            }
            // `listener` est lâché ici : le port est libéré.
        });

        Self {
            url,
            requests,
            handle: Some(handle),
        }
    }

    fn request(&self, index: usize) -> CapturedRequest {
        self.requests.lock().unwrap()[index].clone()
    }
}

impl Drop for FakeServer {
    fn drop(&mut self) {
        if let Some(handle) = self.handle.take() {
            handle.join().expect("le fil serveur ne doit pas paniquer");
        }
    }
}

fn read_request(stream: &TcpStream) -> std::io::Result<CapturedRequest> {
    let mut reader = BufReader::new(stream.try_clone()?);

    let mut request_line = String::new();
    reader.read_line(&mut request_line)?;
    let mut parts = request_line.split_whitespace();
    let method = parts.next().unwrap_or_default().to_string();
    let target = parts.next().unwrap_or_default().to_string();

    let mut headers = Vec::new();
    loop {
        let mut line = String::new();
        reader.read_line(&mut line)?;
        let line = line.trim_end_matches(['\r', '\n']);
        if line.is_empty() {
            break;
        }
        if let Some((name, value)) = line.split_once(':') {
            headers.push((name.trim().to_string(), value.trim().to_string()));
        }
    }

    let length = headers
        .iter()
        .find(|(name, _)| name.eq_ignore_ascii_case("content-length"))
        .and_then(|(_, value)| value.parse::<usize>().ok())
        .unwrap_or(0);
    let mut body = vec![0u8; length];
    if length > 0 {
        reader.read_exact(&mut body)?;
    }

    Ok(CapturedRequest {
        method,
        target,
        headers,
        body: String::from_utf8_lossy(&body).into_owned(),
    })
}

/// Écrit une réponse HTTP/1.1 codée en dur et clôt la connexion.
fn respond(
    stream: &mut TcpStream,
    status_line: &str,
    content_type: &str,
    body: &str,
    extra_headers: &[(&str, &str)],
) {
    let mut response = format!(
        "HTTP/1.1 {status_line}\r\nContent-Type: {content_type}\r\nContent-Length: {}\r\nConnection: close\r\n",
        body.as_bytes().len()
    );
    for (name, value) in extra_headers {
        response.push_str(&format!("{name}: {value}\r\n"));
    }
    response.push_str("\r\n");
    response.push_str(body);
    stream
        .write_all(response.as_bytes())
        .expect("écriture de la réponse");
    stream.flush().expect("flush de la réponse");
}

/// Attend que le client ferme la connexion. Utilisé après une trame terminale SSE : si le client
/// ne rendait pas la main à la trame terminale, cet appel bloquerait et le test échouerait.
fn hold_until_client_closes(stream: &TcpStream) {
    let mut clone = stream.try_clone().expect("duplication de la socket");
    let mut buffer = [0u8; 256];
    loop {
        match clone.read(&mut buffer) {
            Ok(0) | Err(_) => break,
            Ok(_) => {}
        }
    }
}

// -------------------------------------------------------------------------------------------
// 1. login : corps JSON, mémorisation du cookie et propagation au prochain échange
// -------------------------------------------------------------------------------------------

#[test]
fn login_envoie_le_corps_json_et_propage_le_cookie_a_la_session_suivante() {
    let server = FakeServer::start(2, |request, stream| {
        match request.target.as_str() {
            "/api/login" => {
                assert_eq!("POST", request.method, "login doit être un POST");
                let body: serde_json::Value =
                    serde_json::from_str(&request.body).expect("corps JSON de login lisible");
                assert_eq!("anthony", body["username"], "username envoyé");
                assert_eq!("mot-de-passe", body["password"], "password envoyé");
                assert_eq!(true, body["trustDevice"], "trustDevice vaut true par défaut");
                assert!(
                    body.get("deviceName").is_none(),
                    "deviceName doit être absent quand aucun nom n'est fourni"
                );
                respond(
                    stream,
                    "200 OK",
                    "application/json",
                    r#"{"authenticated":true,"trustedDevice":true}"#,
                    &[(
                        "Set-Cookie",
                        "PHPSESSID=abc123; Path=/; HttpOnly; SameSite=Lax",
                    )],
                );
            }
            "/api/session" => {
                let cookie = request.header("Cookie").unwrap_or_default();
                assert!(
                    cookie.contains("PHPSESSID=abc123"),
                    "le cookie de session doit être renvoyé, reçu : « {cookie} »"
                );
                respond(
                    stream,
                    "200 OK",
                    "application/json",
                    r#"{"authenticated":true,"csrfToken":"jeton-csrf"}"#,
                    &[],
                );
            }
            other => panic!("route inattendue : {other}"),
        }
    });

    let mut client = Client::new(server.url.clone());
    let login = client.login("anthony", "mot-de-passe", true, None).unwrap();
    assert!(login.authenticated, "login accepté");
    assert!(login.trusted_device, "appareil de confiance posé");
    assert_eq!(
        Some("abc123"),
        client.jar.get("PHPSESSID"),
        "le cookie est mémorisé dans le jar"
    );

    // Second échange : prouve que le cookie est propagé (vérifié côté serveur ci-dessus).
    let session = client.session().unwrap();
    assert!(session.authenticated);
    assert_eq!("jeton-csrf", session.csrf_token);
}

// -------------------------------------------------------------------------------------------
// 2. conversations : paramètre archived et lastMessagePreview
// -------------------------------------------------------------------------------------------

#[test]
fn conversations_liste_avec_archives_et_apercu_du_dernier_message() {
    let body = concat!(
        r#"{"conversations":[{"id":7,"title":"Courses","archived":true,"#,
        r#""createdAt":"2026-12-08T14:32:07+01:00","updatedAt":"2026-12-08T14:35:11+01:00","#,
        r#""lastMessagePreview":"Le paragraphe 3 annonce un délai."}]}"#
    );
    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!(
            "/api/chat/conversations?archived=1",
            request.target,
            "archived=true doit demander ?archived=1"
        );
        assert_eq!("GET", request.method);
        respond(stream, "200 OK", "application/json", body, &[]);
    });

    let mut client = Client::new(server.url.clone());
    let conversations = client.conversations(true).unwrap();
    assert_eq!(1, conversations.len(), "une conversation renvoyée");
    let conversation = &conversations[0];
    assert_eq!(7, conversation.id);
    assert_eq!("Courses", conversation.title);
    assert!(conversation.archived);
    assert_eq!(
        Some("Le paragraphe 3 annonce un délai."),
        conversation.last_message_preview.as_deref(),
        "lastMessagePreview désérialisé"
    );
}

// -------------------------------------------------------------------------------------------
// 3. conversation : détail avec messages et sources
// -------------------------------------------------------------------------------------------

#[test]
fn conversation_detaillée_avec_messages_et_sources() {
    let body = concat!(
        r#"{"id":7,"title":"Courses","archived":false,"#,
        r#""createdAt":"2026-12-08T14:32:07+01:00","updatedAt":"2026-12-08T14:35:11+01:00","#,
        r#""messages":["#,
        r#"{"id":1,"role":"user","content":"Bonjour","mode":"local","level":"standard","#,
        r#""status":"done","createdAt":"2026-12-08T14:32:08+01:00"},"#,
        r#"{"id":2,"role":"assistant","content":"Salut","mode":"local","level":"deep","#,
        r#""status":"done","sources":[{"id":3,"title":"Doc","url":"https://example.test"}],"#,
        r#""createdAt":"2026-12-08T14:32:09+01:00"}]}"#
    );
    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!(
            "/api/chat/conversations/7",
            request.target,
            "le détail vise la conversation 7"
        );
        assert_eq!("GET", request.method);
        respond(stream, "200 OK", "application/json", body, &[]);
    });

    let mut client = Client::new(server.url.clone());
    let detail = client.conversation(7).unwrap();
    assert_eq!(7, detail.conversation.id);
    assert_eq!("Courses", detail.conversation.title);
    assert_eq!(2, detail.messages.len(), "deux messages");
    assert_eq!("user", detail.messages[0].role);
    assert_eq!("assistant", detail.messages[1].role);
    let sources: &[Source] = detail.messages[1].sources.as_deref().unwrap();
    assert_eq!(1, sources.len(), "une source sur le message assistant");
    assert_eq!(Some(3), sources[0].id);
    assert_eq!("Doc", sources[0].title);
    assert_eq!("https://example.test", sources[0].url);
}

// -------------------------------------------------------------------------------------------
// 4. erreur applicative : 409 remonté en Error::Status avec le message du serveur
// -------------------------------------------------------------------------------------------

#[test]
fn erreur_applicative_409_remontee_avec_le_message_du_serveur() {
    const MESSAGE: &str = "Une réponse est déjà en cours de génération.";
    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!("/api/chat/conversations/7/messages", request.target);
        assert_eq!("POST", request.method);
        respond(
            stream,
            "409 Conflict",
            "application/json",
            r#"{"error":"Une réponse est déjà en cours de génération."}"#,
            &[],
        );
    });

    let mut client = Client::new(server.url.clone());
    let request = MessageRequest {
        content: "Bonjour".to_string(),
        mode: Mode::Local,
        level: minichat_core::Level::Standard,
    };
    let error = client
        .send_message(7, &request)
        .expect_err("le 409 doit remonter en erreur");

    match &error {
        Error::Status { code, body } => {
            assert_eq!(409, *code, "code HTTP propagé");
            assert!(body.contains(&format!(r#""error":"{MESSAGE}""#)), "corps brut conservé");
        }
        other => panic!("erreur inattendue : {other:?}"),
    }
    assert_eq!(
        Some(MESSAGE),
        error.server_message(),
        "server_message extrait le message applicatif"
    );
}

// -------------------------------------------------------------------------------------------
// 5. flux SSE complet : keep-alive, created, tokens, done avec sources
// -------------------------------------------------------------------------------------------

#[test]
fn flux_sse_complet_evenements_en_ordre_texte_concatene_sortie_a_done() {
    let events: Arc<Mutex<Vec<StreamEvent>>> = Arc::new(Mutex::new(Vec::new()));
    let shared_events = Arc::clone(&events);

    let sse_body = concat!(
        ": keep-alive\r\n\r\n",
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: token\r\ndata: {\"text\":\"Le \",\"progress\":10,\"tokens_estimated\":120,\"eta_seconds\":8}\r\n\r\n",
        "event: token\r\ndata: {\"text\":\"chat\",\"progress\":20,\"tokens_estimated\":120,\"eta_seconds\":4}\r\n\r\n",
        "event: done\r\ndata: {\"messageId\":42,\"status\":\"done\",\"content\":\"Le chat\",\"sources\":[{\"id\":3,\"title\":\"Doc\",\"url\":\"https://example.test\"}]}\r\n\r\n",
    );

    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!(
            "/api/chat/conversations/7/messages/stream",
            request.target,
            "route du flux de génération"
        );
        assert_eq!("POST", request.method);
        let sent: serde_json::Value =
            serde_json::from_str(&request.body).expect("corps de requête JSON");
        assert_eq!("Résume le devis", sent["content"], "contenu transmis");
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        // La socket reste ouverte : le client doit rendre la main à la trame `done` sans attendre
        // la fermeture ; sinon, l'appel ci-dessous bloque et le test échoue.
        hold_until_client_closes(stream);
    });

    let mut client = Client::new(server.url.clone());
    let request = MessageRequest {
        content: "Résume le devis".to_string(),
        mode: Mode::Local,
        level: minichat_core::Level::Standard,
    };
    let result = client.send_message_stream(7, &request, &mut |event| {
        shared_events.lock().unwrap().push(event.clone());
    });
    result.expect("le flux doit se terminer proprement à la trame done");

    let events = events.lock().unwrap();
    assert_eq!(4, events.len(), "le keep-alive est ignoré, quatre trames reçues");
    assert_eq!(
        StreamEvent::Created {
            message_id: Some(42)
        },
        events[0],
        "première trame : created"
    );
    assert_eq!(
        StreamEvent::Token {
            text: "Le ".to_string(),
            progress: 10,
            tokens_estimated: Some(120),
            eta_seconds: Some(8),
        },
        events[1],
        "premier token"
    );
    assert_eq!(
        StreamEvent::Token {
            text: "chat".to_string(),
            progress: 20,
            tokens_estimated: Some(120),
            eta_seconds: Some(4),
        },
        events[2],
        "second token"
    );
    match &events[3] {
        StreamEvent::Done {
            message_id,
            content,
            sources,
            ..
        } => {
            assert_eq!(Some(42), *message_id);
            assert_eq!("Le chat", content, "contenu complet de la trame done");
            assert_eq!(1, sources.len(), "une source dans done");
            assert_eq!("https://example.test", sources[0].url);
        }
        other => panic!("dernière trame inattendue : {other:?}"),
    }

    let streamed: String = events
        .iter()
        .filter_map(|event| match event {
            StreamEvent::Token { text, .. } => Some(text.as_str()),
            _ => None,
        })
        .collect();
    assert_eq!("Le chat", streamed, "texte diffusé concaténé dans l'ordre");
}

// -------------------------------------------------------------------------------------------
// 6. flux interrompu par une trame error
// -------------------------------------------------------------------------------------------

#[test]
fn flux_interrompu_par_une_trame_error_transmise_et_terminal() {
    let events: Arc<Mutex<Vec<StreamEvent>>> = Arc::new(Mutex::new(Vec::new()));
    let shared_events = Arc::clone(&events);

    let sse_body = concat!(
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: error\r\ndata: {\"messageId\":42,\"message\":\"Moteur indisponible.\"}\r\n\r\n",
    );

    let server = FakeServer::start(1, move |_request, stream| {
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        hold_until_client_closes(stream);
    });

    let mut client = Client::new(server.url.clone());
    let request = MessageRequest {
        content: "Bonjour".to_string(),
        mode: Mode::Local,
        level: minichat_core::Level::Standard,
    };
    let result = client.send_message_stream(7, &request, &mut |event| {
        shared_events.lock().unwrap().push(event.clone());
    });
    result.expect("la trame error termine le flux sans erreur de transport");

    let events = events.lock().unwrap();
    assert_eq!(2, events.len(), "created puis error");
    assert_eq!(
        StreamEvent::Error {
            message_id: Some(42),
            message: "Moteur indisponible.".to_string(),
        },
        events[1],
        "l'événement Error est transmis au gestionnaire"
    );
    assert!(events[1].is_terminal(), "error est une trame terminale");
}

// -------------------------------------------------------------------------------------------
// 7. logout : X-CSRF-Token récupéré via GET /api/session, jar vidé
// -------------------------------------------------------------------------------------------

#[test]
fn logout_envoie_le_jeton_csrf_et_vide_le_jar() {
    const CSRF: &str = "jeton-csrf-123";
    let server = FakeServer::start(2, move |request, stream| match request.target.as_str() {
        "/api/session" => {
            assert_eq!("GET", request.method);
            assert!(
                request.header("X-CSRF-Token").is_none(),
                "GET /api/session ne porte pas de jeton CSRF"
            );
            respond(
                stream,
                "200 OK",
                "application/json",
                r#"{"authenticated":true,"csrfToken":"jeton-csrf-123"}"#,
                &[],
            );
        }
        "/api/logout" => {
            assert_eq!("POST", request.method, "logout est un POST");
            assert_eq!(
                Some(CSRF),
                request.header("X-CSRF-Token"),
                "le jeton CSRF de /api/session doit être envoyé"
            );
            respond(stream, "204 No Content", "application/json", "", &[]);
        }
        other => panic!("route inattendue : {other}"),
    });

    let mut client = Client::new(server.url.clone());
    client.logout().unwrap();
    assert!(
        client.jar.is_empty(),
        "le jar de cookies doit être vidé après logout"
    );
    assert_eq!(None, client.jar.header_value());
}

// -------------------------------------------------------------------------------------------
// 8. flux interrompu sans trame terminale : Error::IncompleteStream
// -------------------------------------------------------------------------------------------

#[test]
fn flux_ferme_sans_trame_terminal_renvoie_erreur_de_flux_incomplet() {
    let events: Arc<Mutex<Vec<StreamEvent>>> = Arc::new(Mutex::new(Vec::new()));
    let shared_events = Arc::clone(&events);

    let sse_body = concat!(
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: token\r\ndata: {\"text\":\"Le \",\"progress\":10,\"tokens_estimated\":120,\"eta_seconds\":8}\r\n\r\n",
    );

    let server = FakeServer::start(1, move |_request, stream| {
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        // Pas de trame terminale : la fermeture de la socket (drop du TcpStream par la boucle du
        // serveur) doit faire renvoyer Error::IncompleteStream au client.
    });

    let mut client = Client::new(server.url.clone());
    let request = MessageRequest {
        content: "Bonjour".to_string(),
        mode: Mode::Local,
        level: minichat_core::Level::Standard,
    };
    let error = client
        .send_message_stream(7, &request, &mut |event| {
            shared_events.lock().unwrap().push(event.clone());
        })
        .expect_err("une fin de flux sans trame terminale doit être une erreur");

    assert!(
        matches!(error, minichat_core::Error::IncompleteStream),
        "erreur attendue : IncompleteStream, reçue : {error:?}"
    );

    let events = events.lock().unwrap();
    assert_eq!(
        2,
        events.len(),
        "les deux trames doivent être transmises avant l'erreur"
    );
    assert_eq!(
        StreamEvent::Created {
            message_id: Some(42)
        },
        events[0],
        "première trame : created"
    );
    assert_eq!(
        StreamEvent::Token {
            text: "Le ".to_string(),
            progress: 10,
            tokens_estimated: Some(120),
            eta_seconds: Some(8),
        },
        events[1],
        "seconde trame : token"
    );
    assert!(
        !events.iter().any(|event| event.is_terminal()),
        "aucune trame terminale ne doit avoir été reçue"
    );
}

// -------------------------------------------------------------------------------------------
// 9. moteurs prioritaires : GET décode {"engines":[…]}, y compris vide
// -------------------------------------------------------------------------------------------

#[test]
fn moteurs_prioritaires_get_decode_la_liste() {
    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!(
            "/api/chat/priority-engines",
            request.target,
            "chemin exact des moteurs prioritaires"
        );
        assert_eq!("GET", request.method, "la lecture des moteurs est un GET");
        respond(
            stream,
            "200 OK",
            "application/json",
            r#"{"engines":["brave","wikipedia"]}"#,
            &[],
        );
    });

    let mut client = Client::new(server.url.clone());
    let engines = client.priority_engines().unwrap();
    assert_eq!(vec!["brave", "wikipedia"], engines.engines);
}

#[test]
fn moteurs_prioritaires_get_decode_une_liste_vide() {
    let server = FakeServer::start(1, move |_request, stream| {
        respond(
            stream,
            "200 OK",
            "application/json",
            r#"{"engines":[]}"#,
            &[],
        );
    });

    let mut client = Client::new(server.url.clone());
    let engines = client.priority_engines().unwrap();
    assert!(engines.engines.is_empty(), "liste vide décodée");
}

// -------------------------------------------------------------------------------------------
// 10. moteurs prioritaires : PUT normalise le corps ; refus local sans requête
// -------------------------------------------------------------------------------------------

#[test]
fn moteurs_prioritaires_put_normalise_le_corps_et_decode_la_reponse() {
    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!(
            "/api/chat/priority-engines",
            request.target,
            "chemin exact des moteurs prioritaires"
        );
        assert_eq!("PUT", request.method, "l'enregistrement est un PUT");
        let body: serde_json::Value =
            serde_json::from_str(&request.body).expect("corps JSON lisible");
        assert_eq!(
            serde_json::json!(["brave", "searx.ornithorynque.fr", "wikipedia"]),
            body["engines"],
            "corps normalisé : minuscules, trim, doublons supprimés, ordre conservé"
        );
        respond(
            stream,
            "200 OK",
            "application/json",
            r#"{"engines":["brave","searx.ornithorynque.fr","wikipedia"]}"#,
            &[],
        );
    });

    let mut client = Client::new(server.url.clone());
    let engines = client
        .set_priority_engines(&[
            "Brave".to_string(),
            " brave ".to_string(),
            "BRAVE".to_string(),
            "searx.ornithorynque.fr".to_string(),
            "wikipedia".to_string(),
        ])
        .unwrap();
    assert_eq!(
        vec!["brave", "searx.ornithorynque.fr", "wikipedia"],
        engines.engines,
        "la liste enregistrée par le serveur est renvoyée"
    );
}

#[test]
fn moteurs_prioritaires_put_refuse_localement_une_liste_invalide() {
    // Port de rebouclage volontairement fermé : toute requête réseau donnerait une erreur
    // Transport, jamais Invalid ; le refus attendu doit donc être purement local.
    let mut client = Client::new("http://127.0.0.1:9");

    let too_many: Vec<String> = (0..11).map(|n| format!("moteur-{n}")).collect();
    let error = client
        .set_priority_engines(&too_many)
        .expect_err("plus de 10 entrées doit être refusé");
    assert!(
        matches!(error, Error::Invalid(_)),
        "erreur attendue : Invalid, reçue : {error:?}"
    );

    let error = client
        .set_priority_engines(&["mauvais nom !".to_string()])
        .expect_err("une entrée invalide doit être refusée");
    assert!(
        matches!(error, Error::Invalid(_)),
        "erreur attendue : Invalid, reçue : {error:?}"
    );
}

// -------------------------------------------------------------------------------------------
// 11. conversations similaires : POST, corps avec/sans exclusion, décodage
// -------------------------------------------------------------------------------------------

#[test]
fn conversations_similaires_post_corps_exclusion_et_decodage() {
    let list_body = concat!(
        r#"{"conversations":[{"id":3,"title":"Devis toiture","#,
        r#""updatedAt":"2026-12-08T14:35:11+01:00","score":12},"#,
        r#"{"id":8,"title":"Tuiles cassées","#,
        r#""updatedAt":"2026-12-01T09:00:00+01:00","score":5}]}"#
    );

    let server = FakeServer::start(2, move |request, stream| {
        assert_eq!(
            "/api/chat/similar-conversations",
            request.target,
            "chemin exact des conversations similaires"
        );
        assert_eq!("POST", request.method, "la recherche est un POST");
        let body: serde_json::Value =
            serde_json::from_str(&request.body).expect("corps JSON lisible");
        if body["excludeConversationId"].is_null() {
            // Requête sans exclusion.
            assert_eq!("retard sur la livraison", body["content"]);
            assert!(
                !request.body.contains("excludeConversationId"),
                "le champ d'exclusion doit être omis, corps : « {} »",
                request.body
            );
            respond(stream, "200 OK", "application/json", r#"{"conversations":[]}"#, &[]);
        } else {
            assert_eq!(7, body["excludeConversationId"], "exclusion transmise");
            assert_eq!("retard sur la livraison", body["content"]);
            respond(stream, "200 OK", "application/json", list_body, &[]);
        }
    });

    let mut client = Client::new(server.url.clone());

    let similar = client
        .similar_conversations(&SimilarRequest {
            content: "retard sur la livraison".to_string(),
            exclude_conversation_id: Some(7),
        })
        .unwrap();
    assert_eq!(2, similar.len(), "deux conversations proches décodées");
    assert_eq!(3, similar[0].id);
    assert_eq!("Devis toiture", similar[0].title);
    assert_eq!("2026-12-08T14:35:11+01:00", similar[0].updated_at);
    assert_eq!(12, similar[0].score);

    // Sans exclusion : le champ ne doit pas figurer dans le corps (vérifié côté serveur).
    let similar = client
        .similar_conversations(&SimilarRequest {
            content: "retard sur la livraison".to_string(),
            exclude_conversation_id: None,
        })
        .unwrap();
    assert!(similar.is_empty(), "tableau vide = réponse normale");
}

// -------------------------------------------------------------------------------------------
// 12. ré-attachement : GET, rejeu des trames jusqu'à done, sans en-tête push
// -------------------------------------------------------------------------------------------

#[test]
fn reattachement_get_rejoue_les_trames_jusqu_a_done_sans_en_tete_push() {
    const PUSH: &str = "0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0";
    let events: Arc<Mutex<Vec<StreamEvent>>> = Arc::new(Mutex::new(Vec::new()));
    let shared_events = Arc::clone(&events);

    let sse_body = concat!(
        ": keep-alive\r\n\r\n",
        "event: created\r\ndata: {\"messageId\":55}\r\n\r\n",
        "event: stage\r\ndata: {\"stage\":\"thinking\",\"message\":\"Réflexion…\",\"progress\":5,\"eta_seconds\":9}\r\n\r\n",
        "event: links\r\ndata: {\"links\":[{\"id\":3,\"title\":\"Doc\",\"url\":\"https://example.test\"}]}\r\n\r\n",
        "event: token\r\ndata: {\"text\":\"Le \",\"progress\":10,\"tokens_estimated\":120,\"eta_seconds\":8}\r\n\r\n",
        "event: token\r\ndata: {\"text\":\"chat\",\"progress\":20,\"tokens_estimated\":120,\"eta_seconds\":4}\r\n\r\n",
        "event: done\r\ndata: {\"messageId\":55,\"status\":\"done\",\"content\":\"Le chat\",\"sources\":[{\"id\":3,\"title\":\"Doc\",\"url\":\"https://example.test\"}]}\r\n\r\n",
    );

    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!(
            "/api/chat/conversations/9/messages/55/stream",
            request.target,
            "chemin du ré-attachement"
        );
        assert_eq!("GET", request.method, "le ré-attachement est un GET");
        assert_eq!(
            Some("text/event-stream"),
            request.header("Accept"),
            "le ré-attachement demande un flux SSE"
        );
        assert!(
            request.header("X-Push-Installation").is_none(),
            "le ré-attachement ne porte jamais l'en-tête d'installation push"
        );
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        hold_until_client_closes(stream);
    });

    let mut client = Client::new(server.url.clone());
    client
        .set_push_installation(Some(PUSH))
        .expect("identité push valide");

    client
        .attach_message_stream(9, 55, &mut |event| {
            shared_events.lock().unwrap().push(event.clone());
        })
        .expect("le ré-attachement doit se terminer à la trame done");

    let events = events.lock().unwrap();
    assert_eq!(6, events.len(), "keep-alive ignoré, six trames rejouées");
    assert_eq!(
        StreamEvent::Created {
            message_id: Some(55)
        },
        events[0],
        "rejeu : created d'abord"
    );
    assert_eq!(
        StreamEvent::Stage {
            stage: "thinking".to_string(),
            message: "Réflexion…".to_string(),
            progress: 5,
            eta_seconds: Some(9),
        },
        events[1],
        "rejeu : stage"
    );
    match &events[2] {
        StreamEvent::Links { links } => {
            assert_eq!(1, links.len(), "rejeu : un lien");
            assert_eq!("https://example.test", links[0].url);
        }
        other => panic!("troisième trame inattendue : {other:?}"),
    }
    assert_eq!(
        StreamEvent::Token {
            text: "Le ".to_string(),
            progress: 10,
            tokens_estimated: Some(120),
            eta_seconds: Some(8),
        },
        events[3],
        "rejeu : premier token"
    );
    match &events[5] {
        StreamEvent::Done {
            message_id,
            content,
            sources,
            ..
        } => {
            assert_eq!(Some(55), *message_id);
            assert_eq!("Le chat", content, "contenu complet rejoué");
            assert_eq!(1, sources.len(), "sources rejouées avec le done");
        }
        other => panic!("dernière trame inattendue : {other:?}"),
    }
    let streamed: String = events
        .iter()
        .filter_map(|event| match event {
            StreamEvent::Token { text, .. } => Some(text.as_str()),
            _ => None,
        })
        .collect();
    assert_eq!("Le chat", streamed, "texte des tokens concaténé dans l'ordre");
}

#[test]
fn reattachement_controle_peut_interrompre_la_lecture() {
    let events: Arc<Mutex<Vec<StreamEvent>>> = Arc::new(Mutex::new(Vec::new()));
    let shared_events = Arc::clone(&events);

    let sse_body = concat!(
        "event: created\r\ndata: {\"messageId\":55}\r\n\r\n",
        "event: token\r\ndata: {\"text\":\"Le \",\"progress\":10,\"tokens_estimated\":120,\"eta_seconds\":8}\r\n\r\n",
        "event: done\r\ndata: {\"messageId\":55,\"status\":\"done\",\"content\":\"Le chat\",\"sources\":[]}\r\n\r\n",
    );

    let server = FakeServer::start(1, move |_request, stream| {
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        hold_until_client_closes(stream);
    });

    let mut client = Client::new(server.url.clone());
    client
        .attach_message_stream_controlled(9, 55, &mut |event| {
            shared_events.lock().unwrap().push(event.clone());
            Control::Break
        })
        .expect("interrompre un ré-attachement ne doit pas être une erreur");

    let events = events.lock().unwrap();
    assert_eq!(1, events.len(), "la lecture s'arrête après la première trame");
    assert_eq!(
        StreamEvent::Created {
            message_id: Some(55)
        },
        events[0],
        "première trame transmise avant l'arrêt"
    );
}

// -------------------------------------------------------------------------------------------
// 13. X-Push-Installation : présent sur les envois, absent sinon, refus local
// -------------------------------------------------------------------------------------------

#[test]
fn en_tete_push_sur_les_envois_absent_ailleurs_et_refus_local_du_mauvais_format() {
    const PUSH: &str = "0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0";
    let sse_body = concat!(
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: done\r\ndata: {\"messageId\":42,\"status\":\"done\",\"content\":\"Fini\",\"sources\":[]}\r\n\r\n",
    );

    // Trois envois successifs : streaming, relance, puis envoi sans identité enregistrée. Le corps
    // porte déjà la trame terminale : la socket peut être refermée aussitôt (Connection: close).
    let server = FakeServer::start(3, move |request, stream| match request.target.as_str() {
        "/api/chat/conversations/7/messages/stream" => {
            assert_eq!("POST", request.method);
            respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        }
        "/api/chat/conversations/7/messages/42/retry" => {
            assert_eq!("POST", request.method, "le retry est un POST");
            assert!(
                request.header("X-Push-Installation").is_some(),
                "le retry doit porter l'en-tête d'installation push"
            );
            respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        }
        other => panic!("route inattendue : {other}"),
    });

    let mut client = Client::new(server.url.clone());
    client
        .set_push_installation(Some(PUSH))
        .expect("identité push valide");
    assert_eq!(Some(PUSH), client.push_installation());

    let request = MessageRequest {
        content: "Bonjour".to_string(),
        mode: Mode::Local,
        level: minichat_core::Level::Standard,
    };

    client
        .send_message_stream(7, &request, &mut |_| {})
        .expect("le flux avec en-tête push doit aboutir");
    client
        .retry_message_stream(7, 42, &mut |_| {})
        .expect("le retry avec en-tête push doit aboutir");
    // Client neuf, sans identité : aucun en-tête envoyé (vérifié côté serveur).
    let mut anonymous = Client::new(server.url.clone());
    anonymous
        .send_message_stream(7, &request, &mut |_| {})
        .expect("le flux sans identité push doit aboutir");

    assert_eq!(
        Some(PUSH),
        server.request(0).header("X-Push-Installation"),
        "l'en-tête push doit être exact sur messages/stream"
    );
    assert_eq!(
        Some(PUSH),
        server.request(1).header("X-Push-Installation"),
        "l'en-tête push doit être exact sur retry"
    );
    assert_eq!(
        None,
        server.request(2).header("X-Push-Installation"),
        "aucun en-tête push sans identité enregistrée"
    );

    // Valeur mal formée : refus local, aucune requête supplémentaire, identité inchangée.
    let error = client
        .set_push_installation(Some("PAS-VALIDE"))
        .expect_err("une identité mal formée doit être refusée");
    assert!(
        matches!(error, Error::Invalid(_)),
        "erreur attendue : Invalid, reçue : {error:?}"
    );
    assert_eq!(
        Some(PUSH),
        client.push_installation(),
        "l'identité précédente doit être conservée après un refus"
    );
    client.set_push_installation(None).unwrap();
    assert_eq!(None, client.push_installation(), "None efface l'identité");
}

// -------------------------------------------------------------------------------------------
// 14. préférences : GET /api/chat/preferences décode le mode par défaut du profil
// -------------------------------------------------------------------------------------------

#[test]
fn preferences_get_decode_le_mode_par_defaut_et_les_libelles() {
    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!(
            "/api/chat/preferences",
            request.target,
            "chemin exact des préférences"
        );
        assert_eq!("GET", request.method, "la lecture des préférences est un GET");
        respond(
            stream,
            "200 OK",
            "application/json",
            concat!(
                r#"{"defaultMode":"local:deep","configured":true,"#,
                r#""modes":["local:standard","local:deep","local:research","local:assistant","pro"],"#,
                r#""labels":{"local:deep":"Réflexion","pro":"Mistral"}}"#
            ),
            &[],
        );
    });

    let mut client = Client::new(server.url.clone());
    let preferences = client.preferences().unwrap();
    assert_eq!("local:deep", preferences.default_mode);
    assert!(preferences.configured);
    assert_eq!(
        vec![
            "local:standard",
            "local:deep",
            "local:research",
            "local:assistant",
            "pro"
        ],
        preferences.modes
    );
    assert_eq!(
        Some(&"Réflexion".to_string()),
        preferences.labels.get("local:deep")
    );
    assert_eq!(
        Some(&"Mistral".to_string()),
        preferences.labels.get("pro")
    );
}

#[test]
fn preferences_repli_sur_valeurs_par_defaut_quand_le_corps_est_minimal() {
    // Toutes les clés sont optionnelles côté désérialisation : un corps minimal (ou des clés
    // absentes, ex. `configured` absent) reste exploitable.
    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!("/api/chat/preferences", request.target);
        respond(stream, "200 OK", "application/json", r#"{}"#, &[]);
    });

    let mut client = Client::new(server.url.clone());
    let preferences = client.preferences().unwrap();
    assert_eq!("", preferences.default_mode);
    assert!(!preferences.configured);
    assert!(preferences.modes.is_empty());
    assert!(preferences.labels.is_empty());
}
