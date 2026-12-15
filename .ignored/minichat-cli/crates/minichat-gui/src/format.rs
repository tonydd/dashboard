//! Formats d'affichage partagés par les écrans : dates relatives du volet, horodatage des bulles,
//! libellés de progression et de quota.
//!
//! Les mêmes conventions que le minichat web sont reprises (« à l'instant », « il y a N min »,
//! « hier », `jj/mm`) ; le calcul se fait sans dépendance de calendrier, à partir de l'horodatage
//! ISO-8601 renvoyé par l'API.

use std::time::{SystemTime, UNIX_EPOCH};

use minichat_core::Quota;

/// Longueur maximale d'un message acceptée par le composeur et par le serveur.
pub const MAX_MESSAGE: usize = 4000;

/// Secondes écoulées depuis l'époque Unix.
pub fn now_epoch_secs() -> i64 {
    match SystemTime::now().duration_since(UNIX_EPOCH) {
        Ok(elapsed) => elapsed.as_secs() as i64,
        Err(err) => -(err.duration().as_secs() as i64),
    }
}

/// Convertit un horodatage ISO-8601 en secondes Unix.
///
/// Accepte `YYYY-MM-DDTHH:MM:SS` avec fraction et fuseau facultatifs (`Z`, `+02:00`, `+0200`), le
/// séparateur espace du format SQL, et une date seule. Un horodatage sans fuseau est lu comme UTC.
pub fn parse_timestamp(value: &str) -> Option<i64> {
    let value = value.trim();
    if value.is_empty() {
        return None;
    }
    let (date, rest) = split_once_any(value, &['T', ' '])?;
    let (year, month, day) = parse_date(date)?;
    let (mut hour, mut minute, mut second) = (0i64, 0i64, 0i64);
    let mut offset = 0i64;
    let rest = rest.trim();
    if !rest.is_empty() {
        let (time, zone) = split_zone(rest);
        let (h, m, s) = parse_time(time)?;
        hour = h;
        minute = m;
        second = s;
        offset = zone?;
    }
    let days = days_from_civil(year, month, day);
    Some(days * 86_400 + hour * 3_600 + minute * 60 + second - offset)
}

/// Libellé relatif français, comme le volet du minichat web.
pub fn relative_date(value: &str, now_epoch_secs: i64) -> String {
    let Some(stamp) = parse_timestamp(value) else {
        return value.to_string();
    };
    let delta = now_epoch_secs - stamp;
    if delta < 60 {
        return "à l'instant".to_string();
    }
    if delta < 3_600 {
        return format!("il y a {} min", delta / 60);
    }
    if delta < 86_400 {
        return format!("il y a {} h", delta / 3_600);
    }
    if delta < 172_800 {
        return "hier".to_string();
    }
    let (year, month, day) = civil_from_days(stamp.div_euclid(86_400));
    let (now_year, _, _) = civil_from_days(now_epoch_secs.div_euclid(86_400));
    if year == now_year {
        format!("{day:02}/{month:02}")
    } else {
        format!("{day:02}/{month:02}/{year}")
    }
}

/// Heure d'affichage d'une bulle (`HH:MM`), telle que l'horodatage la porte.
pub fn time_of_day(value: &str) -> String {
    let value = value.trim();
    let Some((date, rest)) = split_once_any(value, &['T', ' ']) else {
        return value.to_string();
    };
    if parse_date(date).is_none() {
        return value.to_string();
    }
    let (time, _) = split_zone(rest.trim());
    match parse_time(time) {
        Some((hour, minute, _)) => format!("{hour:02}:{minute:02}"),
        None => value.to_string(),
    }
}

/// Progression monotone et lissée : la barre ne recule jamais, et une annonce brutale du serveur
/// (nouvelle étape, relance) est amortie à 70 % de l'ancienne valeur.
pub fn smoothed_progress(previous: Option<f32>, raw: i64) -> f32 {
    let raw = raw.clamp(0, 100) as f32;
    match previous {
        Some(previous) => (previous * 0.7 + raw * 0.3).max(previous).clamp(0.0, 100.0),
        None => raw,
    }
}

