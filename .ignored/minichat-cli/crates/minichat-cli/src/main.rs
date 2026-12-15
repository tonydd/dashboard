//! `minichat` — client en ligne de commande du minichat du tableau de bord.
//!
//! Authentification par session PHP : `minichat login` enregistre les cookies, les commandes
//! suivantes les renvoient. Les réponses de génération sont affichées au fil du flux SSE.

use std::error::Error as StdError;
use std::io::{self, Write};
use std::thread;
use std::time::Duration;

use clap::{error::ErrorKind, Parser, Subcommand};
use serde_json::Value;

use minichat_core::{
    config, is_push_installation, normalise_engines, Client, Conversation, Level, MessageRequest,
    Mode, Preset, SimilarRequest, Source, StreamEvent,
};

type DynError = Box<dyn StdError>;

/// Écrit une ligne sur stdout sans paniquer si le destinataire a fermé le tube
/// (`minichat ls | head -1`) : Rust ignore SIGPIPE, donc `println!` provoquerait un panic.
macro_rules! out {
    ($($arg:tt)*) => {{
        let _ = writeln!(io::stdout(), $($arg)*);
    }};
}

#[derive(Parser)]
#[command(
    name = "minichat",
    version,
    about = "Client du minichat du tableau de bord",
    long_about = "Pilote le minichat du tableau de bord depuis le terminal : connexion, conversations, \
                  envoi de messages et suivi du flux de génération."
)]
struct Cli {
    /// URL de base du tableau de bord ; écrase celle de la session enregistrée.
    /// Par défaut : https://dendrijver.duckdns.org
    #[arg(long, global = true, value_name = "URL")]
    url: Option<String>,

    /// Identité d'installation push (64 hexadécimaux minuscules) ; à défaut, la variable
    /// MINICHAT_PUSH_INSTALLATION est lue. S'applique à send et retry.
    #[arg(long, global = true, value_name = "ID")]
    push_installation: Option<String>,

    #[command(subcommand)]
    command: Command,
}

