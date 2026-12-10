<?php

namespace App\Tests\Service\Distill;

use App\Exception\DistillTeacherException;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\OpenRouterTeacher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Tests du client du modèle enseignant OpenRouter : payload, politique de
 * confidentialité, quota, mapping des erreurs HTTP et garde-fous fail-closed.
 */
final class OpenRouterTeacherTest extends TestCase
{
    /** Configuration nominale de test (clé factice, modèle gratuit épinglé). */
    private function settings(array $overrides = []): DistillSettings
    {
        return new DistillSettings(array_merge([
            'openrouter_base_url' => 'https://openrouter.test/api/v1',
            'openrouter_api_key' => 'sk-test-secret-key',
            'openrouter_model' => 'meta-llama/test:free',
        ], $overrides));
    }

    /**
     * Lit un en-tête dans les options de requête, insensible à la casse du nom.
     *
     * @param array<string, mixed> $options
     */
    private static function header(array $options, string $name): ?string
    {
        foreach (($options['headers'] ?? []) as $key => $values) {
            if (is_int($key)) {
                // Symfony normalise les en-têtes en liste de lignes « nom: valeur ».
                foreach (is_array($values) ? $values : [$values] as $line) {
                    if (!is_string($line) || !str_contains($line, ':')) {
                        continue;
                    }
                    [$headerName, $headerValue] = explode(':', $line, 2);
                    if (strcasecmp(trim($headerName), $name) === 0) {
                        return trim($headerValue);
                    }
                }
                continue;
            }
            if (strcasecmp((string) $key, $name) === 0) {
                $value = is_array($values) ? reset($values) : $values;

                return is_string($value) ? $value : null;
            }
        }

        return null;
    }

