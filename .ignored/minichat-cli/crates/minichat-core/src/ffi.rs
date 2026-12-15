//! Surface C stable du cœur, consommée par l'application Android.
//!
//! Les fonctions de ce module ne manipulent que des pointeurs et des chaînes JSON : elles forment
//! l'interface binaire (`libminichat_core.so`) qu'appelle la couche JNI (`jni_bridge`, activée par
//! la caractéristique `jni`). Séparer les deux permet de tester toute la logique de la passerelle en
//! Rust pur, sans machine virtuelle Java.
//!
//! Convention de retour : chaque fonction renvoie une chaîne JSON allouée par Rust, à libérer avec
//! [`minichat_free_string`]. Le succès est enveloppé dans `{"ok":true,"data":…}`, l'échec dans
//! `{"ok":false,"error":{"kind":…,"code":…,"message":…}}`. Un pointeur nul en retour signale
//! seulement l'impossibilité de créer une ressource (client ou flux) : les arguments refusés sont
//! sinon décrits par l'enveloppe d'erreur.
//!
//! Le flux SSE ne peut pas tenir dans un aller-retour : [`minichat_send_stream`] démarre un thread
//! qui lit les trames et les dépose dans une file, et [`minichat_stream_next`] les retire une à une
//! (bloquant). `data: null` signifie « flux terminé ».

use std::ffi::{CStr, CString};
use std::os::raw::c_char;
use std::str::FromStr;
use std::sync::mpsc::{self, Receiver, Sender};

use serde_json::{json, Value};

use crate::client::{Client, Control};
use crate::cookies::CookieJar;
use crate::error::{Error, Result};
use crate::models::{Level, MessageRequest, Mode, SimilarRequest};
use crate::sse::StreamEvent;

// --- Enveloppes ------------------------------------------------------------------------------

fn envelope_ok(data: Value) -> String {
    json!({ "ok": true, "data": data }).to_string()
}

fn envelope_error(err: &Error) -> String {
    json!({ "ok": false, "error": describe(err) }).to_string()
}

/// Description structurée d'une erreur, destinée à l'interface Kotlin : le `kind` permet de
/// distinguer une session expirée d'une panne réseau sans analyser le message.
fn describe(err: &Error) -> Value {
    let message = match err.server_message() {
        Some(server) if !server.is_empty() => server.to_string(),
        _ => err.to_string(),
    };
    match err {
        Error::Status { code, .. } => json!({ "kind": "status", "code": code, "message": message }),
        Error::Transport(_) => json!({ "kind": "transport", "message": message }),
        Error::Json(_) => json!({ "kind": "json", "message": message }),
        Error::Io(_) => json!({ "kind": "io", "message": message }),
        Error::Invalid(_) => json!({ "kind": "invalid", "message": message }),
        Error::IncompleteStream => json!({ "kind": "incomplete_stream", "message": message }),
    }
}

fn reply(result: Result<Value>) -> *mut c_char {
    match result {
        Ok(data) => into_c_string(envelope_ok(data)),
        Err(err) => into_c_string(envelope_error(&err)),
    }
}

/// Transfère une chaîne au code appelant, qui la libérera avec [`minichat_free_string`].
fn into_c_string(text: String) -> *mut c_char {
    match CString::new(text) {
        Ok(value) => value.into_raw(),
        // Un NUL interne ne peut pas traverser l'interface C. `serde_json` n'en produit jamais ;
        // par sécurité on renvoie une erreur explicite plutôt qu'un pointeur nul ambigu.
        Err(_) => CString::new(
            r#"{"ok":false,"error":{"kind":"invalid","message":"réponse non transmissible"}}"#,
        )
        .map(CString::into_raw)
        .unwrap_or(std::ptr::null_mut()),
    }
}

// --- Lecture des arguments -------------------------------------------------------------------

/// Lit un argument C optionnel : `Ok(None)` si le pointeur est nul.
///
/// # Safety
///
/// `value` doit être nul ou désigner une chaîne C valide terminée par un octet nul.
unsafe fn optional_str<'a>(value: *const c_char) -> Result<Option<&'a str>> {
    if value.is_null() {
        return Ok(None);
    }
    match CStr::from_ptr(value).to_str() {
        Ok(text) => Ok(Some(text)),
        Err(_) => Err(Error::Invalid("argument non UTF-8".to_string())),
    }
}