/// Libellé de progression sous la barre : « 42 % · reste ~8 s » ou « 42 % · 12 s écoulées ».
pub fn progress_label(progress: i64, eta_seconds: Option<i64>, elapsed_secs: i64) -> String {
    let progress = progress.clamp(0, 100);
    match eta_seconds {
        Some(eta) if eta >= 0 => format!("{progress} % · reste ~{eta} s"),
        _ if elapsed_secs > 0 => format!("{progress} % · {elapsed_secs} s écoulées"),
        _ => format!("{progress} %"),
    }
}

/// Ligne de quota du volet : « Pro : 12 requête(s), 48 210 tokens utilisés ».
pub fn quota_label(quota: &Quota) -> String {
    let mode = match quota.mode.trim().to_ascii_lowercase().as_str() {
        "pro" => "Pro",
        "local" => "Local",
        "" => "Pro",
        _ => return format!("{} : {} requête(s), {} tokens utilisés", quota.mode, quota.requests, quota.input_tokens + quota.output_tokens),
    };
    format!(
        "{} : {} requête(s), {} tokens utilisés",
        mode,
        quota.requests,
        quota.input_tokens + quota.output_tokens
    )
}

/// Libellé de score d'une conversation similaire (nombre de mots partagés, jamais un pourcentage).
pub fn score_label(score: i64) -> String {
    if score <= 1 {
        "1 mot en commun".to_string()
    } else {
        format!("{score} mots en commun")
    }
}

/// Domaine d'une URL, sans schéma ni `www.`, pour l'affichage d'une source.
///
/// Retourne `None` pour une URL vide ou sans hôte : aucune valeur n'est inventée côté affichage.
pub fn host_of(url: &str) -> Option<&str> {
    let rest = url.trim();
    let rest = match rest.split_once("://") {
        Some((_, rest)) => rest,
        None => rest,
    };
    if rest.is_empty() {
        return None;
    }
    let authority = rest.split(['/', '?', '#']).next().unwrap_or_default();
    // Un éventuel `utilisateur@hôte` ne fait pas partie du domaine.
    let host_and_port = match authority.rsplit_once('@') {
        Some((_, host)) => host,
        None => authority,
    };
    let host = host_and_port.split(':').next().unwrap_or_default();
    let host = host.strip_prefix("www.").unwrap_or(host);
    if host.is_empty() {
        None
    } else {
        Some(host)
    }
}

/// Libellé français du moteur d'exécution (`Mode` du cœur).
pub fn mode_label(mode: minichat_core::Mode) -> &'static str {
    match mode {
        minichat_core::Mode::Local => "Local",
        minichat_core::Mode::Pro => "Pro",
    }
}

/// Libellé français du niveau demandé (`Level` du cœur ; le niveau local est fusionné).
pub fn level_label(level: minichat_core::Level) -> &'static str {
    match level {
        minichat_core::Level::Local => "Local",
        minichat_core::Level::Standard => "Standard",
        minichat_core::Level::Deep => "Approfondie",
        minichat_core::Level::Research => "Recherche",
        minichat_core::Level::Assistant => "Assistant",
    }
}

/// Compteur de caractères du composeur : « 42/4000 ».
pub fn counter_label(draft: &str) -> String {
    format!("{}/{}", draft.chars().count(), MAX_MESSAGE)
}

/// Validation locale du brouillon, avec les messages du minichat web.
pub fn validate_draft(draft: &str) -> Result<(), &'static str> {
    if draft.trim().is_empty() {
        return Err("Le message ne peut pas être vide.");
    }
    if draft.chars().count() > MAX_MESSAGE {
        return Err("Le message dépasse 4000 caractères.");
    }
    Ok(())
}

fn split_once_any<'a>(value: &'a str, separators: &[char]) -> Option<(&'a str, &'a str)> {
    value
        .find(|c: char| separators.contains(&c))
        .map(|index| (&value[..index], &value[index + 1..]))
}