#[derive(Subcommand)]
enum Command {
    /// Se connecter et enregistrer la session (cookies) localement.
    Login {
        /// Nom du compte du tableau de bord.
        #[arg(long)]
        username: Option<String>,
        /// Lit le mot de passe sur l'entrée standard au lieu de l'inviter.
        #[arg(long)]
        password_stdin: bool,
        /// Nom de l'appareil de confiance enregistré côté serveur.
        #[arg(long, value_name = "NOM")]
        device_name: Option<String>,
        /// Ne pas demander d'appareil de confiance : la session expirera sans renouvellement.
        #[arg(long)]
        no_trust_device: bool,
    },
    /// Afficher l'état de la session.
    Session,
    /// Fermer la session côté serveur et effacer la session locale.
    Logout,
    /// Lister les conversations.
    Ls {
        /// Lister les conversations archivées au lieu des actives.
        #[arg(long)]
        archived: bool,
        /// Sortie JSON brute.
        #[arg(long)]
        json: bool,
    },
    /// Créer une conversation.
    New {
        /// Titre de la conversation (200 caractères maximum).
        #[arg(long)]
        title: Option<String>,
    },
    /// Afficher une conversation et ses messages.
    Show {
        /// Identifiant de la conversation.
        id: i64,
        /// Afficher aussi les payloads JSON envoyés au middleware LLM (réponses assistant).
        #[arg(long)]
        payload: bool,
        /// Sortie JSON brute.
        #[arg(long)]
        json: bool,
    },
    /// Envoyer un message et suivre la génération en flux.
    Send {
        /// Identifiant de la conversation.
        id: i64,
        /// Texte du message (4000 caractères maximum).
        #[arg(required = true, num_args = 1..)]
        content: Vec<String>,
        /// Moteur : « local » ou « pro » (défaut : local).
        #[arg(long)]
        mode: Option<String>,
        /// Profondeur : « standard », « deep », « research » ou « assistant » (défaut : standard).
        #[arg(long)]
        level: Option<String>,
        /// Préréglage du composeur web (« recherche », « reflexion », « investigation »,
        /// « assistant », « pro ») ; exclusif avec --mode et --level. À défaut, le mode
        /// par défaut du profil est utilisé.
        #[arg(long, conflicts_with_all = ["mode", "level"])]
        preset: Option<String>,
        /// Afficher les payloads JSON reçus dans les trames finales (done/stopped).
        #[arg(long)]
        payload: bool,
    },
    /// Demander l'arrêt d'une génération en cours.
    Stop {
        /// Identifiant de la conversation.
        id: i64,
        /// Identifiant du message assistant.
        message_id: i64,
    },
    /// Relancer un message en erreur et suivre la nouvelle génération.
    Retry {
        /// Identifiant de la conversation.
        id: i64,
        /// Identifiant du message assistant.
        message_id: i64,
    },
    /// Archiver ou désarchiver une conversation.
    Archive {
        /// Identifiant de la conversation.
        id: i64,
        /// Désarchiver au lieu d'archiver.
        #[arg(long)]
        undo: bool,
    },
    /// Supprimer une conversation.
    Rm {
        /// Identifiant de la conversation.
        id: i64,
    },
    /// Afficher la consommation du moteur pro.
    Quota,
    /// Afficher ou définir les moteurs de recherche prioritaires.
    Engines {
        /// Sortie JSON brute (`{"engines":[…]}`).
        #[arg(long)]
        json: bool,
        #[command(subcommand)]
        action: Option<EnginesAction>,
    },
    /// Chercher les conversations proches d'un texte.
    Similar {
        /// Texte de référence (brouillon, question…).
        #[arg(required = true, num_args = 1..)]
        content: Vec<String>,
        /// Exclure une conversation du résultat (en général la conversation courante).
        #[arg(long, value_name = "ID")]
        exclude: Option<i64>,
        /// Sortie JSON brute.
        #[arg(long)]
        json: bool,
    },
    /// Se ré-attacher au flux d'une génération déjà lancée (sans la déclencher).
    Attach {
        /// Identifiant de la conversation.
        id: i64,
        /// Identifiant du message assistant.
        message_id: i64,
    },
    /// Suivre une conversation par interrogation périodique jusqu'à la fin de la génération.
    Watch {
        /// Identifiant de la conversation.
        id: i64,
        /// Intervalle d'interrogation en secondes.
        #[arg(long, value_name = "SECONDES", default_value_t = 3)]
        interval: u64,
        /// Sortie JSON brute du message assistant final.
        #[arg(long)]
        json: bool,
    },
    /// Copier un message dans le presse-papiers du terminal (OSC 52).
    Copy {
        /// Identifiant de la conversation.
        id: i64,
        /// Identifiant du message à copier (à défaut : le dernier message assistant).
        #[arg(long, value_name = "ID", conflicts_with = "last")]
        message_id: Option<i64>,
        /// Copier explicitement le dernier message assistant (comportement par défaut).
        #[arg(long)]
        last: bool,
        /// Écrire le contenu sur stdout au lieu du presse-papiers (utile en tube).
        #[arg(long)]
        print: bool,
    },
}

/// Sous-commande de `engines` : enregistrer la liste des moteurs prioritaires.
#[derive(Subcommand)]
enum EnginesAction {
    /// Définir les moteurs prioritaires (10 entrées maximum).
    Set {
        /// Moteurs ou domaines (2 à 60 caractères : lettres, chiffres, `_`, `.`, `-`).
        #[arg(required = true, num_args = 1.., value_name = "MOTEUR")]
        engines: Vec<String>,
        /// Sortie JSON brute (`{"engines":[…]}`).
        #[arg(long)]
        json: bool,
    },
}

fn main() {
    // Le conflit `--preset` / `--mode`/`--level` est déclaré à clap, mais son message est
    // reformulé en français.
    let cli = match Cli::try_parse() {
        Ok(cli) => cli,
        Err(err) if err.kind() == ErrorKind::ArgumentConflict => {
            eprintln!("minichat : --preset ne peut pas être combiné avec --mode ou --level");
            std::process::exit(2);
        }
        Err(err) => err.exit(),
    };
    if let Err(err) = run(cli) {
        eprintln!("minichat : {err}");
        std::process::exit(1);
    }
}