unsafe fn required_str<'a>(value: *const c_char, name: &str) -> Result<&'a str> {
    optional_str(value)?.ok_or_else(|| Error::Invalid(format!("argument « {name} » manquant")))
}

/// Emprunte le client détenu par Kotlin.
///
/// # Safety
///
/// `client` doit provenir de [`minichat_client_new`] et ne pas avoir été libéré.
unsafe fn client_ref<'a>(client: *mut Client) -> Result<&'a mut Client> {
    client
        .as_mut()
        .ok_or_else(|| Error::Invalid("client nul".to_string()))
}

// --- Cycle de vie ----------------------------------------------------------------------------

/// Crée un client pour `base_url` ; renvoie un pointeur nul si l'URL est illisible.
#[no_mangle]
pub extern "C" fn minichat_client_new(base_url: *const c_char) -> *mut Client {
    match unsafe { required_str(base_url, "base_url") } {
        Ok(base_url) => Box::into_raw(Box::new(Client::new(base_url))),
        Err(_) => std::ptr::null_mut(),
    }
}

/// Libère un client et sa poignée de flux éventuelle.
///
/// # Safety
///
/// `client` doit provenir de [`minichat_client_new`] et ne pas être réutilisé ensuite.
#[no_mangle]
pub extern "C" fn minichat_client_free(client: *mut Client) {
    if !client.is_null() {
        drop(unsafe { Box::from_raw(client) });
    }
}

/// Libère une chaîne renvoyée par une fonction de ce module.
///
/// # Safety
///
/// `value` doit être nul ou provenir d'une fonction de ce module, et n'être libéré qu'une fois.
#[no_mangle]
pub extern "C" fn minichat_free_string(value: *mut c_char) {
    if !value.is_null() {
        drop(unsafe { CString::from_raw(value) });
    }
}

// --- Authentification ------------------------------------------------------------------------

/// `POST /api/login`. Les cookies posés sont ensuite lisibles via [`minichat_cookies`].
#[no_mangle]
pub extern "C" fn minichat_login(
    client: *mut Client,
    username: *const c_char,
    password: *const c_char,
    trust_device: bool,
    device_name: *const c_char,
) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        let username = unsafe { required_str(username, "username") }?;
        let password = unsafe { required_str(password, "password") }?;
        let device_name = unsafe { optional_str(device_name) }?;
        let response = client.login(username, password, trust_device, device_name)?;
        Ok(serde_json::to_value(response)?)
    })();
    reply(result)
}

/// `GET /api/session`.
#[no_mangle]
pub extern "C" fn minichat_session(client: *mut Client) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        Ok(serde_json::to_value(client.session()?)?)
    })();
    reply(result)
}

/// `POST /api/logout`, puis vidage du jar.
#[no_mangle]
pub extern "C" fn minichat_logout(client: *mut Client) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        client.logout()?;
        Ok(Value::Null)
    })();
    reply(result)
}

/// Cookies courants, sous la forme sérialisée de [`CookieJar`] : l'application les range dans son
/// stockage chiffré et les restaure au démarrage avec [`minichat_set_cookies`].
#[no_mangle]
pub extern "C" fn minichat_cookies(client: *mut Client) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        Ok(serde_json::to_value(&client.jar)?)
    })();
    reply(result)
}

/// Remplace le jar par celui fourni (JSON produit par [`minichat_cookies`]).
#[no_mangle]
pub extern "C" fn minichat_set_cookies(client: *mut Client, cookies: *const c_char) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        let raw = unsafe { required_str(cookies, "cookies") }?;
        client.jar = serde_json::from_str::<CookieJar>(raw)?;
        Ok(Value::Null)
    })();
    reply(result)
}

// --- Conversations ---------------------------------------------------------------------------

/// `GET /api/chat/conversations` (`archived` = liste des archives).
#[no_mangle]
pub extern "C" fn minichat_conversations(client: *mut Client, archived: bool) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        Ok(serde_json::to_value(client.conversations(archived)?)?)
    })();
    reply(result)
}

/// `POST /api/chat/conversations` ; `title` peut être nul pour laisser le serveur nommer.
#[no_mangle]
pub extern "C" fn minichat_create_conversation(
    client: *mut Client,
    title: *const c_char,
) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        let title = unsafe { optional_str(title) }?;
        Ok(serde_json::to_value(client.create_conversation(title)?)?)
    })();
    reply(result)
}