/// Sépare l'heure de son fuseau ; le fuseau est rendu sous forme de décalage en secondes.
/// Un horodatage sans fuseau explicite est lu comme UTC.
fn split_zone(value: &str) -> (&str, Option<i64>) {
    let value = value.trim_end_matches('Z');
    for (index, character) in value.char_indices() {
        if (character == '+' || character == '-') && index > 0 {
            let sign = if character == '-' { -1 } else { 1 };
            let zone = &value[index + 1..];
            let (hours, minutes) = match split_once_any(zone, &[':']) {
                Some((hours, minutes)) => (hours, minutes),
                None if zone.len() == 4 => (&zone[..2], &zone[2..]),
                None => (zone, "0"),
            };
            let offset = match (hours.parse::<i64>(), minutes.parse::<i64>()) {
                (Ok(hours), Ok(minutes)) => sign * (hours * 3_600 + minutes * 60),
                _ => return (&value[..index], Some(0)),
            };
            return (&value[..index], Some(offset));
        }
    }
    (value, Some(0))
}

fn parse_date(value: &str) -> Option<(i64, i64, i64)> {
    let parts: Vec<&str> = value.split('-').collect();
    match parts.len() {
        3 => {
            let year = parts[0].parse::<i64>().ok()?;
            let month = parts[1].parse::<i64>().ok()?;
            let day = parts[2].parse::<i64>().ok()?;
            if (1..=12).contains(&month) && (1..=31).contains(&day) {
                Some((year, month, day))
            } else {
                None
            }
        }
        _ => None,
    }
}

fn parse_time(value: &str) -> Option<(i64, i64, i64)> {
    let value = value.trim();
    if value.is_empty() {
        return None;
    }
    let parts: Vec<&str> = value.split(':').collect();
    let seconds = parts
        .get(2)
        .map(|seconds| seconds.split('.').next().unwrap_or("0"))
        .unwrap_or("0");
    let hour = parts.first()?.parse::<i64>().ok()?;
    let minute = parts.get(1).unwrap_or(&"0").parse::<i64>().ok()?;
    let second = seconds.parse::<i64>().unwrap_or(0);
    if (0..=23).contains(&hour) && (0..=59).contains(&minute) && (0..=60).contains(&second) {
        Some((hour, minute, second))
    } else {
        None
    }
}

/// Jours depuis l'époque pour une date grégorienne (algorithme de Howard Hinnant).
fn days_from_civil(year: i64, month: i64, day: i64) -> i64 {
    let year = if month <= 2 { year - 1 } else { year };
    let era = if year >= 0 { year } else { year - 399 } / 400;
    let year_of_era = year - era * 400;
    let month_prime = (month + 9) % 12;
    let day_of_year = (153 * month_prime + 2) / 5 + day - 1;
    let day_of_era = year_of_era * 365 + year_of_era / 4 - year_of_era / 100 + day_of_year;
    era * 146_097 + day_of_era - 719_468
}