fn run(cli: Cli) -> Result<(), DynError> {
    let stored = config::load()?;

    match cli.command {
        Command::Login {
            username,
            password_stdin,
            device_name,
            no_trust_device,
        } => {
            let url = resolve_url(cli.url.as_deref(), stored.as_ref());
            let username = match username {
                Some(username) => username,
                None => prompt("Nom d'utilisateur : ")?,
            };
            let username = username.trim().to_string();
            let password = if password_stdin {
                read_line()?
            } else if let Ok(password) = std::env::var("MINICHAT_PASSWORD") {
                password
            } else {
                // Saisie sans écho : le mot de passe ne s'affiche pas dans le terminal.
                rpassword::prompt_password("Mot de passe : ")?
            };

            if username.is_empty() || password.is_empty() {
                return Err("identifiant ou mot de passe vide".into());
            }

            let mut client = Client::new(&url);
            let response = client.login(
                &username,
                &password,
                !no_trust_device,
                device_name.as_deref(),
            )?;
            if !response.authenticated {
                return Err("le serveur n'a pas confirmé l'authentification".into());
            }

            let saved = persist(&client, Some(&username))?;
            out!("Connecté à {}", client.base_url());
            if response.trusted_device {
                out!("Appareil de confiance enregistré : plus de mot de passe aux prochaines commandes.");
            }
            out!("Session écrite dans {}", saved.display());
        }

        Command::Session => {
            let url = resolve_url(cli.url.as_deref(), stored.as_ref());
            let mut client = open(&url, stored.as_ref());
            let response = client.session()?;
            if response.authenticated {
                out!("Authentifié sur {url}.");
            } else {
                out!("Non authentifié sur {url} : se reconnecter avec « minichat login ».");
            }
        }

        Command::Logout => {
            let url = resolve_url(cli.url.as_deref(), stored.as_ref());
            let mut client = open(&url, stored.as_ref());
            if let Err(err) = client.logout() {
                // La session serveur peut déjà être expirée : la session locale doit disparaître
                // dans tous les cas.
                eprintln!("minichat : fermeture côté serveur impossible ({err})");
            }
            config::clear()?;
            out!("Session locale effacée pour {url}.");
        }

        Command::Ls { archived, json } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            let conversations = client.conversations(archived)?;
            if json {
                out!("{}", serde_json::to_string_pretty(&conversations)?);
            } else if conversations.is_empty() {
                out!(
                    "Aucune conversation{}.",
                    if archived { " archivée" } else { "" }
                );
            } else {
                for conversation in &conversations {
                    print_conversation(conversation);
                }
            }
        }

        Command::New { title } => {
            if let Some(title) = title.as_deref() {
                if title.chars().count() > 200 {
                    return Err("titre trop long : 200 caractères maximum".into());
                }
            }
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            let conversation = client.create_conversation(title.as_deref())?;
            out!(
                "Conversation {} créée : {}",
                conversation.id,
                conversation.title
            );
        }

        Command::Show {
            id,
            payload: show_payload,
            json,
        } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            let detail = client.conversation(id)?;
            if json {
                out!("{}", serde_json::to_string_pretty(&detail)?);
            } else {
                out!(
                    "#{} {} (modifiée le {})",
                    detail.conversation.id,
                    detail.conversation.title,
                    short_date(&detail.conversation.updated_at)
                );
                if detail.messages.is_empty() {
                    out!("Aucun message.");
                }
                for message in &detail.messages {
                    out!();
                    out!(
                        "[{}] {}/{}{}",
                        message.id,
                        message.role,
                        message.mode,
                        status_suffix(message)
                    );
                    out!("{}", message.content);
                    for source in message.sources.iter().flatten() {
                        out!("  · {} <{}>", source.title, source.url);
                    }
                    if let Some(error) = &message.error {
                        out!("  ! {error}");
                    }
                    if show_payload {
                        if let Some(payload) = &message.payload {
                            print_payload(&format!("payload · message {}", message.id), payload);
                        }
                    }
                }
            }
        }

        Command::Send {
            id,
            content,
            mode,
            level,
            preset,
            payload,
        } => {
            let text = content.join(" ");
            if text.trim().is_empty() {
                return Err("message vide".into());
            }
            if text.chars().count() > 4000 {
                return Err("message trop long : 4000 caractères maximum".into());
            }
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            apply_push_installation(&mut client, cli.push_installation.as_deref())?;
            // Sans --mode/--level/--preset explicites : mode par défaut du profil
            // (l'échec de la requête laisse le comportement historique, sans bruit).
            let (mode, level) = if preset.is_none() && mode.is_none() && level.is_none() {
                match client
                    .preferences()
                    .ok()
                    .and_then(|preferences| parse_preset(&preferences.default_mode).ok())
                {
                    Some(preset) => preset.parts(),
                    None => resolve_mode_level(None, None, None)?,
                }
            } else {
                resolve_mode_level(preset, mode, level)?
            };
            let request = MessageRequest {
                content: text,
                mode,
                level,
            };
            report(
                &stream_reply(&mut client, id, StreamAction::Send(request))?,
                payload,
            )?;
        }

        Command::Stop { id, message_id } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            client.stop_message(id, message_id)?;
            out!("Arrêt demandé pour le message {message_id}.");
        }

        Command::Retry { id, message_id } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            apply_push_installation(&mut client, cli.push_installation.as_deref())?;
            report(
                &stream_reply(&mut client, id, StreamAction::Retry(message_id))?,
                false,
            )?;
        }

        Command::Engines { json, action } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            let engines = match action {
                Some(EnginesAction::Set { engines, json: _ }) => {
                    let normalised = normalise_engines(&engines)?;
                    client.set_priority_engines(&normalised)?.engines
                }
                None => client.priority_engines()?.engines,
            };
            if json {
                out!(
                    "{}",
                    serde_json::to_string_pretty(&minichat_core::PriorityEngines {
                        engines: engines.clone()
                    })?
                );
            } else if engines.is_empty() {
                out!("Aucun moteur prioritaire.");
            } else {
                for engine in &engines {
                    out!("{engine}");
                }
            }
        }

        Command::Similar {
            content,
            exclude,
            json,
        } => {
            let text = content.join(" ");
            if text.trim().is_empty() {
                return Err("contenu vide".into());
            }
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            let similar = client.similar_conversations(&SimilarRequest {
                content: text,
                exclude_conversation_id: exclude,
            })?;
            if json {
                out!(
                    "{}",
                    serde_json::to_string_pretty(&minichat_core::SimilarConversationList {
                        conversations: similar.clone()
                    })?
                );
            } else if similar.is_empty() {
                eprintln!("Aucune conversation proche.");
            } else {
                for conversation in &similar {
                    out!(
                        "{} · {} · {} · {}",
                        conversation.id,
                        conversation.score,
                        short_date(&conversation.updated_at),
                        one_line(&conversation.title)
                    );
                }
            }
        }

        Command::Attach { id, message_id } => {
            // Un ré-attachement ne déclenche rien : aucune notification push n'est demandée.
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            report(
                &stream_reply(&mut client, id, StreamAction::Attach(message_id))?,
                false,
            )?;
        }

        Command::Watch { id, interval, json } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            watch(&mut client, id, interval, json)?;
        }

        Command::Archive { id, undo } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            let conversation = client.archive(id, !undo)?;
            out!(
                "Conversation {} {}.",
                conversation.id,
                if conversation.archived {
                    "archivée"
                } else {
                    "désarchivée"
                }
            );
        }

        Command::Rm { id } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            client.delete_conversation(id)?;
            out!("Conversation {id} supprimée.");
        }

        Command::Copy {
            id,
            message_id,
            last: _,
            print: to_stdout,
        } => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            let detail = client
                .conversation(id)
                .map_err(|err| format!("conversation {id} inaccessible : {err}"))?;
            let message = match message_id {
                Some(message_id) => detail
                    .messages
                    .iter()
                    .find(|message| message.id == message_id)
                    .ok_or_else(|| {
                        format!("message {message_id} introuvable dans la conversation {id}")
                    })?,
                // Sans --message-id : le message assistant le plus récent fait foi.
                None => detail
                    .messages
                    .iter()
                    .rev()
                    .find(|message| message.role == "assistant")
                    .ok_or_else(|| format!("aucun message assistant dans la conversation {id}"))?,
            };
            if to_stdout {
                out!("{}", message.content);
            } else {
                // OSC 52 sur la sortie d'erreur : la séquence reste visible du terminal
                // même quand stdout est redirigé vers un tube.
                let mut stderr = io::stderr();
                let _ = write!(
                    stderr,
                    "\x1b]52;c;{}\x07",
                    base64(message.content.as_bytes())
                );
                let _ = stderr.flush();
                eprintln!("Message {} copié dans le presse-papiers.", message.id);
            }
        }

        Command::Quota => {
            let mut client = connect(cli.url.as_deref(), stored.as_ref())?;
            let quota = client.quota()?;
            out!(
                "Moteur pro : {} requêtes, {} jetons d'entrée, {} jetons de sortie",
                quota.requests,
                quota.input_tokens,
                quota.output_tokens
            );
            if let Some(updated_at) = &quota.updated_at {
                out!("Dernière mise à jour : {}", short_date(updated_at));
            }
        }
    }

    Ok(())
}

