<?php

namespace App\Service\Distill;

/**
 * Caviardage local et déterministe du préfixe de conversation, avant tout
 * appel externe et avant toute écriture du jeu exporté.
 *
 * Principe : les valeurs sensibles sont remplacées par des jetons numérotés
 * PAR TYPE ([EMAIL_1], [PHONE_1], …), l'ordre de numérotation suivant la
 * première apparition dans le préfixe. Une même valeur réapparaissant garde
 * le même numéro. Aucune table de correspondance n'est conservée ni renvoyée :
 * l'anonymisation est à sens unique.
 *
 * En parallèle, un détecteur de contenu sensible juge si le tour doit être
 * exclu d'office (santé, juridique, intime, bancaire, authentification) et un
 * scan de contrôle relit le texte caviardé pour garantir qu'aucun élément à
 * haut risque ne subsiste (fail-closed : en cas d'échec, on ne renvoie que la
 * version caviardée et un motif d'échec à code stable).
 */
final class Anonymizer
{
    /** Types à haut risque qui dégradent la confiance et déclenchent un scan résiduel. */
    private const HIGH_RISK_TYPES = ['SECRET', 'IBAN', 'CARD'];

    /** Mots de contexte sensibles : leur présence qualifie le tour d'office. */
    private const SENSITIVE_CONTEXT_WORDS = [
        // Santé / médical
        'ordonnance', 'diagnostic', 'maladie', 'symptome', 'medicament',
        'medecin', 'hopital', 'chirurgical', 'depression', 'grossesse', 'posologie',
        // Juridique
        'avocat', 'divorce', 'tribunal', 'proces', 'plainte', 'jugement', 'poursuite',
        // Intime
        'intime', 'intimite',
        // Bancaire / paiement
        'iban', 'carte bancaire', 'donnees bancaires', 'virement bancaire', 'code pin',
        // Authentification
        'mot de passe', 'authentification', 'double authentification', 'identifiants',
    ];

    /** Bloc de clé privée PEM. */
    private const P_PEM = '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/';

    /** Jeton web JSON (trois segments base64url). */
    private const P_JWT = '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}/';

    /** En-tête Authorization (avec ou sans Bearer). */
    private const P_AUTHORIZATION = '/(?i)\bauthorization\s*[:=]\s*(?:bearer\s+)?[a-z0-9._~+\/-]{6,}/';

    /** Cookies et identifiants de session. */
    private const P_SESSION = '/(?i)\b(?:set-cookie\s*:[^\n;]*|phpsessid=[a-z0-9]{4,}|session_id=[a-z0-9]{4,}|jsessionid=[a-z0-9]{4,})/';

    /** Chaîne de connexion avec mot de passe (scheme://user:pass@host...). */
    private const P_CREDENTIAL_URL = '/\b[a-z][a-z0-9+.-]*:\/\/[^\s\/:@]+:[^\s\/@]+@[^\s\'"]+/i';

    /** Jetons à préfixe connu (OpenAI, Stripe, GitHub, Slack, AWS, Google, Mistral). */
    private const P_KNOWN_PREFIX = '/(?i)\b(?:sk-[A-Za-z0-9]{8,}|sk_live_[A-Za-z0-9]{8,}|sk_test_[A-Za-z0-9]{8,}|ghp_[A-Za-z0-9]{16,}|gho_[A-Za-z0-9]{16,}|github_pat_[A-Za-z0-9_]{16,}|xoxb-[A-Za-z0-9-]{10,}|AKIA[A-Z0-9]{12,}|AIza[A-Za-z0-9_-]{20,}|mstrl_[A-Za-z0-9]{8,})/';

    /** Clé hexadécimale d'au moins 32 caractères. */
    private const P_HEX_KEY = '/(?i)\b[a-f0-9]{32,64}\b/';

    /** URL http(s). */
    private const P_URL = '/\bhttps?:\/\/[^\s<>"\']*[^\s<>"\'.,;:!?)\]]/i';

    /** IBAN français (séparateurs espace/point/tiret autorisés). */
    private const P_IBAN = '/\bFR\d{2}(?:[ .-]?\d{4}){2,}[ .-]?\d{2,3}\b/';

