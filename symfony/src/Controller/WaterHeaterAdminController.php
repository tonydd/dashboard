<?php

namespace App\Controller;

use App\Enum\KeyValueKey;
use App\Exception\OverkizApiException;
use App\Exception\ThermorRateLimitedException;
use App\Repository\KeyValueRepository;
use App\Repository\WaterHeaterStatRepository;
use App\Service\ThermorScheduleService;
use App\Service\ThermorService;
use App\Service\WaterHeaterLevel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Dedicated admin screen for the water heater: current reading, absence-mode
 * control, off-peak schedule and recent history. Commands run server-side
 * through ThermorService, so the page never handles the machine API token.
 */
final class WaterHeaterAdminController extends AbstractController
{
    private const HISTORY_LIMIT = 24;

    /** Canonical week order: the stored schedule keeps its days sorted alphabetically. */
    private const DAY_LABELS = [
        'monday' => 'Lundi',
        'tuesday' => 'Mardi',
        'wednesday' => 'Mercredi',
        'thursday' => 'Jeudi',
        'friday' => 'Vendredi',
        'saturday' => 'Samedi',
        'sunday' => 'Dimanche',
    ];

    public function __construct(
        private readonly KeyValueRepository $keyValues,
        private readonly WaterHeaterStatRepository $stats,
        private readonly ThermorScheduleService $schedule,
        private readonly ThermorService $thermor,
    ) {
    }

    #[Route('/ornithorynque/chauffe-eau', name: 'admin_water_heater', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        return $this->render('dashboard/water_heater.html.twig', [
            'reading' => $this->currentReading(),
            'history' => $this->stats->findRecent(self::HISTORY_LIMIT),
            'scheduleDays' => $this->scheduleDays(),
            'budget' => $this->apiBudget(),
            'isOffPeak' => $this->schedule->isOffPeakAt(),
            'nextHeatingSlot' => $this->schedule->nextOffPeakLabel(),
            'message' => (string) $request->query->get('message', ''),
            'error' => (string) $request->query->get('error', ''),
        ]);
    }

    #[Route('/ornithorynque/chauffe-eau/absence', name: 'admin_water_heater_absence', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_water_heater', tokenKey: '_csrf_token')]
    public function toggleAbsence(Request $request): Response
    {
        $enabled = $request->request->getBoolean('enabled');

        try {
            $this->thermor->setAbsenceMode($enabled);
        } catch (ThermorRateLimitedException $e) {
            return $this->flash('error', sprintf(
                'Budget d’appels Overkiz épuisé : réessayez dans %d s.',
                max(1, $e->retryAfterSeconds),
            ));
        } catch (OverkizApiException|\RuntimeException $e) {
            return $this->flash('error', 'Commande refusée : ' . $e->getMessage());
        }

        return $this->flash('message', $enabled
            ? 'Mode absence activé : la chauffe est coupée hors heures creuses.'
            : 'Mode absence désactivé : la chauffe suit de nouveau son programme.');
    }

    private function flash(string $type, string $message): Response
    {
        return $this->redirectToRoute('admin_water_heater', [$type => $message]);
    }

    /**
     * Last reading pushed by the collector, normalized for the template.
     *
     * @return array{
     *     available: bool,
     *     heating: bool,
     *     absence: bool,
     *     waterTemperature: ?float,
     *     targetTemperature: ?float,
     *     bottomTemperature: ?float,
     *     heatPercent: ?int,
     *     v40Liters: ?int,
     *     consumptionKwh: ?float,
     *     readAt: ?\DateTimeImmutable,
     *     readAgeSeconds: ?int,
     * }
     */
    private function currentReading(): array
    {
        $data = $this->keyValues->getValue(KeyValueKey::Thermor);
        if (!is_array($data) || !array_key_exists('available40Degrees', $data)) {
            return [
                'available' => false,
                'heating' => false,
                'absence' => false,
                'waterTemperature' => null,
                'targetTemperature' => null,
                'bottomTemperature' => null,
                'heatPercent' => null,
                'v40Liters' => null,
                'consumptionKwh' => null,
                'readAt' => null,
                'readAgeSeconds' => null,
            ];
        }

        $readAt = $this->parseDate($data['ts'] ?? null);
        $v40Liters = is_numeric($data['available40Degrees'] ?? null) ? (int) $data['available40Degrees'] : null;
        $waterTemperature = is_numeric($data['waterTemperature'] ?? null) ? (float) $data['waterTemperature'] : null;
        $targetTemperature = is_numeric($data['targetTemperature'] ?? null) ? (float) $data['targetTemperature'] : null;
        $bottomTemperature = is_numeric($data['bottomTemperature'] ?? null) ? (float) $data['bottomTemperature'] : null;
        $heatPercent = is_numeric($data['heatPercent'] ?? null)
            ? (int) $data['heatPercent']
            : WaterHeaterLevel::heatPercent($waterTemperature, $targetTemperature);

        return [
            'available' => true,
            'heating' => (bool) ($data['heatingState'] ?? false),
            'absence' => (bool) ($data['absenceMode'] ?? false),
            'waterTemperature' => $waterTemperature,
            'targetTemperature' => $targetTemperature,
            'bottomTemperature' => $bottomTemperature,
            'heatPercent' => $heatPercent,
            'v40Liters' => $v40Liters,
            'consumptionKwh' => is_numeric($data['wh'] ?? null) ? ((int) $data['wh']) / 1000 : null,
            'readAt' => $readAt,
            'readAgeSeconds' => $readAt === null ? null : max(0, time() - $readAt->getTimestamp()),
        ];
    }

    /**
     * @return list<array{label: string, periods: list<array{start: string, end: string}>}>
     */
    private function scheduleDays(): array
    {
        $days = $this->schedule->getSchedule()['days'];

        $ordered = [];
        foreach (self::DAY_LABELS as $day => $label) {
            $periods = $days[$day] ?? [];
            $ordered[] = ['label' => $label, 'periods' => is_array($periods) ? $periods : []];
        }

        return $ordered;
    }

    /**
     * Shared Overkiz call budget, rendered best-effort: a missing or malformed
     * key must not break the page.
     *
     * @return array{tokens: ?float, backoffSeconds: ?int}
     */
    private function apiBudget(): array
    {
        $state = $this->keyValues->getValue(KeyValueKey::ThermorApiRateLimit);
        if (!is_array($state)) {
            return ['tokens' => null, 'backoffSeconds' => null];
        }

        $backoffUntil = $this->parseDate($state['backoffUntil'] ?? null);

        return [
            'tokens' => is_numeric($state['tokens'] ?? null) ? (float) $state['tokens'] : null,
            'backoffSeconds' => $backoffUntil === null ? null : max(0, $backoffUntil->getTimestamp() - time()),
        ];
    }

    private function parseDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value);

        return $date === false ? null : $date;
    }
}