enum StreamAction {
    Send(MessageRequest),
    Retry(i64),
    /// Ré-attachement au flux d'un message assistant déjà lancé.
    Attach(i64),
}

#[derive(Default)]
struct ReplyOutcome {
    content: String,
    sources: Vec<Source>,
    streamed: bool,
    /// Identifiant du message assistant, connu dès la trame `created`.
    message_id: Option<i64>,
    /// Vrai quand stdout est fermé : on cesse d'écrire sans interrompre la génération.
    output_closed: bool,
    /// Corps JSON envoyés au middleware LLM, portés par les trames done/stopped.
    payload: Option<Value>,
    failure: Option<String>,
    stopped: bool,
}

/// Suit la génération en flux et affiche les jetons au fur et à mesure.
fn stream_reply(
    client: &mut Client,
    conversation_id: i64,
    action: StreamAction,
) -> Result<ReplyOutcome, DynError> {
    let mut outcome = ReplyOutcome::default();
    let mut printer = |event: &StreamEvent| match event {
        StreamEvent::Token { text, .. } => {
            outcome.streamed = true;
            if !outcome.output_closed && !emit(text) {
                outcome.output_closed = true;
            }
        }
        StreamEvent::Created { message_id } => {
            if let (Some(message_id), false) = (message_id, outcome.streamed) {
                outcome.message_id = Some(*message_id);
                eprintln!("… message {message_id} (minichat stop {conversation_id} {message_id})");
            }
        }
        StreamEvent::Notice { message } => eprintln!("… {message}"),
        StreamEvent::Stage { message, .. } => eprintln!("… {message}"),
        StreamEvent::Links { links } => {
            if !links.is_empty() {
                eprintln!("… {} document(s) trouvé(s)", links.len());
            }
        }
        StreamEvent::Waiting { retry_seconds, .. } => {
            eprintln!("… relance automatique dans {retry_seconds} s");
        }
        StreamEvent::Done {
            content,
            sources,
            payload,
            ..
        } => {
            outcome.content = content.clone();
            outcome.sources = sources.clone();
            outcome.payload = payload.clone();
        }
        StreamEvent::Stopped {
            content, payload, ..
        } => {
            outcome.content = content.clone();
            outcome.payload = payload.clone();
            outcome.stopped = true;
        }
        StreamEvent::Error { message, .. } => outcome.failure = Some(message.clone()),
        StreamEvent::Unknown { .. } => {}
    };

    match action {
        StreamAction::Send(request) => {
            client.send_message_stream(conversation_id, &request, &mut printer)?
        }
        StreamAction::Retry(message_id) => {
            client.retry_message_stream(conversation_id, message_id, &mut printer)?
        }
        StreamAction::Attach(message_id) => {
            client.attach_message_stream(conversation_id, message_id, &mut printer)?
        }
    }

    Ok(outcome)
}

