use std::collections::BTreeMap;

use serde::{Deserialize, Serialize};

/// Jar de cookies minimaliste, indexé par nom.
///
/// Le backend n'utilise qu'un seul domaine : la valeur du cookie suffit donc comme clé, sans
/// domaine ni chemin. Les attributs `Expires` ne sont pas interprétés ; seule une valeur vide ou
/// `Max-Age=0` supprime l'entrée.
#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct CookieJar {
    cookies: BTreeMap<String, String>,
}

impl CookieJar {
    /// Valeur de l'en-tête `Cookie` à renvoyer, ou `None` si le jar est vide.
    pub fn header_value(&self) -> Option<String> {
        if self.cookies.is_empty() {
            return None;
        }
        let pairs: Vec<String> = self
            .cookies
            .iter()
            .map(|(name, value)| format!("{name}={value}"))
            .collect();
        Some(pairs.join("; "))
    }

    /// Enregistre un en-tête `Set-Cookie` reçu du serveur.
    pub fn store(&mut self, set_cookie: &str) {
        let mut parts = set_cookie.split(';');
        let Some(pair) = parts.next() else {
            return;
        };
        let Some((name, value)) = pair.split_once('=') else {
            return;
        };
        let name = name.trim();
        let value = value.trim();
        if name.is_empty() {
            return;
        }

        let mut expired = value.is_empty();
        for attribute in parts {
            let attribute = attribute.trim().to_ascii_lowercase();
            if attribute == "max-age=0" {
                expired = true;
            }
        }

        if expired {
            self.cookies.remove(name);
        } else {
            self.cookies.insert(name.to_string(), value.to_string());
        }
    }

    /// Enregistre tous les `Set-Cookie` d'une réponse HTTP.
    pub fn absorb(&mut self, response: &ureq::Response) {
        for set_cookie in response.all("set-cookie") {
            self.store(set_cookie);
        }
    }

    pub fn get(&self, name: &str) -> Option<&str> {
        self.cookies.get(name).map(String::as_str)
    }

    pub fn is_empty(&self) -> bool {
        self.cookies.is_empty()
    }

    pub fn clear(&mut self) {
        self.cookies.clear();
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn stores_and_emits_cookies() {
        let mut jar = CookieJar::default();
        jar.store("PHPSESSID=abc123; Path=/; HttpOnly; SameSite=Lax");
        jar.store("dashboard_trusted_device=def456; Path=/; Max-Age=315360000");
        assert_eq!(
            Some("PHPSESSID=abc123; dashboard_trusted_device=def456".to_string()),
            jar.header_value()
        );
    }

    #[test]
    fn removes_expired_cookies() {
        let mut jar = CookieJar::default();
        jar.store("PHPSESSID=abc123; Path=/");
        jar.store("PHPSESSID=; Max-Age=0");
        assert!(jar.is_empty());
        assert_eq!(None, jar.header_value());
    }

    #[test]
    fn ignores_malformed_headers() {
        let mut jar = CookieJar::default();
        jar.store("no-equals-sign");
        assert!(jar.is_empty());
    }
}
