//! Pont JNI : traduit les appels de l'application Android vers la surface C de [`crate::ffi`].
//!
//! Le nom exporté de chaque fonction est imposé par la machine virtuelle : il encode le paquet, la
//! classe et la méthode déclarés côté Kotlin. Ils correspondent à l'objet
//! `com.anthony.minichat.core.NativeBridge` (`android/app/src/main/java/com/anthony/minichat/core/NativeBridge.kt`) :
//! renommer ou déplacer cet objet impose de renommer les symboles ci-dessous, sinon la liaison
//! échoue à l'exécution avec `java.lang.UnsatisfiedLinkError`.
//!
//! Ce module ne contient aucune logique : il convertit les chaînes Java en chaînes C, appelle
//! [`crate::ffi`], puis libère la chaîne C et renvoie une chaîne Java.

use std::ffi::{CStr, CString};
use std::os::raw::c_char;

use jni::objects::{JClass, JString};
use jni::sys::{jboolean, jlong, jstring};
use jni::JNIEnv;

use crate::client::Client;
use crate::ffi::{self, StreamHandle};

// --- Conversions -----------------------------------------------------------------------------

/// Convertit une chaîne Java en `String` ; `None` pour une référence nulle.
fn read_string(env: &mut JNIEnv<'_>, value: &JString<'_>) -> Option<String> {
    if value.is_null() {
        return None;
    }
    env.get_string(value)
        .ok()
        .map(|text| text.to_string_lossy().into_owned())
}

/// Prête une chaîne à l'interface C (nul si `None`) le temps de l'appel.
fn with_c_string<R>(text: Option<&str>, call: impl FnOnce(*const c_char) -> R) -> R {
    match text {
        Some(text) => {
            // Un NUL interne ne peut pas traverser l'interface C : on le retire plutôt que de
            // tronquer silencieusement l'argument.
            let owned = CString::new(text.replace('\0', "")).unwrap_or_default();
            call(owned.as_ptr())
        }
        None => call(std::ptr::null()),
    }
}

/// Reprend la chaîne renvoyée par [`crate::ffi`] (toujours allouée par Rust) et la transfère à la
/// machine virtuelle.
fn into_java_string(env: &mut JNIEnv<'_>, raw: *mut c_char) -> jstring {
    let text = if raw.is_null() {
        // Ne devrait pas arriver : la passerelle enveloppe ses erreurs. Mieux vaut une réponse JSON
        // qu'une exception non gérée côté Kotlin.
        r#"{"ok":false,"error":{"kind":"invalid","message":"passerelle indisponible"}}"#.to_string()
    } else {
        let text = unsafe { CStr::from_ptr(raw) }
            .to_string_lossy()
            .into_owned();
        ffi::minichat_free_string(raw);
        text
    };

    match env.new_string(text) {
        Ok(value) => value.into_raw(),
        Err(_) => std::ptr::null_mut(),
    }
}

fn client_pointer(client: jlong) -> *mut Client {
    client as usize as *mut Client
}

// --- Cycle de vie ----------------------------------------------------------------------------

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_newClient<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    base_url: JString<'local>,
) -> jlong {
    let base_url = read_string(&mut env, &base_url);
    with_c_string(base_url.as_deref(), |raw| {
        ffi::minichat_client_new(raw) as usize as jlong
    })
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_freeClient<'local>(
    _env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
) {
    ffi::minichat_client_free(client_pointer(client));
}

// --- Authentification ------------------------------------------------------------------------

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_login<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    username: JString<'local>,
    password: JString<'local>,
    trust_device: jboolean,
    device_name: JString<'local>,
) -> jstring {
    let username = read_string(&mut env, &username);
    let password = read_string(&mut env, &password);
    let device_name = read_string(&mut env, &device_name);

    let raw = with_c_string(username.as_deref(), |username| {
        with_c_string(password.as_deref(), |password| {
            with_c_string(device_name.as_deref(), |device_name| {
                ffi::minichat_login(
                    client_pointer(client),
                    username,
                    password,
                    trust_device != 0,
                    device_name,
                )
            })
        })
    });
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_session<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
) -> jstring {
    let raw = ffi::minichat_session(client_pointer(client));
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_logout<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
) -> jstring {
    let raw = ffi::minichat_logout(client_pointer(client));
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_cookies<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
) -> jstring {
    let raw = ffi::minichat_cookies(client_pointer(client));
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_setCookies<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    cookies: JString<'local>,
) -> jstring {
    let cookies = read_string(&mut env, &cookies);
    let raw = with_c_string(cookies.as_deref(), |cookies| {
        ffi::minichat_set_cookies(client_pointer(client), cookies)
    });
    into_java_string(&mut env, raw)
}