/// Affiche la fin de génération : contenu complet si rien n'a été diffusé, sources, arrêt, erreur.
fn report(outcome: &ReplyOutcome, show_payload: bool) -> Result<(), DynError> {
    if !outcome.streamed && !outcome.content.is_empty() {
        emit(&outcome.content);
    }
    out!();

    if !outcome.output_closed {
        for source in &outcome.sources {
            out!("· {} <{}>", source.title, source.url);
        }
    }

    if show_payload {
        if let Some(payload) = &outcome.payload {
            print_payload("payload du middleware LLM", payload);
        }
    }

    if outcome.stopped {
        eprintln!("Génération arrêtée.");
    }
    if let Some(failure) = &outcome.failure {
        return Err(format!("génération en échec : {failure}").into());
    }
    Ok(())
}

/// URL retenue quand ni `--url` ni la session enregistrée n'en fournissent une.
const DEFAULT_URL: &str = "https://dendrijver.duckdns.org";

fn resolve_url(explicit: Option<&str>, stored: Option<&config::Session>) -> String {
    if let Some(url) = explicit {
        return url.to_string();
    }
    if let Some(session) = stored {
        return session.base_url.clone();
    }
    DEFAULT_URL.to_string()
}

fn open(url: &str, stored: Option<&config::Session>) -> Client {
    match stored {
        Some(session) if same_origin(&session.base_url, url) => {
            Client::with_jar(url, session.cookies.clone())
        }
        _ => Client::new(url),
    }
}