/// `GET /api/chat/conversations/{id}`.
#[no_mangle]
pub extern "C" fn minichat_conversation(client: *mut Client, conversation_id: i64) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        Ok(serde_json::to_value(client.conversation(conversation_id)?)?)
    })();
    reply(result)
}

/// `DELETE /api/chat/conversations/{id}` (409 si une génération est en cours).
#[no_mangle]
pub extern "C" fn minichat_delete_conversation(
    client: *mut Client,
    conversation_id: i64,
) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        client.delete_conversation(conversation_id)?;
        Ok(Value::Null)
    })();
    reply(result)
}

/// `PATCH /api/chat/conversations/{id}/archive`.
#[no_mangle]
pub extern "C" fn minichat_archive_conversation(
    client: *mut Client,
    conversation_id: i64,
    archived: bool,
) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        Ok(serde_json::to_value(
            client.archive(conversation_id, archived)?,
        )?)
    })();
    reply(result)
}

/// `GET /api/chat/quota`.
#[no_mangle]
pub extern "C" fn minichat_quota(client: *mut Client) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        Ok(serde_json::to_value(client.quota()?)?)
    })();
    reply(result)
}

/// `GET /api/chat/preferences` : préférences du profil, dont `defaultMode` (mode Minichat par
/// défaut) et `labels` d'affichage des modes.
#[no_mangle]
pub extern "C" fn minichat_chat_preferences(client: *mut Client) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        Ok(serde_json::to_value(client.preferences()?)?)
    })();
    reply(result)
}

/// `GET /api/chat/priority-engines`.
#[no_mangle]
pub extern "C" fn minichat_priority_engines(client: *mut Client) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        Ok(serde_json::to_value(client.priority_engines()?)?)
    })();
    reply(result)
}

/// `PUT /api/chat/priority-engines`. `engines_json` est un tableau JSON de chaînes ; tout autre
/// contenu est refusé localement par une enveloppe `invalid`, sans requête réseau.
#[no_mangle]
pub extern "C" fn minichat_set_priority_engines(
    client: *mut Client,
    engines_json: *const c_char,
) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        let raw = unsafe { required_str(engines_json, "engines_json") }?;
        let engines: Vec<String> = serde_json::from_str(raw)
            .map_err(|_| Error::Invalid("tableau de moteurs invalide".to_string()))?;
        Ok(serde_json::to_value(client.set_priority_engines(&engines)?)?)
    })();
    reply(result)
}

/// `POST /api/chat/similar-conversations`. Un `exclude_id` nul ou négatif omet l'exclusion.
#[no_mangle]
pub extern "C" fn minichat_similar_conversations(
    client: *mut Client,
    content: *const c_char,
    exclude_id: i64,
) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        let content = unsafe { required_str(content, "content") }?.to_string();
        let request = SimilarRequest {
            content,
            exclude_conversation_id: (exclude_id > 0).then_some(exclude_id),
        };
        Ok(json!({ "conversations": client.similar_conversations(&request)? }))
    })();
    reply(result)
}

/// Enregistre (ou efface si `value` est nul) l'identité d'installation poussée. Une valeur mal
/// formée est refusée par une enveloppe `invalid`, sans requête réseau.
#[no_mangle]
pub extern "C" fn minichat_set_push_installation(
    client: *mut Client,
    value: *const c_char,
) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        let value = unsafe { optional_str(value) }?;
        client.set_push_installation(value)?;
        Ok(json!({ "pushInstallation": client.push_installation() }))
    })();
    reply(result)
}

// --- Messages --------------------------------------------------------------------------------

/// `POST /api/chat/conversations/{id}/messages/{message_id}/stop`.
#[no_mangle]
pub extern "C" fn minichat_stop_message(
    client: *mut Client,
    conversation_id: i64,
    message_id: i64,
) -> *mut c_char {
    let result = (|| -> Result<Value> {
        let client = unsafe { client_ref(client)? };
        client.stop_message(conversation_id, message_id)?;
        Ok(Value::Null)
    })();
    reply(result)
}

/// Poignée d'un flux SSE en cours de lecture.
pub struct StreamHandle {
    events: Receiver<Value>,
}

