<?php

namespace App\Exception;

/**
 * Erreur d'un appel au modèle enseignant OpenRouter.
 *
 * $reason est un code stable et sans donnée personnelle, recopié tel quel dans
 * le journal du run (`reason_code`). $stopRun indique qu'il faut arrêter le run
 * au lieu de continuer avec le tour suivant : quota épuisé, limitation de
 * débit, refus de politique de confidentialité, panne du fournisseur.
 */
final class DistillTeacherException extends \RuntimeException
{
    public const REASON_QUOTA_EXHAUSTED = 'free_daily_quota_exhausted';
    public const REASON_QUOTA_UNKNOWN = 'nominative_quota_unavailable';
    public const REASON_RATE_LIMITED = 'rate_limited_429';
    public const REASON_PAYMENT_REQUIRED = 'payment_required_402';
    public const REASON_FORBIDDEN = 'forbidden_403';
    public const REASON_NO_COMPLIANT_PROVIDER = 'privacy_policy_no_provider';
    public const REASON_PROVIDER_UNAVAILABLE = 'provider_unavailable';
    public const REASON_INFERENCE_ERROR = 'inference_error';
    public const REASON_UNKNOWN_AFTER_TIMEOUT = 'unknown_after_timeout';
    public const REASON_EMPTY_ANSWER = 'empty_answer';

    public function __construct(
        public readonly string $reason,
        public readonly bool $stopRun = false,
        public readonly ?int $retryAfterSeconds = null,
        string $message = 'Erreur du modèle enseignant.',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
