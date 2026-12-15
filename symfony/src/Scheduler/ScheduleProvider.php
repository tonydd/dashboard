<?php

namespace App\Scheduler;

use App\Scheduler\Message\FuelMessage;
use App\Scheduler\Message\NotificationSweepMessage;
use App\Scheduler\Message\ServerMetricsMessage;
use App\Scheduler\Message\SolarForecastMessage;
use App\Scheduler\Message\SolarMessage;
use App\Scheduler\Message\ThermorMessage;
use App\Scheduler\Message\ThermorScheduleMessage;
use App\Scheduler\Message\TrainDeparturesMessage;
use App\Scheduler\Message\WaterQualityMessage;
use App\Scheduler\Message\WeatherSnapshotMessage;
use App\Scheduler\Message\AirQualityMessage;
use App\Scheduler\Message\ChatConfigSyncMessage;
use App\Scheduler\Message\ChatDailyProfileMessage;
use App\Scheduler\Message\ChatMemorySweepMessage;
use App\Scheduler\Message\ChatStaleGenerationSweepMessage;
use App\Scheduler\Message\CameraMediaSweepMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule]
class ScheduleProvider implements ScheduleProviderInterface
{
    public function __construct(private readonly bool $solarCloudEnabled)
    {
    }

    public function getSchedule(): Schedule
    {
        $schedule = (new Schedule())->add(
            // Cron triggers are wall-clock anchored; periodical triggers whose
            // interval matches or exceeds the worker --time-limit=3600 never
            // fire reliably across worker restarts (fuel silently stopped for
            // days in production because of this).
            RecurringMessage::cron('5 * * * *', new FuelMessage()),
            RecurringMessage::cron('* * * * *', new NotificationSweepMessage()),
            RecurringMessage::cron('*/15 * * * *', new WeatherSnapshotMessage()),
            // Le chauffe-eau ne publie ses mesures que toutes les ~10-15 min : un
            // relevé par minute épuisait le quota Overkiz et faisait verrouiller
            // le compte (constaté en prod le 2026-12-13, plus aucune bascule
            // heures creuses appliquée pendant deux jours).
            RecurringMessage::cron('*/15 * * * *', new ThermorMessage()),
            RecurringMessage::every(60, new ThermorScheduleMessage()),
            RecurringMessage::every(300, new ServerMetricsMessage()),
            RecurringMessage::every(120, new TrainDeparturesMessage()),
            RecurringMessage::cron('0 */12 * * *', new WaterQualityMessage()),
            RecurringMessage::cron('0 */6 * * *', new AirQualityMessage()),
            RecurringMessage::cron('* * * * *', new ChatMemorySweepMessage()),
            // Consolidation nocturne du profil mémorisé (04:30 Europe/Paris, fenêtre
            // 04:00-05:00 demandée) : après le run lfm3-distill 02:00-04:00 qui
            // occupe le même middleware local, et à une heure où les crons de la
            // minute n'ont rien à faire. Le fuseau est explicite : les conteneurs
            // tournent en UTC, un cron nu dériverait d'une heure au changement
            // d'heure.
            RecurringMessage::cron('30 4 * * *', new ChatDailyProfileMessage(), new \DateTimeZone('Europe/Paris')),
            RecurringMessage::cron('* * * * *', new ChatStaleGenerationSweepMessage()),
            // Resynchronisation de la configuration du middleware LLM (détection
            // de dérive vers les logs) : un simple GET /admin/config aux minutes
            // 7/22/37/52 (quart d'heure décalé, pour éviter la minute pleine
            // chargée). Attention : « */15 » dans le champ HEURES signifierait
            // toutes les 15 heures — d'où l'énumération explicite des minutes.
            RecurringMessage::cron('7,22,37,52 * * * *', new ChatConfigSyncMessage()),
            // Horaire décalé (minute 40) : les conversions ffmpeg peuvent durer
            // plusieurs minutes, ce balayage rattrape les fichiers orphelins et
            // les dépassements du budget d'espace média caméra.
            RecurringMessage::cron('40 * * * *', new CameraMediaSweepMessage()),
            // Horaire décalé (minute 25) : l'API forecast.solar est limitée en
            // appels gratuits, et les minutes pleines concentrent les requêtes.
            RecurringMessage::cron('25 * * * *', new SolarForecastMessage()),
        );

        if ($this->solarCloudEnabled) {
            $schedule = $schedule->add(RecurringMessage::every(60, new SolarMessage()));
        }

        return $schedule;
    }
}
