<?php

namespace App\Service\Chat;

/**
 * Signal d'annulation d'une génération en cours (bouton Stop).
 *
 * Le worker de génération arme la sonde au démarrage (lecture du statut du
 * message) et la désarme à la fin. Pendant ce temps, chaque lecture réseau du
 * middleware — y compris les appels non streamés de la planification, de
 * l'évaluation ou de la boucle d'outils, qui durent des dizaines de secondes —
 * interroge shouldAbort() entre deux morceaux de réponse : l'annulation est
 * donc prise en compte en moins d'une seconde, sans attendre la fin de l'appel
 * en cours ni l'émission suivante.
 *
 * La sonde est volontairement limitée à une interrogation par
 * CHECK_INTERVAL_SECONDS : une génération qui reçoit des dizaines de jetons par
 * seconde ne doit pas déclencher autant de lectures en base.
 *
 * Une génération à la fois par processus (le worker Messenger traite un message
 * à la fois, le middleware n'a qu'un emplacement llama.cpp) : un seul état est
 * conservé, et la première annulation détectée reste vraie jusqu'au désarmement.
 */
final class ChatGenerationCancellation
{
    /** Intervalle minimal entre deux interrogations de la sonde, en secondes. */
    private const CHECK_INTERVAL_SECONDS = 0.5;

    /**
     * Nombre de morceaux reçus déclenchant une interrogation même si l'intervalle
     * de temps n'est pas écoulé : garantit la détection sur un flux très rapide,
     * pour le même coût qu'une lecture en base toutes les seize émissions.
     */
    private const CHECK_EVERY_CHUNKS = 16;

    /** @var callable(): bool|null */
    private $probe = null;

    private float $lastCheckAt = 0.0;

    private bool $aborted = false;

    private int $chunksSinceCheck = 0;

    /**
     * Arme la sonde : elle sera interrogée au plus une fois par
     * CHECK_INTERVAL_SECONDS jusqu'au désarmement.
     *
     * @param callable(): bool|null $probe retourne vrai quand la génération doit s'arrêter
     */
    public function arm(?callable $probe): void
    {
        $this->probe = $probe;
        $this->lastCheckAt = 0.0;
        $this->aborted = false;
        $this->chunksSinceCheck = 0;
    }

    /**
     * Vrai entre arm() et disarm() : la génération en cours peut être annulée.
     */
    public function isArmed(): bool
    {
        return $this->probe !== null;
    }

    public function disarm(): void
    {
        $this->probe = null;
        $this->aborted = false;
        $this->chunksSinceCheck = 0;
    }

    /**
     * Vrai si la génération doit s'arrêter, en respectant l'intervalle minimal
     * entre deux interrogations : destinée aux boucles de lecture réseau, qui
     * reçoivent des dizaines de morceaux par seconde.
     */
    public function shouldAbort(): bool
    {
        if ($this->aborted) {
            return true;
        }
        if ($this->probe === null) {
            return false;
        }

        $now = microtime(true);
        if (++$this->chunksSinceCheck < self::CHECK_EVERY_CHUNKS
            && $now - $this->lastCheckAt < self::CHECK_INTERVAL_SECONDS) {
            return false;
        }
        $this->chunksSinceCheck = 0;

        return $this->probeNow();
    }

    /**
     * Vrai si la génération doit s'arrêter, sans lissage : destinée aux points
     * d'émission espacés (l'appelant décide de la fréquence, par exemple un
     * événement sur seize), où attendre l'intervalle minimal retarderait la
     * détection sur un flux très rapide.
     */
    public function probeNow(): bool
    {
        if ($this->aborted) {
            return true;
        }
        if ($this->probe === null) {
            return false;
        }

        $this->lastCheckAt = microtime(true);
        $this->aborted = ($this->probe)();

        return $this->aborted;
    }
}