/// Opération confiée au thread de flux.
enum StreamOp {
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

/// Démarre `POST …/messages/stream` et renvoie la poignée à consommer par
/// [`minichat_stream_next`]. Un pointeur nul signale un argument refusé (client ou mode invalide).
#[no_mangle]
pub extern "C" fn minichat_send_stream(
    client: *mut Client,
    conversation_id: i64,
    content: *const c_char,
    mode: *const c_char,
    level: *const c_char,
) -> *mut StreamHandle {
    let prepared = (|| -> Result<(&Client, StreamOp)> {
        let client = unsafe { client_ref(client)? };
        let content = unsafe { required_str(content, "content") }?.to_string();
        let mode = match unsafe { optional_str(mode) }? {
            Some(value) => Mode::from_str(value)?,
            None => Mode::default(),
        };
        let level = match unsafe { optional_str(level) }? {
            Some(value) => Level::from_str(value)?,
            None => Level::default(),
        };
        Ok((client, StreamOp::Send {
            conversation_id,
            request: MessageRequest {
                content,
                mode,
                level,
            },
        }))
    })();

    match prepared {
        Ok((client, op)) => start_stream(client, op),
        Err(_) => std::ptr::null_mut(),
    }
}

/// Reprend `POST …/messages/{message_id}/retry` en flux.
#[no_mangle]
pub extern "C" fn minichat_retry_stream(
    client: *mut Client,
    conversation_id: i64,
    message_id: i64,
) -> *mut StreamHandle {
    match unsafe { client_ref(client) } {
        Ok(client) => start_stream(
            client,
            StreamOp::Retry {
                conversation_id,
                message_id,
            },
        ),
        Err(_) => std::ptr::null_mut(),
    }
}

/// Ré-attache `GET …/messages/{message_id}/stream` (génération déjà lancée) : mêmes trames que
/// [`minichat_send_stream`], mais sans rien déclencher côté serveur.
#[no_mangle]
pub extern "C" fn minichat_attach_stream(
    client: *mut Client,
    conversation_id: i64,
    message_id: i64,
) -> *mut StreamHandle {
    match unsafe { client_ref(client) } {
        Ok(client) => start_stream(
            client,
            StreamOp::Attach {
                conversation_id,
                message_id,
            },
        ),
        Err(_) => std::ptr::null_mut(),
    }
}

/// Retire la trame suivante du flux ; bloque jusqu'à son arrivée.
///
/// `{"ok":true,"data":{"kind":…}}` décrit une trame SSE, `{"ok":false,"error":{…}}` signale un flux
/// invalide (poignée nulle ou libérée), et `{"ok":true,"data":null}` annonce la fin du flux. Une
/// panne survenue pendant la lecture arrive comme une trame `kind: "failure"` portant son erreur,
/// suivie de `data: null`.
///
/// # Safety
///
/// `handle` doit provenir de [`minichat_send_stream`], [`minichat_retry_stream`] ou
/// [`minichat_attach_stream`].
#[no_mangle]
pub extern "C" fn minichat_stream_next(handle: *mut StreamHandle) -> *mut c_char {
    let Some(handle) = (unsafe { handle.as_mut() }) else {
        return into_c_string(envelope_error(&Error::Invalid("flux nul".to_string())));
    };
    match handle.events.recv() {
        Ok(event) => into_c_string(envelope_ok(event)),
        // L'émetteur est tombé : le flux est terminé, l'erreur éventuelle a déjà été transmise.
        Err(_) => into_c_string(envelope_ok(Value::Null)),
    }
}

/// Libère la poignée ; le thread de lecture s'arrête à la trame suivante.
///
/// # Safety
///
/// `handle` doit provenir de [`minichat_send_stream`], [`minichat_retry_stream`] ou
/// [`minichat_attach_stream`].
#[no_mangle]
pub extern "C" fn minichat_stream_free(handle: *mut StreamHandle) {
    if !handle.is_null() {
        drop(unsafe { Box::from_raw(handle) });
    }
}

/// Ouvre le flux sur un thread dédié. Le thread travaille sur un client reconstruit à partir de
/// l'URL et des cookies : le client de l'application reste disponible pour `stop` pendant toute la
/// génération.
fn start_stream(client: &Client, op: StreamOp) -> *mut StreamHandle {
    let (sender, events) = mpsc::channel();
    let mut stream_client = Client::with_jar(client.base_url(), client.jar.clone());
    // L'identité d'installation push doit survivre à la reconstruction du client, sans quoi aucun
    // envoi fait depuis Android ne déclencherait de notification de fin.
    if let Some(installation) = client.push_installation() {
        let _ = stream_client.set_push_installation(Some(installation));
    }
    let spawned = std::thread::Builder::new()
        .name("minichat-sse".to_string())
        .spawn(move || run_stream(stream_client, op, sender));

    match spawned {
        Ok(_) => Box::into_raw(Box::new(StreamHandle { events })),
        Err(_) => std::ptr::null_mut(),
    }
}

fn run_stream(mut client: Client, op: StreamOp, sender: Sender<Value>) {
    let mut emit = |event: &StreamEvent| -> Control {
        match sender.send(stream_event_json(event)) {
            Ok(()) => Control::Continue,
            // L'interface a libéré la poignée : inutile de continuer à lire le flux.
            Err(_) => Control::Break,
        }
    };

    let result = match op {
        StreamOp::Send {
            conversation_id,
            request,
        } => client.send_message_stream_controlled(conversation_id, &request, &mut emit),
        StreamOp::Retry {
            conversation_id,
            message_id,
        } => client.retry_message_stream_controlled(conversation_id, message_id, &mut emit),
        StreamOp::Attach {
            conversation_id,
            message_id,
        } => client.attach_message_stream_controlled(conversation_id, message_id, &mut emit),
    };

    if let Err(err) = result {
        let _ = sender.send(json!({ "kind": "failure", "error": describe(&err) }));
    }
}

/// Traduction d'une trame SSE en objet JSON, avec des clés camelCase pour Kotlin.
fn stream_event_json(event: &StreamEvent) -> Value {
    let terminal = event.is_terminal();
    let mut value = match event {
        StreamEvent::Created { message_id } => json!({
            "kind": "created",
            "messageId": message_id,
        }),
        StreamEvent::Notice { message } => json!({
            "kind": "notice",
            "message": message,
        }),
        StreamEvent::Stage {
            stage,
            message,
            progress,
            eta_seconds,
        } => json!({
            "kind": "stage",
            "stage": stage,
            "message": message,
            "progress": progress,
            "etaSeconds": eta_seconds,
        }),
        StreamEvent::Links { links } => json!({
            "kind": "links",
            "links": links,
        }),
        StreamEvent::Token {
            text,
            progress,
            tokens_estimated,
            eta_seconds,
        } => json!({
            "kind": "token",
            "text": text,
            "progress": progress,
            "tokensEstimated": tokens_estimated,
            "etaSeconds": eta_seconds,
        }),
        StreamEvent::Waiting {
            message_id,
            message,
            retry_seconds,
        } => json!({
            "kind": "waiting",
            "messageId": message_id,
            "message": message,
            "retrySeconds": retry_seconds,
        }),
        StreamEvent::Done {
            message_id,
            content,
            sources,
            payload,
        } => json!({
            "kind": "done",
            "messageId": message_id,
            "content": content,
            "sources": sources,
            "payload": payload,
        }),
        StreamEvent::Error { message_id, message } => json!({
            "kind": "error",
            "messageId": message_id,
            "message": message,
        }),
        StreamEvent::Stopped {
            message_id,
            content,
            payload,
        } => json!({
            "kind": "stopped",
            "messageId": message_id,
            "content": content,
            "payload": payload,
        }),
        StreamEvent::Unknown { event, data } => json!({
            "kind": "unknown",
            "event": event,
            "data": data,
        }),
    };
    value["terminal"] = json!(terminal);
    value
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::models::Source;
    use crate::sse::SseDecoder;

    fn read(pointer: *mut c_char) -> Value {
        assert!(!pointer.is_null(), "la passerelle ne doit jamais renvoyer nulle part");
        let text = unsafe { CStr::from_ptr(pointer) }
            .to_str()
            .unwrap()
            .to_string();
        minichat_free_string(pointer);
        serde_json::from_str(&text).unwrap()
    }

    #[test]
    fn client_nul_signale_une_erreur_json() {
        let reply = read(minichat_session(std::ptr::null_mut()));
        assert_eq!(false, reply["ok"]);
        assert_eq!("invalid", reply["error"]["kind"]);
        assert_eq!("client nul", reply["error"]["message"]);
    }

    #[test]
    fn argument_manquant_est_refuse_avant_le_reseau() {
        let client = minichat_client_new(CString::new("https://dashboard.example").unwrap().as_ptr());
        assert!(!client.is_null());

        let reply = read(minichat_login(
            client,
            std::ptr::null(),
            CString::new("secret").unwrap().as_ptr(),
            false,
            std::ptr::null(),
        ));
        assert_eq!(false, reply["ok"]);
        assert_eq!("argument « username » manquant", reply["error"]["message"]);

        minichat_client_free(client);
    }

    #[test]
    fn url_illisible_ne_cree_pas_de_client() {
        assert!(minichat_client_new(std::ptr::null()).is_null());
    }

    #[test]
    fn cookies_font_l_aller_retour_entre_les_deux_sens() {
        let client = minichat_client_new(CString::new("https://dashboard.example").unwrap().as_ptr());
        assert!(!client.is_null());

        let jar = CString::new(r#"{"cookies":{"PHPSESSID":"abc123"}}"#).unwrap();
        let reply = read(minichat_set_cookies(client, jar.as_ptr()));
        assert_eq!(true, reply["ok"]);

        let reply = read(minichat_cookies(client));
        assert_eq!("abc123", reply["data"]["cookies"]["PHPSESSID"]);

        minichat_client_free(client);
    }

    #[test]
    fn mode_inconnu_refuse_le_flux() {
        let client = minichat_client_new(CString::new("http://127.0.0.1:1").unwrap().as_ptr());
        let content = CString::new("Bonjour").unwrap();
        let mode = CString::new("turbo").unwrap();

        let handle = minichat_send_stream(client, 7, content.as_ptr(), mode.as_ptr(), std::ptr::null());
        assert!(handle.is_null(), "un mode inconnu ne doit pas ouvrir de flux");

        let good = CString::new("pro").unwrap();
        let level = CString::new("deep").unwrap();
        // Le flux s'ouvre ; il échouera faute de serveur, ce que `stream_next` rapportera comme une
        // trame `failure` suivie de la fin du flux.
        let handle = minichat_send_stream(client, 7, content.as_ptr(), good.as_ptr(), level.as_ptr());
        assert!(!handle.is_null());
        let failure = read(minichat_stream_next(handle));
        assert_eq!(true, failure["ok"]);
        assert_eq!("failure", failure["data"]["kind"]);
        assert_eq!("transport", failure["data"]["error"]["kind"]);
        let end = read(minichat_stream_next(handle));
        assert_eq!(Value::Null, end["data"]);
        minichat_stream_free(handle);

        minichat_client_free(client);
    }

    #[test]
    fn trames_sse_sont_traduites_en_json_camel_case() {
        let decoder_event = StreamEvent::parse(
            "token",
            r#"{"text":"Bon","progress":12,"tokens_estimated":3,"eta_seconds":9}"#,
        );
        assert_eq!(
            json!({
                "kind": "token",
                "text": "Bon",
                "progress": 12,
                "tokensEstimated": 3,
                "etaSeconds": 9,
                "terminal": false,
            }),
            stream_event_json(&decoder_event)
        );

        let done = StreamEvent::parse(
            "done",
            r#"{"messageId":4,"status":"done","content":"Salut","sources":[{"id":1,"title":"Doc","url":"https://example.test"}]}"#,
        );
        let value = stream_event_json(&done);
        assert_eq!("done", value["kind"]);
        assert_eq!(true, value["terminal"]);
        assert_eq!("Salut", value["content"]);
        assert_eq!("https://example.test", value["sources"][0]["url"]);
    }

    #[test]
    fn sources_typées_conservent_leur_ordre() {
        let event = StreamEvent::Links {
            links: vec![
                Source {
                    id: Some(1),
                    title: "Un".to_string(),
                    url: "https://a.test".to_string(),
                },
                Source {
                    id: None,
                    title: "Deux".to_string(),
                    url: "https://b.test".to_string(),
                },
            ],
        };
        let value = stream_event_json(&event);
        assert_eq!("links", value["kind"]);
        assert_eq!(2, value["links"].as_array().unwrap().len());
        assert_eq!(Value::Null, value["links"][1]["id"]);
    }

    #[test]
    fn decodeur_sse_reste_partage() {
        // Vérifie que le module n'a pas besoin d'un second décodeur : celui du cœur suffit.
        let mut decoder = SseDecoder::new();
        assert!(decoder.feed_line("event: created").is_none());
        let frame = decoder.feed_line("data: {\"messageId\":1}");
        assert!(frame.is_none());
        assert_eq!(
            Some(("created".to_string(), "{\"messageId\":1}".to_string())),
            decoder.feed_line("")
        );
    }
}
