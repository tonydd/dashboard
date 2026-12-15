//! Tests d'intégration de la surface C (`minichat_core::ffi`) contre un faux serveur HTTP écrit à
//! la main avec `std::net::TcpListener` (aucune dépendance ajoutée).
//!
//! Même principe que `client_http.rs`, mais l'appelant est la passerelle C : toutes les assertions
//! passent par des pointeurs `*mut c_char` libérés avec `minichat_free_string` et des poignées
//! `*mut Client` / `*mut StreamHandle`, comme le fera la couche JNI.

use std::io::{BufRead, BufReader, Read, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::{Arc, Mutex};
use std::thread::JoinHandle;

use serde_json::{json, Value};

use minichat_core::ffi::{
    minichat_attach_stream, minichat_client_free, minichat_client_new, minichat_conversation,
    minichat_conversations, minichat_cookies, minichat_delete_conversation, minichat_free_string,
    minichat_login, minichat_priority_engines, minichat_send_stream,
    minichat_set_cookies, minichat_set_priority_engines, minichat_set_push_installation,
    minichat_similar_conversations, minichat_stop_message, minichat_stream_free,
    minichat_stream_next,
};

// -------------------------------------------------------------------------------------------
// Faux serveur HTTP (copie minimale de celui de client_http.rs)
// -------------------------------------------------------------------------------------------

#[derive(Debug, Clone)]
struct CapturedRequest {
    method: String,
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

struct FakeServer {
    url: String,
    requests: Arc<Mutex<Vec<CapturedRequest>>>,
    handle: Option<JoinHandle<()>>,
}

impl FakeServer {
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
                drop(stream);
                if shared_requests.lock().unwrap().len() >= expected_connections {
                    break;
                }
            }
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

/// Attend que le client ferme la connexion après une trame terminale SSE.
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
// Aides FFI
// -------------------------------------------------------------------------------------------

fn c_string(text: &str) -> std::ffi::CString {
    std::ffi::CString::new(text).expect("chaîne C valide")
}

/// Lit et libère une chaîne renvoyée par la passerelle, puis la décode en JSON.
fn read(pointer: *mut std::os::raw::c_char) -> Value {
    assert!(
        !pointer.is_null(),
        "la passerelle ne doit jamais renvoyer nulle part"
    );
    let text = unsafe { std::ffi::CStr::from_ptr(pointer) }
        .to_str()
        .unwrap()
        .to_string();
    minichat_free_string(pointer);
    serde_json::from_str(&text).unwrap()
}

/// Lit une trame du flux : soit une trame SSE, soit la fin `data: null`.
fn next_frame(handle: *mut minichat_core::ffi::StreamHandle) -> Value {
    let frame = read(minichat_stream_next(handle));
    assert_eq!(true, frame["ok"], "trame bien formée : {frame}");
    frame
}

// -------------------------------------------------------------------------------------------
// 1. login : corps JSON, cookies mémorisés puis rejoués en en-tête Cookie
// -------------------------------------------------------------------------------------------

#[test]
fn login_envoie_le_corps_json_et_rejoue_les_cookies() {
    let server = FakeServer::start(2, |request, stream| match request.target.as_str() {
        "/api/login" => {
            assert_eq!("POST", request.method, "login doit être un POST");
            let body: Value = serde_json::from_str(&request.body).expect("corps JSON");
            assert_eq!("anthony", body["username"]);
            assert_eq!("mot-de-passe", body["password"]);
            assert_eq!(true, body["trustDevice"], "trust_device=true transmis");
            assert_eq!("Téléphone", body["deviceName"], "device_name transmis");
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
        "/api/chat/conversations?archived=1" => {
            let cookie = request.header("Cookie").unwrap_or_default();
            assert!(
                cookie.contains("PHPSESSID=abc123"),
                "le cookie doit être rejoué, reçu : « {cookie} »"
            );
            assert_eq!("GET", request.method);
            respond(
                stream,
                "200 OK",
                "application/json",
                r#"{"conversations":[]}"#,
                &[],
            );
        }
        other => panic!("route inattendue : {other}"),
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    assert!(!client.is_null());

    let reply = read(minichat_login(
        client,
        c_string("anthony").as_ptr(),
        c_string("mot-de-passe").as_ptr(),
        true,
        c_string("Téléphone").as_ptr(),
    ));
    assert_eq!(true, reply["ok"], "login accepté : {reply}");
    assert_eq!(true, reply["data"]["authenticated"]);
    assert_eq!(true, reply["data"]["trustedDevice"]);

    // Les cookies reçus sont lisibles via minichat_cookies.
    let cookies = read(minichat_cookies(client));
    assert_eq!(true, cookies["ok"], "{cookies}");
    assert_eq!("abc123", cookies["data"]["cookies"]["PHPSESSID"]);

    // setCookies fait l'aller-retour : on repose le jar lu ci-dessus.
    let jar = c_string(&cookies["data"].to_string());
    let reply = read(minichat_set_cookies(client, jar.as_ptr()));
    assert_eq!(true, reply["ok"], "{reply}");

    // Le cookie est rejoué à l'appel suivant (vérifié côté serveur).
    let reply = read(minichat_conversations(client, true));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(json!([]), reply["data"], "liste vide décodée");

    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 2. conversations : liste ; conversation : détail avec messages et sources
// -------------------------------------------------------------------------------------------

#[test]
fn conversations_et_conversation_decode_la_liste_puis_le_detail() {
    let list_body = concat!(
        r#"{"conversations":[{"id":7,"title":"Courses","archived":false,"#,
        r#""createdAt":"2026-12-08T14:32:07+01:00","updatedAt":"2026-12-08T14:35:11+01:00","#,
        r#""lastMessagePreview":"Un aperçu."}]}"#
    );
    let detail_body = concat!(
        r#"{"id":7,"title":"Courses","archived":false,"#,
        r#""createdAt":"2026-12-08T14:32:07+01:00","updatedAt":"2026-12-08T14:35:11+01:00","#,
        r#""messages":["#,
        r#"{"id":1,"role":"user","content":"Bonjour","mode":"local","level":"standard","#,
        r#""status":"done","createdAt":"2026-12-08T14:32:08+01:00"},"#,
        r#"{"id":2,"role":"assistant","content":"Salut","mode":"local","level":"deep","#,
        r#""status":"done","sources":[{"id":3,"title":"Doc","url":"https://example.test"}],"#,
        r#""createdAt":"2026-12-08T14:32:09+01:00"}]}"#
    );

    let server = FakeServer::start(2, move |request, stream| match request.target.as_str() {
        "/api/chat/conversations" => {
            assert_eq!("GET", request.method);
            respond(stream, "200 OK", "application/json", list_body, &[]);
        }
        "/api/chat/conversations/7" => {
            assert_eq!("GET", request.method);
            respond(stream, "200 OK", "application/json", detail_body, &[]);
        }
        other => panic!("route inattendue : {other}"),
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    assert!(!client.is_null());

    let reply = read(minichat_conversations(client, false));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(1, reply["data"].as_array().unwrap().len());
    assert_eq!("Courses", reply["data"][0]["title"]);
    assert_eq!("Un aperçu.", reply["data"][0]["lastMessagePreview"]);

    let reply = read(minichat_conversation(client, 7));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(2, reply["data"]["messages"].as_array().unwrap().len());
    assert_eq!("user", reply["data"]["messages"][0]["role"]);
    assert_eq!("assistant", reply["data"]["messages"][1]["role"]);
    assert_eq!(
        "https://example.test",
        reply["data"]["messages"][1]["sources"][0]["url"],
        "les sources du message assistant sont décodées"
    );

    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 3. flux SSE complet : created, stage, token, done ; puis data: null
// -------------------------------------------------------------------------------------------

#[test]
fn flux_sse_complet_trames_en_ordre_puis_fin_du_flux() {
    let sse_body = concat!(
        ": keep-alive\r\n\r\n",
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: stage\r\ndata: {\"stage\":\"thinking\",\"message\":\"Réflexion…\",\"progress\":5,\"eta_seconds\":9}\r\n\r\n",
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
        let sent: Value = serde_json::from_str(&request.body).expect("corps JSON");
        assert_eq!("Résume le devis", sent["content"]);
        assert_eq!("pro", sent["mode"], "mode explicite transmis");
        // Alias historique « deep » : le cœur l'envoie normalisé en « local ».
        assert_eq!("local", sent["level"], "niveau explicite transmis, alias normalisé");
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        hold_until_client_closes(stream);
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    assert!(!client.is_null());
    let handle = minichat_send_stream(
        client,
        7,
        c_string("Résume le devis").as_ptr(),
        c_string("pro").as_ptr(),
        c_string("deep").as_ptr(),
    );
    assert!(!handle.is_null(), "le flux doit s'ouvrir");

    let mut kinds: Vec<(String, bool)> = Vec::new();
    let mut tokens = String::new();
    let mut last: Option<Value> = None;
    loop {
        let frame = next_frame(handle);
        if frame["data"].is_null() {
            break;
        }
        let data = &frame["data"];
        let kind = data["kind"].as_str().unwrap().to_string();
        let terminal = data["terminal"].as_bool().unwrap();
        if kind == "token" {
            tokens.push_str(data["text"].as_str().unwrap());
        }
        last = Some(data.clone());
        kinds.push((kind, terminal));
    }

    assert_eq!(
        vec![
            ("created".to_string(), false),
            ("stage".to_string(), false),
            ("token".to_string(), false),
            ("token".to_string(), false),
            ("done".to_string(), true),
        ],
        kinds,
        "ordre des trames et drapeaux terminaux (keep-alive ignoré)"
    );
    assert_eq!("Le chat", tokens, "texte des tokens concaténé dans l'ordre");
    let done = last.unwrap();
    assert_eq!("Le chat", done["content"]);
    assert_eq!("https://example.test", done["sources"][0]["url"]);

    minichat_stream_free(handle);
    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 4a. trame error : terminal=true, transmise au consommateur
// -------------------------------------------------------------------------------------------

#[test]
fn trame_error_est_transmise_avec_terminal_vrai() {
    let sse_body = concat!(
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: error\r\ndata: {\"messageId\":42,\"message\":\"Moteur indisponible.\"}\r\n\r\n",
    );

    let server = FakeServer::start(1, move |_request, stream| {
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        hold_until_client_closes(stream);
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    let handle = minichat_send_stream(
        client,
        7,
        c_string("Bonjour").as_ptr(),
        std::ptr::null(),
        std::ptr::null(),
    );
    assert!(!handle.is_null());

    let created = next_frame(handle);
    assert_eq!("created", created["data"]["kind"]);
    assert_eq!(false, created["data"]["terminal"]);

    let error = next_frame(handle);
    assert_eq!("error", error["data"]["kind"]);
    assert_eq!(true, error["data"]["terminal"], "error est terminale");
    assert_eq!("Moteur indisponible.", error["data"]["message"]);

    let end = next_frame(handle);
    assert!(end["data"].is_null(), "fin du flux après la trame error");

    minichat_stream_free(handle);
    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 4b. fermeture sans trame terminale : trame failure d'erreur incomplete_stream
// -------------------------------------------------------------------------------------------

#[test]
fn fermeture_sans_trame_terminal_produit_une_trame_failure_incomplete_stream() {
    let sse_body = concat!(
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: token\r\ndata: {\"text\":\"Le \",\"progress\":10,\"tokens_estimated\":120,\"eta_seconds\":8}\r\n\r\n",
    );

    let server = FakeServer::start(1, move |_request, stream| {
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        // Pas de trame terminale : la socket ferme dès la fin du gestionnaire.
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    let handle = minichat_send_stream(
        client,
        7,
        c_string("Bonjour").as_ptr(),
        std::ptr::null(),
        std::ptr::null(),
    );
    assert!(!handle.is_null());

    let created = next_frame(handle);
    assert_eq!("created", created["data"]["kind"]);
    let token = next_frame(handle);
    assert_eq!("token", token["data"]["kind"]);

    let failure = next_frame(handle);
    assert_eq!("failure", failure["data"]["kind"], "{failure}");
    assert_eq!(
        "incomplete_stream", failure["data"]["error"]["kind"],
        "l'erreur de flux incomplet est qualifiée"
    );

    let end = next_frame(handle);
    assert!(end["data"].is_null(), "fin du flux après la trame failure");

    minichat_stream_free(handle);
    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 5. réponse HTTP 409 : enveloppe kind "status", code 409, message du serveur
// -------------------------------------------------------------------------------------------

#[test]
fn reponse_409_produit_une_enveloppe_status_avec_le_message_du_serveur() {
    const MESSAGE: &str = "Une réponse est déjà en cours de génération.";
    let server = FakeServer::start(1, move |request, stream| {
        assert_eq!("/api/chat/conversations", request.target);
        respond(
            stream,
            "409 Conflict",
            "application/json",
            r#"{"error":"Une réponse est déjà en cours de génération."}"#,
            &[],
        );
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    let reply = read(minichat_conversations(client, false));
    assert_eq!(false, reply["ok"], "{reply}");
    assert_eq!("status", reply["error"]["kind"]);
    assert_eq!(409, reply["error"]["code"]);
    assert_eq!(MESSAGE, reply["error"]["message"]);

    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 6. stop_message : POST ; delete_conversation : DELETE
// -------------------------------------------------------------------------------------------

#[test]
fn stop_message_et_delete_conversation_emettent_post_et_delete() {
    let server = FakeServer::start(2, move |request, stream| match request.target.as_str() {
        "/api/chat/conversations/7/messages/42/stop" => {
            assert_eq!("POST", request.method);
            respond(stream, "204 No Content", "application/json", "", &[]);
        }
        "/api/chat/conversations/7" => {
            assert_eq!("DELETE", request.method);
            respond(stream, "204 No Content", "application/json", "", &[]);
        }
        other => panic!("route inattendue : {other}"),
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());

    let reply = read(minichat_stop_message(client, 7, 42));
    assert_eq!(true, reply["ok"], "{reply}");

    let reply = read(minichat_delete_conversation(client, 7));
    assert_eq!(true, reply["ok"], "{reply}");

    assert_eq!(
        "POST", server.request(0).method,
        "stop_message doit émettre un POST"
    );
    assert_eq!(
        "DELETE", server.request(1).method,
        "delete_conversation doit émettre un DELETE"
    );

    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 7. stream_free : libère la poignée sans bloquer, même pendant un flux actif
// -------------------------------------------------------------------------------------------

#[test]
fn stream_free_libere_la_poignee_sans_bloquer() {
    let sse_body = concat!(
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: done\r\ndata: {\"messageId\":42,\"status\":\"done\",\"content\":\"Fini\",\"sources\":[]}\r\n\r\n",
    );

    let server = FakeServer::start(1, move |_request, stream| {
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        hold_until_client_closes(stream);
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());

    // Flux consommé jusqu'au bout puis libéré.
    let handle = minichat_send_stream(
        client,
        7,
        c_string("Bonjour").as_ptr(),
        std::ptr::null(),
        std::ptr::null(),
    );
    assert!(!handle.is_null());
    loop {
        let frame = next_frame(handle);
        if frame["data"].is_null() {
            break;
        }
    }
    let start = std::time::Instant::now();
    minichat_stream_free(handle);
    assert!(
        start.elapsed() < std::time::Duration::from_secs(2),
        "stream_free doit rendre la main immédiatement"
    );

    // Libération immédiate d'un flux à peine ouvert : le fil de lecture doit s'arrêter sans
    // bloquer la fin du test (le Drop de FakeServer joindrait sinon un fil récalcitrant).
    let handle = minichat_send_stream(
        client,
        7,
        c_string("Encore").as_ptr(),
        std::ptr::null(),
        std::ptr::null(),
    );
    assert!(!handle.is_null());
    std::thread::sleep(std::time::Duration::from_millis(50));
    minichat_stream_free(handle);

    // Poignée nulle : `stream_next` renvoie une enveloppe d'erreur, pas de plantage.
    let reply = read(minichat_stream_next(std::ptr::null_mut()));
    assert_eq!(false, reply["ok"]);
    assert_eq!("invalid", reply["error"]["kind"]);

    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 8. moteurs prioritaires : GET puis PUT normalisé ; JSON invalide refusé localement
// -------------------------------------------------------------------------------------------

#[test]
fn moteurs_prioritaires_get_put_et_refus_d_un_json_invalide() {
    let server = FakeServer::start(2, move |request, stream| match request.target.as_str() {
        "/api/chat/priority-engines" if request.method == "GET" => {
            respond(
                stream,
                "200 OK",
                "application/json",
                r#"{"engines":["brave","wikipedia"]}"#,
                &[],
            );
        }
        "/api/chat/priority-engines" => {
            assert_eq!("PUT", request.method, "l'enregistrement est un PUT");
            let body: Value = serde_json::from_str(&request.body).expect("corps JSON");
            assert_eq!(
                json!(["brave", "wikipedia"]),
                body["engines"],
                "corps normalisé : minuscules, doublons supprimés, ordre conservé"
            );
            respond(
                stream,
                "200 OK",
                "application/json",
                r#"{"engines":["brave","wikipedia"]}"#,
                &[],
            );
        }
        other => panic!("route inattendue : {other}"),
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    assert!(!client.is_null());

    let reply = read(minichat_priority_engines(client));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(json!(["brave", "wikipedia"]), reply["data"]["engines"]);

    let reply = read(minichat_set_priority_engines(
        client,
        c_string(r#"["Brave","BRAVE"," brave ","wikipedia"]"#).as_ptr(),
    ));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(json!(["brave", "wikipedia"]), reply["data"]["engines"]);

    // JSON qui n'est pas un tableau de chaînes : enveloppe `invalid`, sans requête réseau.
    let reply = read(minichat_set_priority_engines(
        client,
        c_string("{\"engines\":\"pas-un-tableau\"}").as_ptr(),
    ));
    assert_eq!(false, reply["ok"], "{reply}");
    assert_eq!("invalid", reply["error"]["kind"]);

    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 9. conversations similaires : exclusion conditionnelle (exclude_id <= 0 ⇒ champ omis)
// -------------------------------------------------------------------------------------------

#[test]
fn conversations_similaires_exclusion_conditionnelle_et_decodage() {
    let server = FakeServer::start(2, move |request, stream| {
        assert_eq!(
            "/api/chat/similar-conversations", request.target,
            "chemin exact des conversations similaires"
        );
        assert_eq!("POST", request.method);
        let body: Value = serde_json::from_str(&request.body).expect("corps JSON");
        assert_eq!("Devis toiture", body["content"], "contenu transmis");
        if body["excludeConversationId"].is_null() {
            assert!(
                !request.body.contains("excludeConversationId"),
                "exclude_id = 0 doit omettre le champ, corps : « {} »",
                request.body
            );
            respond(stream, "200 OK", "application/json", r#"{"conversations":[]}"#, &[]);
        } else {
            assert_eq!(7, body["excludeConversationId"], "exclusion transmise");
            respond(
                stream,
                "200 OK",
                "application/json",
                r#"{"conversations":[{"id":3,"title":"Devis toiture","updatedAt":"2026-12-08T14:35:11+01:00","score":12}]}"#,
                &[],
            );
        }
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    assert!(!client.is_null());

    let reply = read(minichat_similar_conversations(
        client,
        c_string("Devis toiture").as_ptr(),
        7,
    ));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(1, reply["data"]["conversations"].as_array().unwrap().len());
    assert_eq!(3, reply["data"]["conversations"][0]["id"]);
    assert_eq!("Devis toiture", reply["data"]["conversations"][0]["title"]);

    // exclude_id = 0 : aucune exclusion, le champ ne doit pas être émis.
    let reply = read(minichat_similar_conversations(
        client,
        c_string("Devis toiture").as_ptr(),
        0,
    ));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(json!([]), reply["data"]["conversations"]);

    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 10. set_push_installation : enregistrement, effacement, refus local ; en-tête sur les envois
// -------------------------------------------------------------------------------------------

#[test]
fn set_push_installation_enregistre_efface_refuse_et_equipe_les_envois() {
    const PUSH: &str = "0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0";
    let sse_body = concat!(
        "event: created\r\ndata: {\"messageId\":42}\r\n\r\n",
        "event: done\r\ndata: {\"messageId\":42,\"status\":\"done\",\"content\":\"Fini\",\"sources\":[]}\r\n\r\n",
    );

    let server = FakeServer::start(2, move |request, stream| match request.target.as_str() {
        "/api/chat/priority-engines" => {
            assert_eq!("GET", request.method);
            assert!(
                request.header("X-Push-Installation").is_none(),
                "l'en-tête push ne part que sur les envois de message"
            );
            respond(
                stream,
                "200 OK",
                "application/json",
                r#"{"engines":[]}"#,
                &[],
            );
        }
        "/api/chat/conversations/7/messages/stream" => {
            assert_eq!("POST", request.method);
            assert_eq!(
                Some(PUSH),
                request.header("X-Push-Installation"),
                "l'en-tête push doit être exact sur l'envoi du message"
            );
            respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
            hold_until_client_closes(stream);
        }
        other => panic!("route inattendue : {other}"),
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    assert!(!client.is_null());

    let reply = read(minichat_set_push_installation(
        client,
        c_string(PUSH).as_ptr(),
    ));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(PUSH, reply["data"]["pushInstallation"]);

    let reply = read(minichat_set_push_installation(
        client,
        c_string("pas-valide").as_ptr(),
    ));
    assert_eq!(false, reply["ok"], "{reply}");
    assert_eq!("invalid", reply["error"]["kind"], "{reply}");

    let reply = read(minichat_set_push_installation(client, std::ptr::null()));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(true, reply["data"]["pushInstallation"].is_null(), "{reply}");

    // On repose une identité valide puis on envoie : l'en-tête part (vérifié côté serveur).
    let reply = read(minichat_set_push_installation(
        client,
        c_string(PUSH).as_ptr(),
    ));
    assert_eq!(true, reply["ok"], "{reply}");

    let handle = minichat_send_stream(
        client,
        7,
        c_string("Bonjour").as_ptr(),
        std::ptr::null(),
        std::ptr::null(),
    );
    assert!(!handle.is_null());
    loop {
        let frame = next_frame(handle);
        if frame["data"].is_null() {
            break;
        }
    }
    minichat_stream_free(handle);

    let reply = read(minichat_priority_engines(client));
    assert_eq!(true, reply["ok"], "{reply}");
    assert_eq!(json!([]), reply["data"]["engines"]);

    minichat_client_free(client);
}

// -------------------------------------------------------------------------------------------
// 11. attach_stream : ré-attachement en GET, trames rejouées jusqu'à data:null
// -------------------------------------------------------------------------------------------

#[test]
fn attach_stream_rejoue_les_trames_en_get_jusqu_a_la_fin() {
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
        respond(stream, "200 OK", "text/event-stream", sse_body, &[]);
        hold_until_client_closes(stream);
    });

    let client = minichat_client_new(c_string(&server.url).as_ptr());
    assert!(!client.is_null());

    let handle = minichat_attach_stream(client, 9, 55);
    assert!(!handle.is_null(), "le ré-attachement doit s'ouvrir");

    let mut kinds: Vec<String> = Vec::new();
    let mut tokens = String::new();
    let mut done: Option<Value> = None;
    loop {
        let frame = next_frame(handle);
        if frame["data"].is_null() {
            break;
        }
        let data = &frame["data"];
        let kind = data["kind"].as_str().unwrap().to_string();
        if kind == "token" {
            tokens.push_str(data["text"].as_str().unwrap());
        }
        if kind == "done" {
            done = Some(data.clone());
        }
        kinds.push(kind);
    }

    assert_eq!(
        vec![
            "created".to_string(),
            "stage".to_string(),
            "links".to_string(),
            "token".to_string(),
            "token".to_string(),
            "done".to_string(),
        ],
        kinds,
        "ordre des trames rejouées (keep-alive ignoré)"
    );
    assert_eq!("Le chat", tokens, "texte des tokens concaténé dans l'ordre");
    let done = done.expect("trame done reçue");
    assert_eq!("Le chat", done["content"]);
    assert_eq!("https://example.test", done["sources"][0]["url"]);

    minichat_stream_free(handle);
    minichat_client_free(client);
}