/// Date grégorienne d'un numéro de jour depuis l'époque.
fn civil_from_days(days: i64) -> (i64, i64, i64) {
    let days = days + 719_468;
    let era = if days >= 0 { days } else { days - 146_096 } / 146_097;
    let day_of_era = days - era * 146_097;
    let year_of_era =
        (day_of_era - day_of_era / 1_460 + day_of_era / 36_524 - day_of_era / 146_096) / 365;
    let year = year_of_era + era * 400;
    let day_of_year = day_of_era - (365 * year_of_era + year_of_era / 4 - year_of_era / 100);
    let month_prime = (5 * day_of_year + 2) / 153;
    let day = day_of_year - (153 * month_prime + 2) / 5 + 1;
    let month = if month_prime < 10 {
        month_prime + 3
    } else {
        month_prime - 9
    };
    (if month <= 2 { year + 1 } else { year }, month, day)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn timestamp_utc_et_fuseau() {
        let utc = parse_timestamp("2025-12-09T18:04:12Z").unwrap();
        let plus_two = parse_timestamp("2025-12-09T20:04:12+02:00").unwrap();
        assert_eq!(utc, plus_two);
        assert_eq!(parse_timestamp("2025-12-10 18:04:12"), Some(utc + 86_400));
    }

    #[test]
    fn timestamps_invalides() {
        assert_eq!(parse_timestamp(""), None);
        assert_eq!(parse_timestamp("hier"), None);
        assert_eq!(parse_timestamp("2025-13-09T10:00:00Z"), None);
    }

    #[test]
    fn dates_relatives() {
        let reference = parse_timestamp("2025-12-09T18:00:00Z").unwrap();
        assert_eq!(relative_date("2025-12-09T17:59:30Z", reference), "à l'instant");
        assert_eq!(relative_date("2025-12-09T17:35:00Z", reference), "il y a 25 min");
        assert_eq!(relative_date("2025-12-09T11:00:00Z", reference), "il y a 7 h");
        assert_eq!(relative_date("2025-12-08T12:00:00Z", reference), "hier");
        assert_eq!(relative_date("2025-11-02T12:00:00Z", reference), "02/11");
        assert_eq!(relative_date("2024-11-02T12:00:00Z", reference), "02/11/2024");
    }

    #[test]
    fn heure_des_bulles() {
        assert_eq!(time_of_day("2025-12-09T18:04:12+02:00"), "18:04");
        assert_eq!(time_of_day("2025-12-09 08:04:12"), "08:04");
        assert_eq!(time_of_day(""), "");
    }

    #[test]
    fn progression_monotone_et_lissee() {
        assert_eq!(smoothed_progress(None, 40), 40.0);
        let lisse = smoothed_progress(Some(40.0), 0);
        assert!(lisse >= 40.0);
        assert!(smoothed_progress(Some(80.0), 10) >= 80.0);
        assert_eq!(progress_label(42, Some(8), 12), "42 % · reste ~8 s");
        assert_eq!(progress_label(42, None, 12), "42 % · 12 s écoulées");
        assert_eq!(progress_label(42, None, 0), "42 %");
    }

    #[test]
    fn quota_et_compteur() {
        let quota = Quota {
            mode: "pro".to_string(),
            requests: 12,
            input_tokens: 40_000,
            output_tokens: 8_210,
            updated_at: None,
        };
        assert_eq!(quota_label(&quota), "Pro : 12 requête(s), 48210 tokens utilisés");
        assert_eq!(counter_label("hé"), "2/4000");
        assert_eq!(validate_draft("   "), Err("Le message ne peut pas être vide."));
        assert!(validate_draft("bonjour").is_ok());
        assert_eq!(score_label(1), "1 mot en commun");
        assert_eq!(score_label(3), "3 mots en commun");
    }

    #[test]
    fn domaines_de_sources() {
        assert_eq!(host_of("https://github.com/ggml-org/llama.cpp"), Some("github.com"));
        assert_eq!(host_of("https://www.llama.cpp/docs?x=1"), Some("llama.cpp"));
        assert_eq!(host_of("http://user@exemple.fr:8080/a"), Some("exemple.fr"));
        assert_eq!(host_of("exemple.org/path"), Some("exemple.org"));
        assert_eq!(host_of(""), None);
        assert_eq!(host_of("https://"), None);
    }

    #[test]
    fn libelles_de_moteur_et_de_profondeur() {
        assert_eq!(mode_label(minichat_core::Mode::Local), "Local");
        assert_eq!(mode_label(minichat_core::Mode::Pro), "Pro");
        assert_eq!(level_label(minichat_core::Level::Standard), "Standard");
        assert_eq!(level_label(minichat_core::Level::Deep), "Approfondie");
        assert_eq!(level_label(minichat_core::Level::Research), "Recherche");
        assert_eq!(level_label(minichat_core::Level::Assistant), "Assistant");
    }
}
