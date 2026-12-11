<?php

namespace App\Service\Distill;

/**
 * Réglages du pipeline de distillation nocturne (Minichat local vs modèle
 * enseignant OpenRouter).
 *
 * Tous les paramètres viennent de l'environnement, avec des valeurs par défaut
 * sûres : l'exécution réelle est désactivée par défaut, et le mode simulation
 * (`dry-run`) est actif tant que l'exploitant ne l'a pas explicitement levé.
 * Aucun secret n'est stocké ici : la clé OpenRouter est lue à l'exécution.
 */
final readonly class DistillSettings
{
    /**
     * @param array<int, string> $sensitiveKeywords vocabulaire des sujets exclus d'office (santé, juridique, intime, bancaire)
     * @param array<int, string> $allowedRoles       rôles transmis aux modèles (le reste est écarté)
     */
    public function __construct(
        private array $config,
    ) {
    }

    public function enabled(): bool
    {
        return filter_var($this->config['enabled'] ?? false, FILTER_VALIDATE_BOOL);
    }

    public function timezone(): string
    {
        return (string) ($this->config['timezone'] ?? 'Europe/Paris');
    }

    /** Heure locale de fin de fenêtre (format HH:MM) : le run s'arrête proprement à cette échéance. */
    public function deadline(): string
    {
        return (string) ($this->config['deadline'] ?? '04:00');
    }

    public function maxTurnsPerRun(): int
    {
        return max(1, (int) ($this->config['max_turns_per_run'] ?? 50));
    }

    public function maxDaysPerRun(): int
    {
        return max(1, (int) ($this->config['max_days_per_run'] ?? 1));
    }

    public function contextMaxTokens(): int
    {
        return max(1024, (int) ($this->config['context_max_tokens'] ?? 8192));
    }

    public function contextSafetyMarginTokens(): int
    {
        return max(0, (int) ($this->config['context_safety_margin_tokens'] ?? 1024));
    }

    /** Modèle local rejoué (libellé de traçabilité uniquement) et profil middleware utilisé. */
    public function localModelLabel(): string
    {
        return (string) ($this->config['local_model_label'] ?? 'LiquidAI/LFM3-1.7B-GGUF:Q4_K_M');
    }

    public function replayLevel(): string
    {
        return (string) ($this->config['replay_level'] ?? 'standard');
    }

    public function openRouterBaseUrl(): string
    {
        return rtrim((string) ($this->config['openrouter_base_url'] ?? 'https://openrouter.ai/api/v1'), '/');
    }

    public function openRouterApiKey(): string
    {
        return (string) ($this->config['openrouter_api_key'] ?? '');
    }

    public function openRouterModel(): string
    {
        return (string) ($this->config['openrouter_model'] ?? '');
    }

    /**
     * Modèles épinglés, dans l'ordre d'essai : le principal puis les secours.
     * Tous doivent être des variantes gratuites distillables ; la bascule ne
     * s'applique qu'à une absence d'endpoint, jamais à un refus de paiement ou
     * à une limitation de débit.
     *
     * @return array<int, string>
     */
    public function openRouterModels(): array
    {
        $fallbacks = $this->config['openrouter_fallback_models'] ?? [];
        if (is_string($fallbacks)) {
            $fallbacks = explode(',', $fallbacks);
        }
        $models = array_merge([$this->openRouterModel()], is_array($fallbacks) ? $fallbacks : []);
        $unique = [];
        foreach ($models as $model) {
            $model = is_string($model) ? trim($model) : '';
            if ($model !== '' && !in_array($model, $unique, true)) {
                $unique[] = $model;
            }
        }

        return $unique;
    }

    public function openRouterMaxOutputTokens(): int
    {
        return max(1, (int) ($this->config['openrouter_max_output_tokens'] ?? 2048));
    }

    /**
     * Politique de fournisseur réellement envoyée à OpenRouter.
     *
     * Les valeurs par défaut sont les plus strictes (aucune collecte, ZDR). Les
     * relâcher est une décision d'exploitant, explicite en configuration, qui
     * est enregistrée dans chaque enregistrement exporté : le jeu de données ne
     * prétend jamais avoir été produit sous une politique plus stricte.
     *
     * @return array{data_collection: string, zdr: bool, enforce_distillable_text: bool}
     */
    public function providerPolicy(): array
    {
        $deny = filter_var($this->config['provider_data_collection_deny'] ?? true, FILTER_VALIDATE_BOOL);

        return [
            'data_collection' => $deny ? 'deny' : 'allow',
            'zdr' => filter_var($this->config['provider_zdr'] ?? true, FILTER_VALIDATE_BOOL),
            // Le filtrage de distillabilité n'est pas une option de
            // confidentialité : sans lui, l'export n'aurait pas de base légale.
            'enforce_distillable_text' => filter_var($this->config['enforce_distillable_text'] ?? true, FILTER_VALIDATE_BOOL),
        ];
    }

    public function openRouterTemperature(): float
    {
        return (float) ($this->config['openrouter_temperature'] ?? 0.2);
    }

    /** Intervalle minimal entre deux appels externes (plafond de débit du palier gratuit). */
    public function requestIntervalMs(): int
    {
        return max(0, (int) ($this->config['request_interval_ms'] ?? 5000));
    }

    public function quotaRecheckEvery(): int
    {
        return max(1, (int) ($this->config['quota_recheck_every'] ?? 5));
    }

    /**
     * Mode « fill » : tâches 100 % synthétiques pour exploiter le quota
     * quotidien restant. Désactivé par défaut (fail-closed) : l'exécution
     * réelle exige DISTILL_FILL_ENABLED=true, en plus de --live.
     */
    public function fillEnabled(): bool
    {
        return filter_var($this->config['fill_enabled'] ?? false, FILTER_VALIDATE_BOOL);
    }

    /**
     * Marge sur le quota affiché par GET /key, dont le compteur est différé
     * de 6 à 10 minutes. 0 = consommer tout le quota dû : le 429
     * d'épuisement est alors le vrai plafond (arrêt fail-closed, appel rejeté
     * non comptabilisé). Prod fixe 0 via DISTILL_FILL_QUOTA_MARGIN.
     */
    public function fillQuotaMargin(): int
    {
        return max(0, (int) ($this->config['fill_quota_margin'] ?? 5));
    }

    /** Plafond d'appels synthétiques par jour UTC (le palier gratuit est 50). */
    public function fillMaxPerDay(): int
    {
        return max(1, (int) ($this->config['fill_max_per_day'] ?? 50));
    }

    /** Plafond de jetons du brouillon de contexte produit par le teacher. */
    public function contextDraftMaxTokens(): int
    {
        return max(1024, (int) ($this->config['context_draft_max_tokens'] ?? 6000));
    }

    public function outputDir(): string
    {
        return (string) ($this->config['output_dir'] ?? 'var/distill/output');
    }

    public function stateDir(): string
    {
        return (string) ($this->config['state_dir'] ?? 'var/distill/state');
    }

    /**
     * Configuration minimale attendue pour un appel externe réel : clé, modèle
     * épinglé et suffixe `:free`. Une configuration incomplète fait échouer le
     * run en mode fail-closed plutôt que de basculer sur un modèle payant.
     */
    public function openRouterConfigurationErrors(): array
    {
        $errors = [];
        if ($this->openRouterApiKey() === '') {
            $errors[] = 'openrouter_api_key_missing';
        }
        $models = $this->openRouterModels();
        if ($models === []) {
            $errors[] = 'openrouter_model_missing';
        }
        foreach ($models as $model) {
            if (!str_ends_with($model, ':free')) {
                $errors[] = 'openrouter_model_not_free_variant';
                break;
            }
        }

        return $errors;
    }

    /** @return array<int, string> */
    public function sensitiveKeywords(): array
    {
        return array_values(array_filter(array_map(
            static fn ($keyword) => is_string($keyword) ? trim($keyword) : '',
            $this->config['sensitive_keywords'] ?? [],
        ), static fn (string $keyword) => $keyword !== ''));
    }

    /** @return array<int, string> */
    public function allowedRoles(): array
    {
        return $this->config['allowed_roles'] ?? ['system', 'user', 'assistant'];
    }
}
