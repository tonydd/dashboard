<?php

namespace App\Scheduler\Message;

/**
 * Déclencheur quotidien de la consolidation du profil mémorisé : le scheduler
 * l'émet à 04:30 Europe/Paris (fenêtre 04:00-05:00, après le run lfm3-distill
 * 02:00-04:00 qui occupe le même middleware), et le handler dispatche le
 * travail réel sur le transport async pour ne pas bloquer les crons de la
 * minute.
 */
final class ChatDailyProfileMessage
{
}
