<?php

namespace App\Service\Chat;

/**
 * Détection légère de la langue d'un texte (sans dépendance externe), pour
 * forcer la cohérence du LLM : il doit répondre dans la langue de la question,
 * et une question en français doit produire des résultats centrés sur la France.
 *
 * Heuristique : score par langue = nombre de mots-outils reconnus (frontières
 * de mots, insensible à la casse) + 2 × nombre de caractères accentués
 * caractéristiques. Langue par défaut : français (tableau de bord francophone).
 */
final class ChatLanguageDetector
{
    /** @var array<string, array<int, string>> mots-outils par code ISO 639-1 (minuscules). */
    private const MARKERS = [
        'fr' => ['le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'et', 'est', 'en', 'dans', 'pour', 'avec', 'sur', 'pas', 'plus', 'que', 'qui', 'ce', 'cet', 'cette', 'son', 'sa', 'ses', 'nous', 'vous', 'je', 'à', 'au', 'aux', 'ne', 'il', 'elle', 'on', 'mais', 'ou', 'donc', 'leur', 'leurs', 'être', 'avoir', 'très', 'tout', 'tous', 'comme', 'quand', 'où', 'si'],
        'en' => ['the', 'and', 'is', 'are', 'was', 'were', 'what', 'how', 'why', 'when', 'where', 'with', 'for', 'this', 'that', 'these', 'those', 'you', 'your', 'does', 'do', 'did', 'should', 'would', 'could', 'can', 'will', 'not', 'from', 'have', 'has', 'been', 'in', 'on', 'of', 'to', 'it', 'its', 'if', 'then', 'than'],
        'de' => ['der', 'die', 'das', 'und', 'ist', 'sind', 'nicht', 'mit', 'für', 'auf', 'ein', 'eine', 'ich', 'du', 'sie', 'wir', 'ihr', 'den', 'dem', 'des', 'auch', 'oder', 'aber', 'wenn', 'wie', 'was', 'wer', 'wo', 'noch', 'schon', 'nicht', 'sich', 'sind', 'worden'],
        'es' => ['el', 'la', 'los', 'las', 'un', 'una', 'de', 'del', 'y', 'es', 'son', 'en', 'con', 'por', 'para', 'que', 'qué', 'como', 'cuál', 'cuando', 'donde', 'esto', 'esta', 'este', 'ese', 'esa', 'mi', 'tu', 'su', 'sus', 'no', 'sí', 'pero', 'porque', 'más', 'también'],
        'it' => ['il', 'lo', 'la', 'i', 'gli', 'le', 'un', 'una', 'di', 'del', 'della', 'e', 'è', 'sono', 'in', 'con', 'per', 'non', 'che', 'come', 'quando', 'dove', 'questo', 'questa', 'questi', 'queste', 'mio', 'mia', 'tuo', 'tua', 'suo', 'sua', 'anche', 'più'],
        'pt' => ['o', 'a', 'os', 'as', 'um', 'uma', 'de', 'do', 'da', 'e', 'é', 'são', 'em', 'com', 'para', 'por', 'que', 'como', 'quando', 'onde', 'isto', 'esta', 'este', 'meu', 'minha', 'seu', 'sua', 'não', 'mas', 'porque', 'mais'],
    ];

    /** @var array<string, string> caractères accentués caractéristiques par langue. */
    private const ACCENTS = [
        'fr' => 'àâäçéèêëîïôöùûüÿœæ',
        'de' => 'äöüß',
        'es' => 'áéíóúñ¿¡',
        'it' => 'àèéìòù',
        'pt' => 'ãõáéíóúâêôç',
    ];

    /** Codes ISO triés par priorité en cas d'égalité (français d'abord). */
    private const PRIORITY = ['fr', 'en', 'de', 'es', 'it', 'pt'];

    private const NAMES = [
        'fr' => 'français',
        'en' => 'anglais',
        'de' => 'allemand',
        'es' => 'espagnol',
        'it' => 'italien',
        'pt' => 'portugais',
    ];

    private const SEARXNG = [
        'fr' => 'fr-FR',
        'en' => 'en-US',
        'de' => 'de-DE',
        'es' => 'es-ES',
        'it' => 'it-IT',
        'pt' => 'pt-PT',
    ];

    /** Code ISO 639-1 détecté ('fr' par défaut). */
    public static function detect(string $text): string
    {
        $text = mb_strtolower(trim($text));
        if ($text === '') {
            return 'fr';
        }
        $scores = [];
        foreach (self::PRIORITY as $iso) {
            $words = self::MARKERS[$iso] ?? [];
            $score = 0;
            foreach ($words as $word) {
                $score += preg_match_all('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/u', $text);
            }
            $accents = self::ACCENTS[$iso] ?? '';
            if ($accents !== '') {
                $score += 2 * preg_match_all('/['.$accents.']/u', $text);
            }
            $scores[$iso] = $score;
        }
        $best = 'fr';
        $bestScore = 0;
        foreach (self::PRIORITY as $iso) {
            if ($scores[$iso] > $bestScore) {
                $bestScore = $scores[$iso];
                $best = $iso;
            }
        }

        return $best;
    }

    /** Nom de la langue en français, pour l'injecter dans les prompts. */
    public static function name(string $iso): string
    {
        return self::NAMES[$iso] ?? $iso;
    }

    /** Code de langue SearXNG (ex. fr-FR) pour le paramètre ?language= de /search. */
    public static function searxng(string $iso): string
    {
        return self::SEARXNG[$iso] ?? 'fr-FR';
    }
}
