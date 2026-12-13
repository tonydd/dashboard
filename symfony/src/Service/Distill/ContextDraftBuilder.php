<?php

namespace App\Service\Distill;

use App\Exception\DistillTeacherException;

/**
 * Construction d'un brouillon de contexte injectable, par le modèle enseignant.
 *
 * Étapes : lecture des JSONL d'entrée (jeux de candidats « chat » et « fill »),
 * filtrage (scan de contrôle passé, réponse enseignante en français et de
 * longueur bornée, déduplication par empreinte, plafond par sujet), puis
 * condensation par le teacher en un bloc d'instructions concis (style system
 * prompt, français, 1 à 3 k jetons).
 *
 * Quand un bloc est déjà en service (option `--base` de la commande), il est fourni
 * au teacher qui doit le COMPLÉTER : même plan, mêmes règles conservées puis
 * enrichies par ce qu'apprennent les exemples du jour. Une seule condensation dans
 * ce mode, le teacher rendant le bloc complet et non un fragment.
 *
 * Les appels teacher comptent dans le MÊME budget de quota et passent par les
 * mêmes garde-fous (TeacherQuotaGuard) : lecture GET /key avant chaque appel,
 * marge de sécurité, rythme plafonné, arrêt fail-closed sur 402/403/429 ou
 * état incertain.
 *
 * Le brouillon est écrit en context-draft-v<N>-<sha256[:12]>.md dans le
 * répertoire de sortie, avec l'en-tête en deux lignes attendu par le chargeur
 * côté home-server : ligne 1 « <!-- context: v1 --> », ligne 2 « <!--
 * sha256: <empreinte SHA-256 complète du corps> --> », puis le corps tel quel. Le hash du contenu est l'identifiant du bloc injecté : un changement
 * de contenu invalide le cache KV exactement une fois (règle PROMPT_CACHE.md).
 */
class ContextDraftBuilder
{
    /** Longueurs (caractères) acceptées pour la réponse enseignante source. */
    private const MIN_TEACHER_CHARS = 120;
    private const MAX_TEACHER_CHARS = 6000;

    /** Troncature d'un extrait dans le prompt de condensation (caractères). */
    private const EXCERPT_MAX_CHARS = 1200;

    /** Plafond d'enregistrements retenus par sujet. */
    private const CAP_PER_TOPIC = 12;

    /** Nombre maximal d'enregistrements par appel de condensation. */
    private const CHUNK_SIZE = 12;

    /** Trousse de détection de français (heuristique locale, aucune dépendance). */
    private const FRENCH_MARKERS = [' le ', ' la ', ' les ', ' des ', ' une ', ' que ', ' dans ', ' pour ', ' avec ', ' sur ', ' est ', ' sont '];

    private const CONDENSATION_SYSTEM = <<<'TXT'
        Tu produis un bloc d'instructions permanent, en français, destiné à être
        injecté en tête du message system d'un assistant de recherche (LLM local).
        À partir des exemples fournis (questions et bonnes réponses), déduis des
        règles stables : planification de requêtes, choix et pondération des
        sources, croisement des sources avec citations [S1]..[Sn], gestion des
        désaccords, qualité de rédaction française.
        Réponds UNIQUEMENT par le contenu du bloc, en markdown, en français, sans
        titre, sans méta-commentaire, sans placeholder ni exemple numérique
        spécifique aux extraits fournis. Vise 1 à 3 mille jetons maximum.
        TXT;

    /** Consigne constante quand un bloc déjà en service doit être complété. */
    private const CONDENSATION_SYSTEM_BASE = <<<'TXT'
        Tu complètes un bloc d'instructions permanent déjà en service, en français,
        destiné à être injecté en tête du message system d'un assistant de recherche
        (LLM local).
        Le bloc existant t'est fourni : conserve son plan, son vocabulaire et toutes
        ses règles ; tu peux les enrichir, les préciser ou les réorganiser, mais tu ne
        supprimes aucune consigne sans raison explicite.
        À partir des exemples fournis (questions et bonnes réponses), intègre ce
        qu'ils apprennent : planification de requêtes, choix et pondération des
        sources, croisement des sources avec citations [S1]..[Sn], gestion des
        désaccords, qualité de rédaction française.
        Réponds UNIQUEMENT par le bloc complet mis à jour, en markdown, en français,
        sans titre de méta-commentaire, sans placeholder ni exemple numérique
        spécifique aux extraits fournis.
        TXT;

