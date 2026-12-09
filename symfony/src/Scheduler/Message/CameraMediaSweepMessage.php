<?php

namespace App\Scheduler\Message;

/**
 * Balayage horaire du volume média caméra : suppression des fichiers
 * orphelins, renseignement des tailles manquantes et rattrapage du budget
 * d'espace (les conversions ffmpeg en cours ne déclenchent pas d'éviction à
 * l'écoute, un dépassement temporaire est toléré).
 */
final class CameraMediaSweepMessage
{
}
