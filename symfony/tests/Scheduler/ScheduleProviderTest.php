<?php

namespace App\Tests\Scheduler;

use App\Scheduler\ScheduleProvider;
use Cron\CronExpression;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

/**
 * Garde-fou du schedule : le worker `messenger:consume scheduler_default`
 * construit les triggers au démarrage — une expression cron invalide y fait
 * planter le conteneur en boucle (panne prod du 2026-12-15 : six champs au
 * lieu de cinq, « 6 is not a valid position »). Le lint container et les
 * tests unitaires des services ne voient pas ces expressions : ce test les
 * valide toutes à la place.
 */
final class ScheduleProviderTest extends TestCase
{
    public function testToutesLesExpressionsCronDuScheduleSontValides(): void
    {
        $schedule = (new ScheduleProvider(true))->getSchedule();

        $checked = 0;
        foreach ($schedule->getRecurringMessages() as $recurring) {
            $trigger = $recurring->getTrigger();
            if (!$trigger instanceof CronExpressionTrigger) {
                continue; // RecurringMessage::every() : pas d'expression cron.
            }
            $expression = (string) $trigger;
            self::assertTrue(
                CronExpression::isValidExpression($expression),
                'Expression cron invalide dans le schedule : « '.$expression.' » — le worker scheduler ne démarrerait pas.',
            );
            ++$checked;
        }

        self::assertGreaterThan(5, $checked, 'Trop peu de messages planifiés vérifiés : le schedule s\'est-il vidé ?');
    }
}