/// Client connecté : les commandes hors connexion exigent une session existante pour cette URL.
fn connect(url: Option<&str>, stored: Option<&config::Session>) -> Result<Client, DynError> {
    let url = resolve_url(url, stored);
    let client = open(&url, stored);
    if client.jar.is_empty() {
        return Err(
            format!("aucune session pour {url} : lancer « minichat --url {url} login »").into(),
        );
    }
    Ok(client)
}

fn persist(client: &Client, username: Option<&str>) -> Result<std::path::PathBuf, DynError> {
    let session = config::Session {
        base_url: client.base_url().to_string(),
        username: username.map(str::to_string),
        cookies: client.jar.clone(),
    };
    Ok(config::save(&session)?)
}

fn same_origin(left: &str, right: &str) -> bool {
    left.trim_end_matches('/') == right.trim_end_matches('/')
}

fn parse_mode(value: Option<String>) -> Result<Mode, DynError> {
    match value {
        Some(value) => Ok(value.parse::<Mode>()?),
        None => Ok(Mode::default()),
    }
}

fn parse_level(value: Option<String>) -> Result<Level, DynError> {
    match value {
        Some(value) => Ok(value.parse::<Level>()?),
        None => Ok(Level::default()),
    }
}

/// Déduit le couple (mode, niveau) : un préréglage remplace --mode/--level (le conflit clap
/// garantit déjà l'exclusivité).
fn resolve_mode_level(
    preset: Option<String>,
    mode: Option<String>,
    level: Option<String>,
) -> Result<(Mode, Level), DynError> {
    match preset {
        Some(preset) => Ok(parse_preset(&preset)?.parts()),
        None => Ok((parse_mode(mode)?, parse_level(level)?)),
    }
}

/// Analyse un préréglage (`Preset::from_str`, avec les alias « local:… »).
fn parse_preset(value: &str) -> Result<Preset, DynError> {
    value
        .parse::<Preset>()
        .map_err(|_| format!("préréglage inconnu : « {value} » (attendu : recherche, reflexion, investigation, assistant ou pro)").into())
}

/// Applique l'identité d'installation push (option globale, sinon MINICHAT_PUSH_INSTALLATION)
/// au client. Une valeur mal formée est refusée localement, sans requête.
fn apply_push_installation(client: &mut Client, explicit: Option<&str>) -> Result<(), DynError> {
    let value = match explicit {
        Some(value) => Some(value.to_string()),
        None => std::env::var("MINICHAT_PUSH_INSTALLATION").ok(),
    };
    if let Some(value) = value {
        if value.is_empty() {
            return Ok(());
        }
        if !is_push_installation(&value) {
            return Err(
                "identité d'installation push invalide : 64 caractères hexadécimaux minuscules attendus"
                    .into(),
            );
        }
        client.set_push_installation(Some(&value))?;
    }
    Ok(())
}

/// Interroge la conversation tant que le dernier message assistant est en génération, puis
/// affiche son contenu final et ses sources.
fn watch(client: &mut Client, id: i64, interval: u64, json: bool) -> Result<(), DynError> {
    eprintln!("… suivi de la conversation {id} (interrogation toutes les {interval} s)");
    loop {
        let detail = client.conversation(id)?;
        if let Some(message) = detail.running_assistant() {
            eprintln!("… message {} : {}", message.id, message.status_label());
            thread::sleep(Duration::from_secs(interval));
            continue;
        }
        // Génération terminée (ou jamais lancée) : le dernier message assistant fait foi.
        let message = detail
            .messages
            .iter()
            .rev()
            .find(|message| message.role == "assistant");
        match message {
            Some(message) => {
                eprintln!("… message {} : {}", message.id, message.status_label_or());
                if json {
                    out!("{}", serde_json::to_string_pretty(message)?);
                } else {
                    emit(&message.content);
                    emit("\n");
                    for source in message.sources.iter().flatten() {
                        out!("· {} <{}>", source.title, source.url);
                    }
                }
            }
            None => eprintln!("… aucun message assistant dans la conversation {id}."),
        }
        return Ok(());
    }
}

