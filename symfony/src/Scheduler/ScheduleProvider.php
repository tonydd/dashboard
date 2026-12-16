<?php

namespace App\Scheduler;

use App\Scheduler\Message\FuelMessage;
use App\Scheduler\Message\NotificationSweepMessage;
use App\Scheduler\Message\ServerMetricsMessage;
use App\Scheduler\Message\SolarForecastAdviceMessage;
use App\Scheduler\Message\SolarForecastMessage;
use App\Scheduler\Message\SolarMessage;
use App\Scheduler\Message\ThermorMessage;
use App\Scheduler\Message\ThermorScheduleMessage;
use App\Scheduler\Message\TrainDeparturesMessage;
use App\Scheduler\Message\WaterQualityMessage;
use App\Scheduler\Message\WeatherSnapshotMessage;
use App\Scheduler\Message\AirQualityMessage;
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
            // Horaire décalé (minute 40) : les conversions ffmpeg peuvent durer
            // plusieurs minutes, ce balayage rattrape les fichiers orphelins et
            // les dépassements du budget d'espace média caméra.
            RecurringMessage::cron('40 * * * *', new CameraMediaSweepMessage()),
            // Repli quotidien : forecast.solar est limitée en appels gratuits et
            // n'est plus la prévision principale (voir SolarForecastAdviceService,
            // qui tire 15 minutes plus tard) — un seul appel par jour avant le
            // lever du soleil, les minutes pleines concentrant les requêtes.
            RecurringMessage::cron('30 4 * * *', new SolarForecastMessage()),
            // Prévision solaire journalière (base physique + LLM local) : avant
            // le lever du soleil toute l'année (premier lever ≈ 05:40 en juin à
            // cette latitude), après la bascule de journée et le repli forecast.solar.
            RecurringMessage::cron('45 4 * * *', new SolarForecastAdviceMessage()),
        );

        if ($this->solarCloudEnabled) {
            $schedule = $schedule->add(RecurringMessage::every(60, new SolarMessage()));
        }

        return $schedule;
    }
}