    public function __construct(
        private readonly DistillSettings $settings,
        private readonly OpenRouterTeacher $teacher,
        private readonly TeacherQuotaGuard $guard,
        private readonly DistillExporter $exporter,
    ) {
    }

    /**
     * @param array<int, string> $inputPaths chemins des JSONL d'entrée
     *
     * @return array<string, mixed> résumé (filtres, appels, fichier produit)
     */
    public function build(array $inputPaths, string $outputDirectory, bool $live, ?string $until = null, array $origins = ['chat'], ?string $baseBody = null): array
    {
        $baseBody = $baseBody === null || trim($baseBody) === '' ? null : trim($baseBody);
        $timezone = new \DateTimeZone($this->settings->timezone());
        $startedAt = new \DateTimeImmutable('now', $timezone);
        $deadline = (new DistillWindow($this->settings->timezone(), $this->settings->deadline()))->deadline($until, $startedAt);
        $targetDate = $startedAt->format('Y-m-d');
        $runId = 'context-build-'.$targetDate.'-'.$startedAt->format('Ymd\THis');

        [$selected, $counters] = $this->select($inputPaths, $origins);

        if ($live && ($errors = $this->settings->openRouterConfigurationErrors()) !== []) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER,
                true,
                null,
                'Configuration OpenRouter incomplète : '.implode(',', $errors),
            );
        }

        $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'context_build_started', [
            'status' => 'started',
            'details' => [
                'live' => $live,
                'inputs' => $inputPaths,
                'selected' => $counters['selected'],
                'skipped' => $counters['skipped'],
                'base' => $baseBody === null ? 'none' : substr(hash('sha256', $baseBody), 0, 12),
            ],
        ]));

        $sections = [];
        $quota = new QuotaState();
        $lastExternalCallAt = null;
        $stopReason = 'no_records';

        // Avec une base, une seule condensation : le teacher rend le bloc complet
        // mis à jour, pas un fragment à recoller aux autres.
        $chunks = $baseBody === null ? array_chunk($selected, self::CHUNK_SIZE) : [array_slice($selected, 0, self::CHUNK_SIZE)];

        foreach ($chunks as $chunkIndex => $chunk) {
            if (new \DateTimeImmutable('now', $timezone) >= $deadline) {
                $stopReason = 'deadline_reached';
                break;
            }
            if (!$live) {
                ++$counters['dry_run'];
                $stopReason = 'dry_run';
                continue;
            }
            $stopReason = 'completed';
            try {
                $quota = $this->guard->acquire($runId, $targetDate);
                $this->guard->throttle($lastExternalCallAt);
                $lastExternalCallAt = microtime(true);
                $result = $this->teacher->complete($this->condensationMessages($chunk, $baseBody));
                ++$counters['condensed'];
            } catch (DistillTeacherException $e) {
                $stopReason = $e->reason;
                $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'context_build_failed', [
                    'status' => 'failed',
                    'reason_code' => $e->reason,
                    'retry_after_seconds' => $e->retryAfterSeconds,
                ]));
                break;
            }
            $sections[] = $result->content;
            $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'context_build_chunk', [
                'status' => 'completed',
                'model' => $result->actualModel,
                'provider' => $result->provider,
                'completion_tokens' => $result->completionTokens,
                'details' => ['chunk_index' => $chunkIndex, 'records' => count($chunk)],
            ]));
        }

        $written = null;
        if ($sections !== []) {
            $body = trim(implode("\n\n", $sections));
            $written = $this->writeDraft($outputDirectory, $body);
        }

        $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'context_build_completed', [
            'status' => $live ? 'completed' : 'dry_run',
            'records_exported' => count($selected),
            'quota_used' => $quota->used,
            'quota_limit' => $quota->limit,
            'quota_remaining' => $quota->remaining,
            'details' => [
                'stop_reason' => $stopReason,
                'output_path' => $written,
                'counters' => $counters,
            ],
        ]));

        return [
            'run_id' => $runId,
            'live' => $live,
            'origins' => array_values($origins),
            'base' => $baseBody === null ? null : ['sha256' => hash('sha256', $baseBody), 'chars' => mb_strlen($baseBody)],
            'stop_reason' => $stopReason,
            'counters' => $counters,
            'output_path' => $written,
            'quota' => ['used' => $quota->used, 'limit' => $quota->limit, 'remaining' => $quota->remaining],
        ];
    }

    /**
     * Lecture, filtrage, déduplication et plafonnage des enregistrements
     * d'entrée. Aucune ligne invalide n'est retenue ni réécrite.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, int>}
     */
    private function select(array $inputPaths, array $origins): array
    {
        $counters = ['lines' => 0, 'invalid_json' => 0, 'filtered_origin' => 0, 'skipped' => 0, 'selected' => 0, 'dry_run' => 0, 'condensed' => 0];
        $perTopic = [];
        $seen = [];
        $selected = [];
        foreach ($inputPaths as $path) {
            if (!is_file($path)) {
                throw new \RuntimeException('Fichier d\'entrée introuvable : '.$path);
            }
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                throw new \RuntimeException('Fichier d\'entrée illisible : '.$path);
            }
            try {
                while (($line = fgets($handle)) !== false) {
                    ++$counters['lines'];
                    $record = json_decode(trim($line), true);
                    if (!is_array($record)) {
                        ++$counters['invalid_json'];
                        continue;
                    }
                    // Les enregistrements sans champ origin sont des enregistrements chat.
                    $origin = (string) ($record['origin'] ?? 'chat');
                    if (!in_array($origin, $origins, true)) {
                        ++$counters['filtered_origin'];
                        continue;
                    }
                    $reason = $this->rejectionReason($record);
                    if ($reason !== null) {
                        ++$counters['skipped'];
                        continue;
                    }
                    // Contrat d'export : la réponse enseignante est dans
                    // « teacher_target » (clé historique « teacher.content »).
                    $hash = $this->exporter->hash((string) ($record['teacher_target'] ?? ''));
                    if (isset($seen[$hash])) {
                        ++$counters['skipped'];
                        continue;
                    }
                    $topic = (string) ($record['topic'] ?? 'chat');
                    if (($perTopic[$topic] ?? 0) >= self::CAP_PER_TOPIC) {
                        ++$counters['skipped'];
                        continue;
                    }
                    $seen[$hash] = true;
                    $perTopic[$topic] = ($perTopic[$topic] ?? 0) + 1;
                    $selected[] = $record;
                    ++$counters['selected'];
                }
            } finally {
                fclose($handle);
            }
        }

        return [$selected, $counters];
    }

    /**
     * Raisons d'exclusion d'un enregistrement : scan de contrôle, langue,
     * longueur de la réponse enseignante. Renvoie null si l'enregistrement
     * peut participer à la condensation.
     *
     * @param array<string, mixed> $record
     */
    private function rejectionReason(array $record): ?string
    {
        $privacy = is_array($record['privacy'] ?? null) ? $record['privacy'] : [];
        if (($privacy['post_scan_passed'] ?? null) !== true) {
            return 'post_scan_not_passed';
        }
        // Contrat d'export : la réponse enseignante est dans « teacher_target »
        // (clé historique « teacher.content »).
        $target = (string) ($record['teacher_target'] ?? ($record['teacher']['content'] ?? ''));
        $length = mb_strlen(trim($target));
        if ($length < self::MIN_TEACHER_CHARS || $length > self::MAX_TEACHER_CHARS) {
            return 'teacher_length_out_of_range';
        }
        $language = (string) ($record['language'] ?? '');
        if ($language !== '' && $language !== 'fr') {
            return 'language_not_french';
        }
        if (!$this->looksFrench($target)) {
            return 'language_not_french';
        }

        return null;
    }

    /** Heuristique locale de détection du français (mots très fréquents). */
    private function looksFrench(string $text): bool
    {
        $lower = ' '.mb_strtolower(str_replace("\n", ' ', $text)).' ';
        $hits = 0;
        foreach (self::FRENCH_MARKERS as $marker) {
            $hits += substr_count($lower, $marker);
        }

        return $hits >= 3;
    }

    /**
     * Messages de condensation : constantes dans le système, les extraits en
     * fin du message utilisateur (règle PROMPT_CACHE.md).
     *
     * @param array<int, array<string, mixed>> $chunk
     * @param string|null $baseBody bloc en service à compléter, s'il y en a un
     *
     * @return array<int, array{role: string, content: string}>
     */
    private function condensationMessages(array $chunk, ?string $baseBody = null): array
    {
        $parts = [];
        if ($baseBody !== null) {
            $parts[] = "BLOC ACTUEL À COMPLÉTER (à conserver et enrichir) :\n".$baseBody;
        }
        $parts[] = "EXEMPLES (question puis bonne réponse) :";
        foreach ($chunk as $index => $record) {
            $user = '';
            $messages = is_array($record['training_messages'] ?? null) ? $record['training_messages'] : [];
            foreach ($messages as $message) {
                if (($message['role'] ?? null) === 'user') {
                    $user = (string) $message['content'];
                }
            }
            $user = mb_substr(trim($user), 0, self::EXCERPT_MAX_CHARS);
            $answer = mb_substr(trim((string) ($record['teacher_target'] ?? '')), 0, self::EXCERPT_MAX_CHARS);
            $parts[] = "EXEMPLE ".($index + 1)."\nQUESTION :\n".$user."\nBONNE RÉPONSE :\n".$answer;
        }
        if ($baseBody === null) {
            $parts[] = "TASK :\nProduis maintenant le bloc d'instructions permanent décrit dans ta consigne, à partir de ces exemples. Rédige en français.";

            return [
                ['role' => 'system', 'content' => self::CONDENSATION_SYSTEM],
                ['role' => 'user', 'content' => implode("\n\n", $parts)],
            ];
        }

        $parts[] = "TASK :\nRenvoie maintenant le bloc complet mis à jour, en français, en markdown, en conservant le plan et toutes les règles du bloc actuel, enrichies par ce que montrent les exemples. Reste sous ".$this->settings->contextDraftMaxTokens()." jetons.";

        return [
            ['role' => 'system', 'content' => self::CONDENSATION_SYSTEM_BASE],
            ['role' => 'user', 'content' => implode("\n\n", $parts)],
        ];
    }

    /**
     * Écriture atomique du brouillon : context-draft-v<N>-<sha256[:12]>.md,
     * en-tête en DEUX lignes au contrat attendu par le chargeur côté
     * home-server (context_loader.parse_context_file, installé tel quel par
     * tools/build_context.py) :
     *   ligne 1 : `<!-- context: v1 -->`
     *   ligne 2 : `<!-- sha256:<sha256 hex du corps, sans le newline final> -->`
     * puis le corps tel quel. Fichier privé (0600). La version du nom de
     * fichier est la suivante des brouillons déjà présents (numérotation
     * humaine) ; l'empreinte du corps est celle que compare le chargeur, et
     * son changement pilote l'invalidation KV côté backend (une seule fois).
     */
    private function writeDraft(string $outputDirectory, string $body): string
    {
        if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0700, true) && !is_dir($outputDirectory)) {
            throw new \RuntimeException('Création du répertoire de sortie impossible : '.$outputDirectory);
        }
        $nextVersion = 1;
        foreach (glob($outputDirectory.'/context-draft-v*.md') ?: [] as $existing) {
            if (preg_match('/context-draft-v(\d+)-/', (string) basename($existing), $matches) === 1) {
                $nextVersion = max($nextVersion, ((int) $matches[1]) + 1);
            }
        }
        $hash = hash('sha256', $body);
        $short = substr($hash, 0, 12);
        $header = "<!-- context: v1 -->\n<!-- sha256: ".$hash." -->\n";
        $path = $outputDirectory.'/context-draft-v'.$nextVersion.'-'.$short.'.md';

        $temporary = $path.'.tmp-'.bin2hex(random_bytes(6));
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Écriture du brouillon de contexte impossible.');
        }
        try {
            fwrite($handle, $header.$body."\n");
            fflush($handle);
            if (function_exists('fsync')) {
                fsync($handle);
            }
        } finally {
            fclose($handle);
        }
        @chmod($temporary, 0600);
        if (!rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Renommage atomique du brouillon de contexte impossible.');
        }

        return $path;
    }
}