fn print_conversation(conversation: &Conversation) {
    let archived = if conversation.archived {
        " [archivée]"
    } else {
        ""
    };
    out!(
        "{:>5}  {}  {}{}",
        conversation.id,
        short_date(&conversation.updated_at),
        conversation.title,
        archived
    );
    if let Some(preview) = &conversation.last_message_preview {
        out!("       {}", one_line(preview));
    }
}

fn status_suffix(message: &minichat_core::Message) -> String {
    if message.status.is_empty() || message.status == "done" {
        return String::new();
    }
    format!(" · {}", message.status)
}

/// `2026-12-08T14:35:11+01:00` → `2026-12-08 14:35`.
fn short_date(value: &str) -> String {
    match value.get(..16) {
        Some(prefix) => prefix.replace('T', " "),
        None => value.to_string(),
    }
}

fn one_line(text: &str) -> String {
    let single = text.split_whitespace().collect::<Vec<_>>().join(" ");
    if single.chars().count() > 100 {
        let truncated: String = single.chars().take(97).collect();
        format!("{truncated}…")
    } else {
        single
    }
}

/// Affiche un bloc de payload JSON (corps envoyé au middleware LLM) sous forme indentée.
fn print_payload(title: &str, payload: &Value) {
    out!("— {title}");
    match serde_json::to_string_pretty(payload) {
        Ok(indented) => {
            for line in indented.lines() {
                out!("  {line}");
            }
        }
        Err(err) => out!("  (payload illisible : {err})"),
    }
}

/// Encodage Base64 standard (RFC 4648), sans dépendance externe : utilisé pour OSC 52.
fn base64(data: &[u8]) -> String {
    const TABLE: &[u8; 64] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    let mut out = String::with_capacity(data.len().div_ceil(3) * 4);
    for chunk in data.chunks(3) {
        let bytes = [
            chunk[0],
            chunk.get(1).copied().unwrap_or(0),
            chunk.get(2).copied().unwrap_or(0),
        ];
        let word = ((bytes[0] as u32) << 16) | ((bytes[1] as u32) << 8) | bytes[2] as u32;
        out.push(TABLE[(word >> 18 & 63) as usize] as char);
        out.push(TABLE[(word >> 12 & 63) as usize] as char);
        out.push(if chunk.len() > 1 {
            TABLE[(word >> 6 & 63) as usize] as char
        } else {
            '='
        });
        out.push(if chunk.len() > 2 {
            TABLE[(word & 63) as usize] as char
        } else {
            '='
        });
    }
    out
}

/// Écrit un fragment sur stdout et le vide ; `false` si le tube a été fermé par le lecteur.
fn emit(text: &str) -> bool {
    let mut stdout = io::stdout();
    stdout
        .write_all(text.as_bytes())
        .and_then(|()| stdout.flush())
        .is_ok()
}

fn prompt(label: &str) -> Result<String, DynError> {
    eprint!("{label}");
    io::stderr().flush()?;
    read_line()
}

fn read_line() -> Result<String, DynError> {
    let mut line = String::new();
    if io::stdin().read_line(&mut line)? == 0 {
        return Err("entrée standard fermée".into());
    }
    Ok(line.trim_end_matches(['\r', '\n']).to_string())
}

#[cfg(test)]
mod tests {
    use super::base64;

    #[test]
    fn base64_encode_les_cas_standards() {
        assert_eq!(base64(b""), "");
        assert_eq!(base64(b"f"), "Zg==");
        assert_eq!(base64(b"fo"), "Zm8=");
        assert_eq!(base64(b"foo"), "Zm9v");
        assert_eq!(base64(b"foobar"), "Zm9vYmFy");
    }
}