// --- Conversations ---------------------------------------------------------------------------

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_conversations<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    archived: jboolean,
) -> jstring {
    let raw = ffi::minichat_conversations(client_pointer(client), archived != 0);
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_createConversation<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    title: JString<'local>,
) -> jstring {
    let title = read_string(&mut env, &title);
    let raw = with_c_string(title.as_deref(), |title| {
        ffi::minichat_create_conversation(client_pointer(client), title)
    });
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_conversation<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    conversation_id: jlong,
) -> jstring {
    let raw = ffi::minichat_conversation(client_pointer(client), conversation_id);
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_deleteConversation<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    conversation_id: jlong,
) -> jstring {
    let raw = ffi::minichat_delete_conversation(client_pointer(client), conversation_id);
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_archiveConversation<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    conversation_id: jlong,
    archived: jboolean,
) -> jstring {
    let raw =
        ffi::minichat_archive_conversation(client_pointer(client), conversation_id, archived != 0);
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_quota<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
) -> jstring {
    let raw = ffi::minichat_quota(client_pointer(client));
    into_java_string(&mut env, raw)
}

/// `GET /api/chat/preferences`, `data` = `{"defaultMode":…,"configured":…,"modes":[…],"labels":{…}}`.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_chatPreferences<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
) -> jstring {
    let raw = ffi::minichat_chat_preferences(client_pointer(client));
    into_java_string(&mut env, raw)
}

// --- Messages et flux ------------------------------------------------------------------------

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_stopMessage<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    conversation_id: jlong,
    message_id: jlong,
) -> jstring {
    let raw = ffi::minichat_stop_message(client_pointer(client), conversation_id, message_id);
    into_java_string(&mut env, raw)
}

/// Ouvre `POST …/messages/stream` ; renvoie 0 si le flux n'a pas pu être ouvert.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_sendStream<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    conversation_id: jlong,
    content: JString<'local>,
    mode: JString<'local>,
    level: JString<'local>,
) -> jlong {
    let content = read_string(&mut env, &content);
    let mode = read_string(&mut env, &mode);
    let level = read_string(&mut env, &level);

    with_c_string(content.as_deref(), |content| {
        with_c_string(mode.as_deref(), |mode| {
            with_c_string(level.as_deref(), |level| {
                ffi::minichat_send_stream(
                    client_pointer(client),
                    conversation_id,
                    content,
                    mode,
                    level,
                ) as usize as jlong
            })
        })
    })
}

/// Ouvre `POST …/messages/{message_id}/retry` ; renvoie 0 si le flux n'a pas pu être ouvert.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_retryStream<'local>(
    _env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    conversation_id: jlong,
    message_id: jlong,
) -> jlong {
    ffi::minichat_retry_stream(client_pointer(client), conversation_id, message_id) as usize as jlong
}

/// Trame suivante du flux, `{"ok":true,"data":null}` à la fin.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_streamNext<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    handle: jlong,
) -> jstring {
    let raw = ffi::minichat_stream_next(handle as usize as *mut StreamHandle);
    into_java_string(&mut env, raw)
}

#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_streamFree<'local>(
    _env: JNIEnv<'local>,
    _class: JClass<'local>,
    handle: jlong,
) {
    ffi::minichat_stream_free(handle as usize as *mut StreamHandle);
}

// --- Moteurs prioritaires --------------------------------------------------------------------

/// `GET /api/chat/priority-engines`, `data` = `{"engines":[…]}`.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_priorityEngines<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
) -> jstring {
    let raw = ffi::minichat_priority_engines(client_pointer(client));
    into_java_string(&mut env, raw)
}

/// `PUT /api/chat/priority-engines` ; `engines_json` est un tableau JSON de chaînes.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_setPriorityEngines<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    engines_json: JString<'local>,
) -> jstring {
    let engines_json = read_string(&mut env, &engines_json);
    let raw = with_c_string(engines_json.as_deref(), |engines_json| {
        ffi::minichat_set_priority_engines(client_pointer(client), engines_json)
    });
    into_java_string(&mut env, raw)
}

// --- Suggestions et push ---------------------------------------------------------------------

/// `POST /api/chat/similar-conversations`, `data` = `{"conversations":[…]}` ; un `exclude_id`
/// nul ou négatif omet l'exclusion.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_similarConversations<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    content: JString<'local>,
    exclude_id: jlong,
) -> jstring {
    let content = read_string(&mut env, &content);
    let raw = with_c_string(content.as_deref(), |content| {
        ffi::minichat_similar_conversations(client_pointer(client), content, exclude_id)
    });
    into_java_string(&mut env, raw)
}

/// Enregistre ou efface (chaîne nulle) l'identité d'installation poussée.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_setPushInstallation<'local>(
    mut env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    value: JString<'local>,
) -> jstring {
    let value = read_string(&mut env, &value);
    let raw = with_c_string(value.as_deref(), |value| {
        ffi::minichat_set_push_installation(client_pointer(client), value)
    });
    into_java_string(&mut env, raw)
}

// --- Ré-attachement --------------------------------------------------------------------------

/// Ré-attache `GET …/messages/{message_id}/stream` ; renvoie 0 si le flux n'a pas pu être ouvert.
#[no_mangle]
pub extern "system" fn Java_com_anthony_minichat_core_NativeBridge_attachStream<'local>(
    _env: JNIEnv<'local>,
    _class: JClass<'local>,
    client: jlong,
    conversation_id: jlong,
    message_id: jlong,
) -> jlong {
    ffi::minichat_attach_stream(client_pointer(client), conversation_id, message_id) as usize as jlong
}
