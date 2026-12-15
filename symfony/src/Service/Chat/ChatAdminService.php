<?php

namespace App\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Pilotage admin du LLM local via le research-middleware :
 * - GET /admin/config  : configuration courante (profils par mode + serveur) ;
 * - PUT /admin/config  : sauvegarde ; le middleware redémarre llama-server
 *   via le superviseur si les paramètres de démarrage ont changé.
 *
 * Après chaque lecture/écriture réussie, un snapshot des profils est stocké en
 * KeyValue (ChatLlmProfiles) : la génération l'utilise pour estimer la
 * progression du flux (max_tokens effectifs par niveau) sans requête HTTP.
 *
 * syncConfig() relit périodiquement la configuration (scheduler + commande
 * app:chat:config:sync) et journalise en warning tout écart avec le snapshot
 * précédent — détection des changements faits hors admin.
 */
final readonly class ChatAdminService
{
    private const CONFIG_TIMEOUT_SECONDS = 8;

    /** PUT /admin/config peut déclencher un redémarrage du backend LLM. */
    private const SAVE_TIMEOUT_SECONDS = 330;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $researchMiddlewareUrl,
        private string $researchMiddlewareToken,
        private KeyValueRepository $keyValues,
        // Optionnel : journalise la dérive détectée par syncConfig() (scheduler).
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return array{profiles: array<string, mixed>, server: array<string, mixed>}|null
     *         null si le middleware est injoignable ou répond mal (page admin : afficher les valeurs de repli)
     */
    public function fetchConfig(): ?array
    {
        try {
            $response = $this->httpClient->request('GET', $this->url('/admin/config'), [
                'headers' => ['Authorization' => 'Bearer '.$this->researchMiddlewareToken],
                'timeout' => self::CONFIG_TIMEOUT_SECONDS,
            ]);
            if ($response->getStatusCode() !== 200) {
                return null;
            }
            $data = $response->toArray();
        } catch (ExceptionInterface|TransportException) {
            return null;
        }
        $profiles = $data['profiles'] ?? null;
        $server = $data['server'] ?? null;
        if (!is_array($profiles) || !is_array($server)) {
            return null;
        }
        $this->storeSnapshot(['profiles' => $profiles]);

        return ['profiles' => $profiles, 'server' => $server];
    }

    /**
     * Resynchronisation périodique de la configuration du middleware
     * (scheduler, minute 7 de chaque quart d'heure, et commande manuelle
     * app:chat:config:sync) : relit GET /admin/config — fetchConfig() met à jour
     * le snapshot ChatLlmProfiles — et compare les profils au snapshot précédent.
     * Un changement fait hors admin (édition directe de llm-config.json sur
     * home-server) est donc journalisé en warning au lieu de dériver en silence
     * jusqu'à la prochaine ouverture de la page admin.
     *
     * Premier passage sans snapshot : la référence est initialisée sans dérive
     * (sinon les dix profils seraient signalés comme « nouveaux »).
     *
     * @return array{ok: bool, drift: list<string>} ok=false si le middleware est injoignable ; drift = descriptions lisibles des écarts constatés
     */
    public function syncConfig(): array
    {
        $previous = $this->keyValues->getValue(KeyValueKey::ChatLlmProfiles);
        $previousProfiles = is_array($previous['profiles'] ?? null) ? $previous['profiles'] : [];

        $config = $this->fetchConfig();
        if ($config === null) {
            $this->logger?->info('ChatAdminService.syncConfig : middleware LLM injoignable, resynchronisation ignorée.');

            return ['ok' => false, 'drift' => []];
        }

        if ($previousProfiles === []) {
            $this->logger?->info('ChatAdminService.syncConfig : aucun snapshot précédent, référence initialisée.');

            return ['ok' => true, 'drift' => []];
        }

        $drift = self::diffProfiles($previousProfiles, $config['profiles']);
        foreach ($drift as $line) {
            $this->logger?->warning('ChatAdminService.syncConfig : dérive de configuration middleware — '.$line);
        }

        return ['ok' => true, 'drift' => $drift];
    }

    /**
     * Écart champ par champ entre deux jeux de profils (mêmes clés : union des
     * noms ; valeurs comparées strictement, « extra » en comparaison loose car
     * décodées JSON). Les profils ajoutés ou supprimés sont signalés aussi.
     *
     * @param array<string, mixed> $old profils du snapshot précédent
     * @param array<string, mixed> $new profils fraîchement lus
     * @return list<string>
     */
    private static function diffProfiles(array $old, array $new): array
    {
        $drift = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $name) {
            $oldProfile = is_array($old[$name] ?? null) ? $old[$name] : [];
            $newProfile = is_array($new[$name] ?? null) ? $new[$name] : [];

            if ($oldProfile === [] && $newProfile !== []) {
                $drift[] = $name.' : profil ajouté côté middleware';
                continue;
            }
            if ($newProfile === [] && $oldProfile !== []) {
                $drift[] = $name.' : profil supprimé côté middleware';
                continue;
            }

            foreach (array_unique(array_merge(array_keys($oldProfile), array_keys($newProfile))) as $field) {
                $oldValue = $oldProfile[$field] ?? null;
                $newValue = $newProfile[$field] ?? null;
                $same = $field === 'extra'
                    ? json_encode($oldValue) === json_encode($newValue)
                    : $oldValue === $newValue;
                if (!$same) {
                    $drift[] = sprintf(
                        '%s.%s : %s → %s',
                        $name,
                        $field,
                        json_encode($oldValue, \JSON_UNESCAPED_UNICODE),
                        json_encode($newValue, \JSON_UNESCAPED_UNICODE),
                    );
                }
            }
        }

        return $drift;
    }

    /**
     * État des dépendances du middleware (GET /health, sans toucher au verrou
     * de génération) : llm/searxng joignables, génération en cours. Null si le
     * middleware est injoignable ou répond mal (affichage dégradé).
     *
     * @return array{llm: bool, searxng: bool, busy: bool}|null
     */
    public function fetchHealth(): ?array
    {
        try {
            $response = $this->httpClient->request('GET', $this->url('/health'), [
                'headers' => ['Authorization' => 'Bearer '.$this->researchMiddlewareToken],
                'timeout' => 5,
            ]);
            if ($response->getStatusCode() !== 200) {
                return null;
            }
            $data = $response->toArray();
        } catch (ExceptionInterface|TransportException) {
            return null;
        }
        if (!is_bool($data['llm'] ?? null) || !is_bool($data['searxng'] ?? null) || !is_bool($data['busy'] ?? null)) {
            return null;
        }

        return ['llm' => $data['llm'], 'searxng' => $data['searxng'], 'busy' => $data['busy']];
    }

    /**
     * Contexte système actuellement injecté par le middleware en tête de chaque
     * requête (GET /context, lecture seule) : version, empreinte, jetons, corps.
     * Null si le middleware est injoignable ou répond mal (affichage dégradé).
     *
     * @return array{enabled: bool, valid: bool, version: string|null, sha256: string|null, tokens: int, max_tokens: int, size: int, updated_at: string|null, body: string|null}|null
     */
    public function fetchContext(): ?array
    {
        try {
            $response = $this->httpClient->request('GET', $this->url('/context'), [
                'headers' => ['Authorization' => 'Bearer '.$this->researchMiddlewareToken],
                'timeout' => 5,
            ]);
            if ($response->getStatusCode() !== 200) {
                return null;
            }
            $data = $response->toArray();
        } catch (ExceptionInterface|TransportException) {
            return null;
        }
        if (!is_bool($data['enabled'] ?? null) || !is_bool($data['valid'] ?? null)) {
            return null;
        }

        return [
            'enabled' => $data['enabled'],
            'valid' => $data['valid'],
            'version' => is_string($data['version'] ?? null) ? $data['version'] : null,
            'sha256' => is_string($data['sha256'] ?? null) ? $data['sha256'] : null,
            'tokens' => is_int($data['tokens'] ?? null) ? $data['tokens'] : 0,
            'max_tokens' => is_int($data['max_tokens'] ?? null) ? $data['max_tokens'] : 0,
            'size' => is_int($data['size'] ?? null) ? $data['size'] : 0,
            'updated_at' => is_string($data['updated_at'] ?? null) ? $data['updated_at'] : null,
            'body' => is_string($data['body'] ?? null) ? $data['body'] : null,
        ];
    }

    /**
     * Sauvegarde la configuration LLM côté middleware.
     *
     * @param array<string, mixed> $profiles profils par mode ou usage, incluant les profils historiques
     * @param array<string, mixed> $server   paramètres de démarrage llama-server
     * @return array{ok: bool, restarted: bool, message: string} message lisible pour le flash admin
     */
    public function saveConfig(array $profiles, array $server): array
    {
        try {
            $response = $this->httpClient->request('PUT', $this->url('/admin/config'), [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->researchMiddlewareToken,
                    'Content-Type' => 'application/json',
                ],
                'json' => ['profiles' => $profiles, 'server' => $server],
                'timeout' => self::SAVE_TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            $data = $response->toArray();
        } catch (ExceptionInterface|TransportException $e) {
            return ['ok' => false, 'restarted' => false, 'message' => 'Middleware LLM injoignable : '.($e->getMessage() ?: 'erreur réseau').'.'];
        }

        $detail = is_string($data['detail'] ?? null) ? $data['detail'] : '';
        if ($status === 200) {
            $this->storeSnapshot(['profiles' => $profiles]);

            return [
                'ok' => true,
                'restarted' => ($data['restarted'] ?? false) === true,
                'message' => $detail !== '' ? $detail : 'Configuration LLM enregistrée.',
            ];
        }

        $reason = match (true) {
            $status === 400 => 'valeurs refusées par le middleware',
            $status === 409 => 'une génération est en cours (config enregistrée, redémarrage non effectué)',
            $status === 503 => 'le superviseur LLM n\'a pas pu redémarrer le backend',
            default => 'erreur HTTP '.$status,
        };

        return [
            'ok' => false,
            'restarted' => false,
            'message' => 'Échec de la sauvegarde ('.$reason.') : '.($detail !== '' ? $detail : 'aucun détail.'),
        ];
    }

    /**
     * Snapshot des profils en KeyValue : la génération lit max_tokens sans
     * appeler le middleware (estimation de progression du flux).
     *
     * @param array{profiles: array<string, mixed>} $config
     */
    public function storeSnapshot(array $config): void
    {
        $this->keyValues->setValue(KeyValueKey::ChatLlmProfiles, [
            'profiles' => $config['profiles'],
            'savedAt' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
        ]);
    }

    private function url(string $path): string
    {
        return rtrim($this->researchMiddlewareUrl, '/').$path;
    }
}