    /** Carte bancaire (13 à 19 chiffres groupés, validée par Luhn dans le code). */
    private const P_CARD = '/\b\d{4}[ .-]?\d{6}[ .-]?\d{5}\b|\b(?:\d{4}[ .-]?){3}\d{4}\b/';

    /** Numéro de téléphone français. */
    private const P_PHONE = '/(?:(?:\+|00)\s?33|0)\s?[1-9](?:[\s.-]?\d{2}){4}\b/';

    /** Adresse MAC. */
    private const P_MAC = '/(?i)\b[0-9a-f]{2}(?::[0-9a-f]{2}){5}\b/';

    /** Adresse IPv6 (au moins trois groupes, ou boucle locale). */
    private const P_IPV6 = '/(?i)\b(?:[0-9a-f]{1,4}:){3,7}(?:[0-9a-f]{1,4}|:)\b|(?<!\w)::1\b/';

    /** Adresse IPv4. */
    private const P_IPV4 = '/\b(?:\d{1,3}\.){3}\d{1,3}\b/';

    /** Courriel. */
    private const P_EMAIL = '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/';

    /** Identifiant opaque « @pseudo » (hors courriel, traité avant). */
    private const P_HANDLE = '/(?<![\w@.])@[A-Za-z0-9_]{3,30}\b/';

    /** Adresse postale française : numéro + type de voie + nom + code postal + ville. */
    private const P_ADDRESS = '/\b\d{1,4}(?:\s?(?:bis|ter))?\s+(?:rue|avenue|boulevard|bd|place|chemin|impasse|allee|allée|quai|cours|route)\s+(?:[a-zà-ÿ\'’-]+\s+){0,4}?\d{5}\s+[A-ZÀ-ÿ][a-zà-ÿ\'’-]+/iu';

    /** Référence de commande / billet / dossier. */
    /** Référence de commande / billet / dossier : seul le numéro est caviardé (\K), le libellé reste. */
    private const P_ORDER_REF = '/\b(?:commande|billet|dossier|reference|référence|ref)\s*n[°o]?\s*\K\d{5,}\b/iu';

    /** Plaque d'immatriculation française AA-123-AA. */
    private const P_PLATE = '/(?i)\b[A-HJ-NPR-Z]{2}-\d{3}-[A-HJ-NPR-Z]{2}\b/';