    /** Réponse nominale 200 d'OpenRouter. */
    private function completionBody(array $overrides = []): string
    {
        return json_encode(array_merge([
            'id' => 'gen-123',
            'model' => 'meta-llama/test:free@other',
            'provider' => 'DeepInfra',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Réponse du modèle enseignant.'],
            ]],
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 45],
        ], $overrides));
    }

    public function testCompleteSendsFullPayloadWithPrivacyPolicyAndParsesResult(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('https://openrouter.test/api/v1/chat/completions', $url);
                $body = json_decode((string) $options['body'], true);
                self::assertSame('meta-llama/test:free', $body['model']);
                self::assertSame('dashboard-minichat-distill', $body['messages'][0]['content'] ?? null);
                self::assertSame(2048, $body['max_tokens']);
                self::assertSame(0.2, $body['temperature']);
                self::assertFalse($body['stream']);
                // Les trois clés de la politique de confidentialité sont toujours présentes.
                self::assertSame('deny', $body['provider']['data_collection']);
                self::assertTrue($body['provider']['zdr']);
                self::assertTrue($body['provider']['enforce_distillable_text']);
                // En-têtes : lecture insensible à la casse (Symfony normalise les noms).
                self::assertSame('Bearer sk-test-secret-key', self::header($options, 'Authorization'));
                self::assertSame('dashboard-minichat-distill', self::header($options, 'X-Title'));
                self::assertSame(120.0, (float) $options['timeout']);
                self::assertSame(180.0, (float) $options['max_duration']);

                return new MockResponse($this->completionBody(), ['response_headers' => ['X-Request-Id' => 'req-abc']]);
            }),
            $this->settings(),
        );

        $result = $client->complete([['role' => 'user', 'content' => 'dashboard-minichat-distill']]);
        self::assertSame('Réponse du modèle enseignant.', $result->content);
        self::assertSame('DeepInfra', $result->provider);
        self::assertSame('meta-llama/test:free', $result->requestedModel);
        self::assertSame('meta-llama/test:free@other', $result->actualModel);
        self::assertSame('req-abc', $result->requestId);
        self::assertSame(120, $result->promptTokens);
        self::assertSame(45, $result->completionTokens);
        self::assertGreaterThanOrEqual(0, $result->latencyMs);
    }

    public function testCompleteExceptionMessagesNeverContainApiKeyOrMessages(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{"error":"boom"}', ['http_code' => 500])),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'donnée-secrete-xyz']]);
            self::fail('Un 500 doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertStringNotContainsString('sk-test-secret-key', $e->getMessage());
            self::assertStringNotContainsString('donnée-secrete-xyz', $e->getMessage());
            self::assertStringNotContainsString('boom', $e->getMessage());
        }
    }

    public function testFetchQuotaParsesFreeModelDailyRequests(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
                self::assertSame('GET', $method);
                self::assertSame('https://openrouter.test/api/v1/key', $url);
                self::assertSame('Bearer sk-test-secret-key', self::header($options, 'Authorization'));

                return new MockResponse(json_encode([
                    'data' => ['free_model_daily_requests' => ['used' => 12, 'limit' => 1000, 'remaining' => 988]],
                ]));
            }),
            $this->settings(),
        );

        $quota = $client->fetchQuota();
        self::assertSame(12, $quota->used);
        self::assertSame(1000, $quota->limit);
        self::assertSame(988, $quota->remaining);
        self::assertTrue($quota->isKnown());
    }

    public function testFetchQuotaMissingBlockReturnsUnknownState(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode(['data' => ['usage' => 42]]))),
            $this->settings(),
        );

        $quota = $client->fetchQuota();
        self::assertNull($quota->used);
        self::assertNull($quota->limit);
        self::assertNull($quota->remaining);
        self::assertFalse($quota->isKnown());
    }

    public function testFetchQuotaNonNumericValuesReturnUnknownState(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'data' => ['free_model_daily_requests' => ['used' => 'beaucoup', 'limit' => null, 'remaining' => -3]],
            ]))),
            $this->settings(),
        );

        $quota = $client->fetchQuota();
        self::assertNull($quota->used);
        self::assertNull($quota->limit);
        self::assertNull($quota->remaining);
    }

    public function testComplete429MapsToRateLimitedWithRetryAfter(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{"error":"rate limited"}', [
                'http_code' => 429,
                'response_headers' => ['Retry-After' => '37'],
            ])),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Un 429 doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_RATE_LIMITED, $e->reason);
            self::assertTrue($e->stopRun);
            self::assertSame(37, $e->retryAfterSeconds);
            self::assertStringNotContainsString('rate limited', $e->getMessage());
        }
    }

    public function testComplete429WithoutRetryAfterHeaderYieldsNull(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 429])),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Un 429 doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_RATE_LIMITED, $e->reason);
            self::assertNull($e->retryAfterSeconds);
        }
    }

    public function testComplete402MapsToPaymentRequiredAndStopsRun(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 402])),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Un 402 doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_PAYMENT_REQUIRED, $e->reason);
            self::assertTrue($e->stopRun);
        }
    }

    public function testComplete403MapsToForbiddenAndStopsRun(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 403])),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Un 403 doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_FORBIDDEN, $e->reason);
            self::assertTrue($e->stopRun);
        }
    }

    public function testComplete500MapsToProviderUnavailableInSingleAttempt(): void
    {
        $requests = 0;
        $client = new OpenRouterTeacher(
            new MockHttpClient(static function () use (&$requests): MockResponse {
                ++$requests;

                return new MockResponse('{}', ['http_code' => 503]);
            }),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Un 5xx doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_PROVIDER_UNAVAILABLE, $e->reason);
            self::assertTrue($e->stopRun);
            self::assertSame(1, $requests, 'Une seule tentative, pas de relance automatique.');
        }
    }

    public function testComplete200WithRootErrorMentioningPolicyStopsRun(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'error' => ['message' => 'Flagged for policy violation by moderation.'],
            ]))),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Une erreur d\'inférence doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_INFERENCE_ERROR, $e->reason);
            self::assertTrue($e->stopRun);
        }
    }

    public function testComplete200WithNestedChoicesErrorDoesNotStopRun(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'choices' => [['error' => ['message' => 'Temporary sampling failure']]],
            ]))),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Une erreur d\'inférence doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_INFERENCE_ERROR, $e->reason);
            self::assertFalse($e->stopRun);
        }
    }

    public function testComplete200WithEmptyContentMapsToEmptyAnswerWithoutStoppingRun(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(fn (): MockResponse => new MockResponse($this->completionBody([
                'choices' => [['message' => ['role' => 'assistant', 'content' => '   ']]],
            ]))),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Un contenu vide doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_EMPTY_ANSWER, $e->reason);
            self::assertFalse($e->stopRun);
        }
    }

    public function testComplete200UsesBodyIdWhenRequestIdHeaderMissing(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(fn (): MockResponse => new MockResponse($this->completionBody())),
            $this->settings(),
        );

        $result = $client->complete([['role' => 'user', 'content' => 'x']]);
        self::assertSame('gen-123', $result->requestId);
        self::assertSame('DeepInfra', $result->provider);
    }

    public function testIncompleteConfigurationRaisesWithoutNetworkCall(): void
    {
        foreach ([
            ['openrouter_api_key' => ''],
            ['openrouter_model' => 'meta-llama/test'],
        ] as $override) {
            $requests = 0;
            $client = new OpenRouterTeacher(
                new MockHttpClient(static function () use (&$requests): MockResponse {
                    ++$requests;

                    return new MockResponse('{}');
                }),
                $this->settings($override),
            );
            try {
                $client->complete([['role' => 'user', 'content' => 'x']]);
                self::fail('Une configuration incomplète doit lever DistillTeacherException.');
            } catch (DistillTeacherException $e) {
                self::assertSame(DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER, $e->reason);
                self::assertTrue($e->stopRun);
                self::assertSame(0, $requests, 'Aucune requête réseau ne doit être émise.');
            }
        }
    }

    public function testTransportExceptionMapsToUnknownAfterTimeoutAndStopsRun(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static function (): MockResponse {
                throw new class extends \Exception implements TransportExceptionInterface {
                };
            }),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Une exception de transport doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_UNKNOWN_AFTER_TIMEOUT, $e->reason);
            self::assertTrue($e->stopRun);
        }
    }

    public function testQuotaTransportExceptionMapsToQuotaUnknownAndStopsRun(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static function (): MockResponse {
                throw new class extends \Exception implements TransportExceptionInterface {
                };
            }),
            $this->settings(),
        );
        try {
            $client->fetchQuota();
            self::fail('Un échec réseau sur le quota doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_QUOTA_UNKNOWN, $e->reason);
            self::assertTrue($e->stopRun);
        }
    }

    public function testCompletePayloadNeverLeaksApiKeyIntoExceptionOnInferenceError(): void
    {
        $client = new OpenRouterTeacher(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
                'error' => ['message' => 'sk-test-secret-key leak attempt', 'code' => 'leak'],
            ]))),
            $this->settings(),
        );
        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Une erreur d\'inférence doit lever DistillTeacherException.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_INFERENCE_ERROR, $e->reason);
            self::assertStringNotContainsString('sk-test-secret-key', $e->getMessage());
        }
    }

    public function testFallbackModelIsUsedWhenTheFirstHasNoCompliantEndpoint(): void
    {
        $requests = [];
        $client = new OpenRouterTeacher(
            new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
                $body = json_decode((string) $options['body'], true);
                $requests[] = $body['model'];

                return count($requests) === 1
                    ? new MockResponse('{"error":{"message":"No endpoints found with models that allow text distillation.","code":404}}', ['http_code' => 404])
                    : new MockResponse($this->completionBody());
            }),
            $this->settings(['openrouter_fallback_models' => 'vendor/secours:free']),
        );

        $result = $client->complete([['role' => 'user', 'content' => 'x']]);

        self::assertSame(['meta-llama/test:free', 'vendor/secours:free'], $requests, 'Le modèle principal est essayé en premier.');
        self::assertSame('vendor/secours:free', $result->requestedModel);
        self::assertSame('meta-llama/test:free@other', $result->actualModel);
    }

    public function testAllModelsWithoutCompliantEndpointStopTheRun(): void
    {
        $requests = 0;
        $client = new OpenRouterTeacher(
            new MockHttpClient(function () use (&$requests) {
                ++$requests;

                return new MockResponse('{"error":{"message":"No endpoints found matching your data policy"}}', ['http_code' => 404]);
            }),
            $this->settings(['openrouter_fallback_models' => 'vendor/b:free,vendor/c:free']),
        );

        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Sans endpoint conforme, l\'appel doit échouer.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER, $e->reason);
            self::assertTrue($e->stopRun);
            self::assertSame(3, $requests, 'Les trois modèles épinglés sont essayés une fois.');
        }
    }

    public function testRateLimitOnTheFirstModelDoesNotFallBack(): void
    {
        $requests = 0;
        $client = new OpenRouterTeacher(
            new MockHttpClient(function () use (&$requests) {
                ++$requests;

                return new MockResponse('{}', ['http_code' => 429]);
            }),
            $this->settings(['openrouter_fallback_models' => 'vendor/secours:free']),
        );

        try {
            $client->complete([['role' => 'user', 'content' => 'x']]);
            self::fail('Un 429 doit arrêter le run.');
        } catch (DistillTeacherException $e) {
            self::assertSame(DistillTeacherException::REASON_RATE_LIMITED, $e->reason);
            self::assertTrue($e->stopRun);
            self::assertSame(1, $requests, 'Aucune bascule sur limitation de débit.');
        }
    }

    public function testSettingsRejectANonFreeFallbackModel(): void
    {
        $settings = $this->settings(['openrouter_fallback_models' => 'vendor/payant']);

        self::assertContains('openrouter_model_not_free_variant', $settings->openRouterConfigurationErrors());
        self::assertSame(['meta-llama/test:free', 'vendor/payant'], $settings->openRouterModels());
    }
}
