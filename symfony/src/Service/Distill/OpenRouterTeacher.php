<?php

namespace App\Service\Distill;

use App\Exception\DistillTeacherException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client du modèle enseignant OpenRouter pour la distillation nocturne.
 *
 * Politique de confidentialité stricte et fail-closed : la requête embarque
 * toujours l'objet `provider` qui interdit la collecte de données ; aucun
 * repli vers un modèle payant ; toute erreur bloquante arrête le run. Aucun
 * message d'exception ni entrée de log ne contient la clé API, le corps des
 * messages ou le corps des réponses : uniquement des codes stables, des
 * statuts HTTP et des en-têtes de limitation.
 */
final readonly class OpenRouterTeacher
{
    /** Timeout court et borné : une génération bloquée ne doit pas suspendre le run nocturne. */
    private const TIMEOUT_SECONDS = 120;

    /** Durée maximale absolue d'une requête (connexion + réponse). */
    private const MAX_DURATION_SECONDS = 180;

    public function __construct(
        private HttpClientInterface $httpClient,
        private DistillSettings $settings,
    ) {
    }

    /**
     * Interroge `GET /key` pour connaître le quota gratuit du jour. Lit
     * `data.free_model_daily_requests` (used / limit / remaining) sans codage
     * en dur des bornes : si le bloc est absent ou non numérique, renvoie un
     * état inconnu (l'appelant traite cela comme un arrêt sûr).
     *
     * @throws DistillTeacherException REASON_QUOTA_UNKNOWN (stopRun) si le transport échoue
     */
    public function fetchQuota(): QuotaState
    {
        $url = $this->settings->openRouterBaseUrl().'/key';
        try {
            $response = $this->client()->request('GET', $url, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->settings->openRouterApiKey(),
                ],
            ]);
            $status = $response->getStatusCode();
            if ($status !== 200) {
                // Statut seul dans le message : jamais le corps de la réponse.
                throw new DistillTeacherException(
                    DistillTeacherException::REASON_QUOTA_UNKNOWN,
                    true,
                    null,
                    'Requête de quota OpenRouter en échec (HTTP '.$status.').',
                );
            }
            $data = $response->toArray();
        } catch (DistillTeacherException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_QUOTA_UNKNOWN,
                true,
                null,
                'Quota OpenRouter injoignable.',
                $e,
            );
        } catch (ExceptionInterface $e) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_QUOTA_UNKNOWN,
                true,
                null,
                'Réponse de quota OpenRouter invalide.',
                $e,
            );
        }

        $block = $data['data']['free_model_daily_requests'] ?? null;
        if (!is_array($block)) {
            return new QuotaState();
        }

        return new QuotaState(
            $this->positiveOrNull($block['used'] ?? null),
            $this->positiveOrNull($block['limit'] ?? null),
            $this->positiveOrNull($block['remaining'] ?? null),
        );
    }

    /**
     * Demande une complétion au modèle enseignant, avec préflight de
     * configuration (aucune requête réseau si la configuration est incomplète)
     * et politique de confidentialité embarquée dans chaque requête.
     *
     * @param array<int, array{role: string, content: string}> $messages
     *
     * @throws DistillTeacherException selon la politique d'erreurs (codes stables)
     */
    public function complete(array $messages): TeacherResult
    {
        if (($errors = $this->settings->openRouterConfigurationErrors()) !== []) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER,
                true,
                null,
                'Configuration OpenRouter incomplète : '.implode(', ', $errors).'.',
            );
        }

        $lastFailure = null;
        foreach ($this->settings->openRouterModels() as $model) {
            try {
                return $this->send($model, $messages);
            } catch (DistillTeacherException $e) {
                // Seule une absence d'endpoint pour CE modèle justifie d'essayer
                // le suivant : un refus de paiement, une limitation de débit ou
                // un état ambigu arrêtent le run.
                if ($e->reason === DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER && !$e->stopRun) {
                    $lastFailure = $e;
                    continue;
                }
                throw $e;
            }
        }

        throw new DistillTeacherException(
            DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER,
            true,
            null,
            'Aucun modèle épinglé ne dispose d\'un endpoint conforme à la politique.',
            $lastFailure,
        );
    }

    /**
     * Appel d'un modèle précis ; lève NO_COMPLIANT_PROVIDER sans arrêt du run
     * quand l'endpoint n'existe pas pour ce modèle (HTTP 404 de routage).
     */
    private function send(string $requestedModel, array $messages): TeacherResult
    {
        $payload = [
            'model' => $requestedModel,
            'messages' => $messages,
            'max_tokens' => $this->settings->openRouterMaxOutputTokens(),
            'temperature' => $this->settings->openRouterTemperature(),
            'stream' => false,
            // Politique de confidentialité stricte, non négociable : aucune
            // collecte de données, ZDR, texte éligible à la distillation.
            // Politique effective, décidée en configuration et recopiée dans
            // l'export : jamais plus stricte que ce qui a été réellement envoyé.
            'provider' => $this->settings->providerPolicy(),
        ];

        $url = $this->settings->openRouterBaseUrl().'/chat/completions';
        $startedAt = microtime(true);
        try {
            $response = $this->client()->request('POST', $url, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->settings->openRouterApiKey(),
                    'Content-Type' => 'application/json',
                    'X-Title' => 'dashboard-minichat-distill',
                ],
                'json' => $payload,
            ]);
            $status = $response->getStatusCode();
            switch (true) {
                case $status === 429:
                    // On ne journalise que le code et l'en-tête de limitation.
                    $retryAfter = $this->retryAfterSeconds($response);
                    throw new DistillTeacherException(
                        DistillTeacherException::REASON_RATE_LIMITED,
                        true,
                        $retryAfter,
                        'Limitation de débit OpenRouter (HTTP 429, retry-after : '.($retryAfter === null ? 'inconnu' : $retryAfter.' s').').',
                    );
                case $status === 402:
                    throw new DistillTeacherException(
                        DistillTeacherException::REASON_PAYMENT_REQUIRED,
                        true,
                        null,
                        'OpenRouter exige un paiement (HTTP 402) : aucun repli payant autorisé.',
                    );
                case $status === 403:
                    throw new DistillTeacherException(
                        DistillTeacherException::REASON_FORBIDDEN,
                        true,
                        null,
                        'Accès refusé par OpenRouter (HTTP 403) : aucune baisse de politique.',
                    );
                case $status >= 500:
                    // Une seule tentative : pas de relance automatique.
                    throw new DistillTeacherException(
                        DistillTeacherException::REASON_PROVIDER_UNAVAILABLE,
                        true,
                        null,
                        'OpenRouter indisponible (HTTP '.$status.').',
                    );
                case $status === 404:
                    // Aucun endpoint pour ce modèle sous cette politique : ce
                    // n'est pas une panne, un modèle de secours peut répondre.
                    throw new DistillTeacherException(
                        DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER,
                        false,
                        null,
                        'Aucun endpoint conforme pour le modèle demandé (HTTP 404).',
                    );
                case $status !== 200:
                    throw new DistillTeacherException(
                        DistillTeacherException::REASON_UNKNOWN_AFTER_TIMEOUT,
                        true,
                        null,
                        'Réponse OpenRouter inattendue (HTTP '.$status.').',
                    );
            }
            $data = $response->toArray();
        } catch (DistillTeacherException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            // Échec de transport : état inconnu, on arrête le run (fail-closed),
            // sans relance automatique.
            throw new DistillTeacherException(
                DistillTeacherException::REASON_UNKNOWN_AFTER_TIMEOUT,
                true,
                null,
                'Requête OpenRouter interrompue (transport).',
                $e,
            );
        } catch (ExceptionInterface $e) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_UNKNOWN_AFTER_TIMEOUT,
                true,
                null,
                'Réponse OpenRouter illisible.',
                $e,
            );
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        // Un 200 peut quand même porter une erreur d'inférence (objet "error"
        // racine ou erreur dans choices[0]).
        $error = $this->extractError($data);
        if ($error !== null) {
            $stopRun = $this->errorMentionsPolicyOrUnavailableRoute($error);
            throw new DistillTeacherException(
                DistillTeacherException::REASON_INFERENCE_ERROR,
                $stopRun,
                null,
                'Erreur d\'inférence OpenRouter (arrêt du run : '.($stopRun ? 'oui' : 'non').').',
            );
        }

        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            // Réponse vide : problème ponctuel, le run peut continuer.
            throw new DistillTeacherException(
                DistillTeacherException::REASON_EMPTY_ANSWER,
                false,
                null,
                'Le modèle enseignant a renvoyé un contenu vide.',
            );
        }

        $provider = $data['provider'] ?? null;
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];

        return new TeacherResult(
            $content,
            is_string($provider) && $provider !== '' ? $provider : null,
            $requestedModel,
            is_string($data['model'] ?? null) ? $data['model'] : null,
            $this->resolveRequestId($data, $response),
            $latencyMs,
            $this->positiveOrNull($usage['prompt_tokens'] ?? null),
            $this->positiveOrNull($usage['completion_tokens'] ?? null),
        );
    }

    /**
     * Client HTTP configuré avec les timeouts bornés (timeout court et durée
     * maximale absolue), à partir du client injecté.
     */
    private function client(): HttpClientInterface
    {
        return $this->httpClient->withOptions([
            'timeout' => self::TIMEOUT_SECONDS,
            'max_duration' => self::MAX_DURATION_SECONDS,
        ]);
    }

    /** Convertit une valeur de compteur en entier positif, sinon null. */
    private function positiveOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Extrait Retry-After (entier en secondes) des en-têtes de la réponse,
     * ou null si l'en-tête est absent ou non numérique.
     */
    private function retryAfterSeconds($response): ?int
    {
        try {
            $headers = $response->getHeaders(false);
        } catch (\Throwable) {
            return null;
        }
        foreach ($headers as $name => $values) {
            if (strtolower((string) $name) === 'retry-after') {
                $value = reset($values);
                if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
                    return (int) trim($value);
                }

                return null;
            }
        }

        return null;
    }

    /**
     * Cherche une erreur embarquée dans une réponse 200 : objet "error" racine
     * ou "error" dans choices[0]. Renvoie le tableau d'erreur, ou null.
     *
     * @return array<string, mixed>|null
     */
    private function extractError(array $data): ?array
    {
        $candidates = [
            $data['error'] ?? null,
            $data['choices'][0]['error'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            if (is_array($candidate) && $candidate !== []) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Décide de l'arrêt du run pour une erreur d'inférence : arrêt si le
     * message évoque une politique de contenu/confidentialité ou une route
     * indisponible. Analyse locale du message d'erreur du fournisseur
     * (jamais journalisé tel quel).
     *
     * @param array<string, mixed> $error
     */
    private function errorMentionsPolicyOrUnavailableRoute(array $error): bool
    {
        $message = '';
        foreach (['message', 'code', 'metadata'] as $key) {
            $value = $error[$key] ?? null;
            if (is_string($value)) {
                $message .= ' '.$value;
            }
        }
        $message = strtolower($message);

        foreach (['policy', 'moderation', 'modér', 'forbidden content', 'violat', 'no allowed providers', 'no provider', 'route', 'unavailable'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Identifiant de traçabilité : en-tête X-Request-Id s'il est présent,
     * sinon l'identifiant OpenAI du corps de la réponse.
     */
    private function resolveRequestId(array $data, $response): ?string
    {
        try {
            $headers = $response->getHeaders(false);
        } catch (\Throwable) {
            $headers = [];
        }
        foreach ($headers as $name => $values) {
            if (strtolower((string) $name) === 'x-request-id') {
                $value = reset($values);
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }

        return is_string($data['id'] ?? null) ? $data['id'] : null;
    }
}