    /** Pliage d'accents pour la comparaison des mots-clés sensibles. */
    private const ACCENT_MAP = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'œ' => 'oe', 'æ' => 'ae', 'ÿ' => 'y', 'ñ' => 'n',
    ];

    public function __construct(
        private readonly DistillSettings $settings,
    ) {
    }

    /**
     * Anonymise un préfixe de conversation. Formule de confiance : 1,0 moins
     * 0,1 par type à haut risque présent (SECRET, IBAN, CARD) ; 0,0 si le scan
     * de contrôle échoue ou si le tour est exclu d'office.
     *
     * @param array<int, array{role: string, content: string}> $messages
     */
    public function anonymize(array $messages): AnonymizeOutcome
    {
        $allowedRoles = $this->settings->allowedRoles();

        // Numérotation stable sur tout le préfixe : un compteur et une table
        // valeur->numéro PAR TYPE, locaux à cet appel et jamais restitués.
        /** @var array<string, int> $counters */
        $counters = [];
        /** @var array<string, array<string, int>> $valuesByType */
        $valuesByType = [];
        /** @var array<int, string> $types */
        $types = [];
        $count = 0;
        $secretSeen = false;
        $highRiskPiiSeen = false;

        $out = [];
        $failure = null;
        foreach ($messages as $message) {
            if (!isset($message['role'], $message['content']) || !is_string($message['content'])) {
                continue;
            }
            if (!in_array($message['role'], $allowedRoles, true)) {
                continue;
            }

            $content = $message['content'];
            $sensitiveTopic = $this->isSensitiveTopic($content);

            foreach ($this->rules() as [$pattern, $type, $kind]) {
                $content = preg_replace_callback($pattern, function (array $m) use ($type, $kind, &$counters, &$valuesByType, &$types, &$count, &$secretSeen, &$highRiskPiiSeen): string {
                    return $this->redactMatch((string) $m[0], $type, $kind, $counters, $valuesByType, $types, $count, $secretSeen, $highRiskPiiSeen);
                }, $content) ?? $content;
            }

            if ($secretSeen) {
                $failure = 'secret_detected';
            } elseif ($highRiskPiiSeen) {
                $failure = 'high_risk_pii';
            } elseif ($sensitiveTopic) {
                $failure = 'sensitive_topic';
            } else {
                $failure = null;
            }

            $out[] = ['role' => $message['role'], 'content' => $content];
        }

        // Scan de contrôle post-caviardage : relire le texte produit et
        // échouer si un élément à haut risque subsiste. On ne renvoie jamais
        // le texte non caviardé : messages reste la version caviardée.
        $residualReason = null;
        foreach ($out as $message) {
            $residualReason ??= $this->residualReason($message['content']);
        }
        if ($residualReason !== null) {
            $failure = $residualReason;
        }

        $scanPassed = $failure === null;
        $failureReason = $failure;

        // Confiance : 1,0 de base, -0,1 par type à haut risque présent.
        $highRiskTypes = array_intersect($types, self::HIGH_RISK_TYPES);
        $confidence = $scanPassed ? max(0.0, 1.0 - 0.1 * count($highRiskTypes)) : 0.0;

        return new AnonymizeOutcome(
            messages: $out,
            redactionCount: $count,
            redactionTypes: array_values(array_unique($types)),
            confidence: $confidence,
            scanPassed: $scanPassed,
            failureReason: $failureReason,
        );
    }

    /**
     * Règles de caviardage, de la plus spécifique à la plus générique.
     * L'ordre est important : les secrets et les URL passent avant les
     * courriels et les identifiants, les MAC avant les IPv6, etc.
     *
     * @return array<int, array{0: non-empty-string, 1: string, 2: 'token'|'card'}>
     */
    private function rules(): array
    {
        return [
            [self::P_PEM, 'SECRET', 'token'],
            [self::P_JWT, 'SECRET', 'token'],
            [self::P_AUTHORIZATION, 'SECRET', 'token'],
            [self::P_SESSION, 'SECRET', 'token'],
            [self::P_CREDENTIAL_URL, 'SECRET', 'token'],
            [self::P_KNOWN_PREFIX, 'SECRET', 'token'],
            [self::P_URL, 'URL', 'url'],
            [self::P_IBAN, 'IBAN', 'token'],
            [self::P_CARD, 'CARD', 'card'],
            [self::P_PHONE, 'PHONE', 'token'],
            [self::P_MAC, 'MAC', 'token'],
            [self::P_IPV6, 'IP', 'token'],
            [self::P_IPV4, 'IP', 'token'],
            [self::P_EMAIL, 'EMAIL', 'token'],
            [self::P_HANDLE, 'HANDLE', 'token'],
            [self::P_ADDRESS, 'ADDRESS', 'token'],
            [self::P_ORDER_REF, 'ID', 'token'],
            [self::P_PLATE, 'ID', 'token'],
            [self::P_HEX_KEY, 'SECRET', 'token'],
        ];
    }

    /**
     * Caviarde une correspondance : jeton numéroté par type, stable pour une
     * même valeur. $kind 'card' vérifie la clé de Luhn (une carte invalide
     * n'est pas caviardée), 'url' conserve l'hôte et le chemin quand c'est sûr.
     *
     * @param array<string, int> $counters
     * @param array<string, array<string, int>> $valuesByType
     * @param array<int, string> $types
     */
    private function redactMatch(
        string $value,
        string $type,
        string $kind,
        array &$counters,
        array &$valuesByType,
        array &$types,
        int &$count,
        bool &$secretSeen,
        bool &$highRiskPiiSeen,
    ): string {
        if ($type === 'CARD' && !$this->luhnValid($value)) {
            return $value; // Carte invalide (Luhn) : pas un numéro de carte, on ne caviarde pas.
        }
        if ($type === 'SECRET') {
            $secretSeen = true;
        }
        if ($type === 'IBAN' || $type === 'CARD') {
            $highRiskPiiSeen = true;
        }
        $safeUrl = $kind === 'url' && $this->isUrlSafeToKeep($value);

        // Une valeur répétée réutilise son numéro et ne compte qu'une fois.
        $number = $valuesByType[$type][$value] ?? null;
        if ($number === null) {
            if ($safeUrl) {
                // URL conservée (query caviardée) : pas de jeton numéroté.
                $number = 0;
            } else {
                $counters[$type] = ($counters[$type] ?? 0) + 1;
                $number = $counters[$type];
            }
            $valuesByType[$type][$value] = $number;
            $count++;
        }

        $token = $safeUrl ? $this->redactUrlQuery($value) : sprintf('[%s_%d]', $type, $number);

        if (!in_array($type, $types, true)) {
            $types[] = $type;
        }

        return $token;
    }

    /**
     * Une URL est conservée (query caviardée) seulement si son chemin ne
     * contient ni jeton ni identifiant utilisateur ; sinon elle est
     * entièrement remplacée par [URL_n].
     */
    private function isUrlSafeToKeep(string $url): bool
    {
        if (str_contains($url, '@')) {
            return false; // Identifiants utilisateur dans l'URL.
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                continue;
            }
            // Segment long (jeton, clé, UUID en continu) dans le chemin.
            if (preg_match('/^[A-Za-z0-9_-]{20,}$/', $segment) === 1) {
                return false;
            }
        }

        return true;
    }

    /** Conserve schéma, hôte et chemin ; remplace chaque valeur de requête par [REDACTED]. */
    private function redactUrlQuery(string $url): string
    {
        return preg_replace_callback('/([?&][^=+&]+)=([^&#]*)/', static fn (array $m): string => $m[1].'=[REDACTED]', $url) ?? $url;
    }

    /** Clé de Luhn : somme des chiffres (rang pair doublé, -9 si > 9) divisible par 10. */
    private function luhnValid(string $value): bool
    {
        $digits = array_map(intval(...), str_split(preg_replace('/\D/', '', $value) ?? ''));
        $length = count($digits);
        if ($length < 13 || $length > 19) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < $length; ++$i) {
            $digit = $digits[$length - 1 - $i];
            if ($i % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }

        return $sum % 10 === 0;
    }

    /**
     * Le texte relève-t-il d'un sujet sensible (santé, juridique, intime,
     * bancaire, authentification) ? Un mot-clé de DistillSettings::sensitiveKeywords()
     * ne suffit pas seul : il faut un contexte sensible dans le message.
     */
    private function isSensitiveTopic(string $content): bool
    {
        $folded = $this->foldLower($content);

        // 1. Contexte sensible explicite : le tour est exclu d'office.
        foreach (self::SENSITIVE_CONTEXT_WORDS as $word) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($word, '/').'(?![\p{L}])/', $folded) === 1) {
                return true;
            }
        }

        // 2. Mot-clé de configuration : exige un contexte (détection de PII
        //    bancaire faite plus haut, ou mot de contexte ci-dessus).
        $hasContext = false;
        foreach (self::SENSITIVE_CONTEXT_WORDS as $word) {
            if (str_contains($folded, $word)) {
                $hasContext = true;
                break;
            }
        }
        if (!$hasContext) {
            return false;
        }
        foreach ($this->settings->sensitiveKeywords() as $keyword) {
            $foldedKeyword = $this->foldLower($keyword);
            if (preg_match('/(?<![\p{L}])'.preg_quote($foldedKeyword, '/').'(?![\p{L}])/', $folded) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scan de contrôle : relit le texte caviardé et renvoie un motif d'échec
     * à code stable si un élément à haut risque subsiste.
     */
    private function residualReason(string $content): ?string
    {
        $secretPatterns = [
            self::P_PEM, self::P_JWT, self::P_AUTHORIZATION, self::P_SESSION,
            self::P_CREDENTIAL_URL, self::P_KNOWN_PREFIX, self::P_HEX_KEY,
        ];
        foreach ($secretPatterns as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return 'residual_secret';
            }
        }

        $piiPatterns = [
            self::P_EMAIL, self::P_IBAN, self::P_PHONE,
        ];
        foreach ($piiPatterns as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return 'residual_high_risk_pii';
            }
        }
        // Carte : uniquement si la correspondance est valide par Luhn.
        if (preg_match(self::P_CARD, $content, $m) === 1 && $this->luhnValid($m[0])) {
            return 'residual_high_risk_pii';
        }

        return null;
    }

    /** Pliage casse + accents (français) pour les comparaisons de mots-clés. */
    private function foldLower(string $value): string
    {
        $lower = mb_strtolower($value, 'UTF-8');

        return strtr($lower, self::ACCENT_MAP);
    }
}
