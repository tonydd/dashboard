<?php

namespace App\Controller;

use App\Service\ReminderManager;
use App\Service\ReminderSchedule;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class ReminderController extends AbstractController
{
    public function __construct(private readonly Connection $connection, private readonly ReminderManager $manager, private readonly ReminderSchedule $schedule)
    {
    }

    #[Route('/api/push/reminders', name: 'api_push_reminders', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM notification_reminder ORDER BY id DESC');
        foreach ($rows as &$row) {
            $row = [
                'id' => (int) $row['id'], 'title' => $row['title'], 'message' => $row['message'],
                'enabled' => (bool) $row['enabled'], 'targetAll' => (bool) $row['target_all'],
                'targets' => array_map('intval', $this->connection->fetchFirstColumn('SELECT push_device_id FROM notification_reminder_target WHERE notification_reminder_id = ? ORDER BY push_device_id', [$row['id']])),
                'next' => $row['next_due_at'] === null ? null : $this->schedule->formatLocal(new \DateTimeImmutable($row['next_due_at'], new \DateTimeZone('UTC'))),
                'cron' => $row['cron_expression'], 'recurrence' => $row['recurrence'] === null ? null : json_decode($row['recurrence'], true, 16, JSON_THROW_ON_ERROR),
                'status' => $row['status'],
            ];
        }
        unset($row);
        $response = $this->json(['reminders' => $rows]);
        $response->headers->addCacheControlDirective('no-store');
        return $response;
    }

    #[Route('/api/push/reminders/preview', name: 'api_push_reminders_preview', methods: ['POST'])]
    #[Route('/api/push/reminders', name: 'api_push_reminders_create', methods: ['POST'])]
    #[Route('/api/push/reminders/{id}', name: 'api_push_reminders_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function save(Request $request, ?int $id = null): JsonResponse
    {
        if (strlen($request->getContent()) > 8192) {
            return $this->json(['error' => 'Rappel trop volumineux.'], 413);
        }
        try {
            $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => 'JSON invalide.'], 400);
        }
        if (!is_array($data) || array_is_list($data)) {
            return $this->json(['error' => 'Données invalides.'], 422);
        }
        try {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $prepared = $this->manager->prepare($data, $now);
            $next = $this->schedule->formatLocal($prepared['next']);
            if ($request->attributes->get('_route') === 'api_push_reminders_preview') {
                return $this->json(['next' => $next, 'cron' => $prepared['cron']]);
            }
            $id = $this->manager->save($id, $prepared, $now);
        } catch (\InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        } catch (\OutOfBoundsException $exception) {
            return $this->json(['error' => $exception->getMessage()], 404);
        }
        return $this->json(['id' => $id, 'next' => $next], $request->isMethod('POST') ? 201 : 200);
    }

    #[Route('/api/push/reminders/{id}', name: 'api_push_reminders_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function delete(int $id): JsonResponse
    {
        if ($this->connection->delete('notification_reminder', ['id' => $id]) === 0) {
            return $this->json(['error' => 'Rappel introuvable.'], 404);
        }
        return $this->json(['deleted' => true]);
    }

    #[Route('/api/push/reminders/{id}/enabled', name: 'api_push_reminders_enabled', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function enabled(int $id, Request $request): JsonResponse
    {
        if (strlen($request->getContent()) > 128) {
            return $this->json(['error' => 'Requête trop volumineuse.'], 413);
        }
        try {
            $data = json_decode($request->getContent(), true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => 'JSON invalide.'], 400);
        }
        if (!is_array($data) || array_keys($data) !== ['enabled'] || !is_bool($data['enabled'])) {
            return $this->json(['error' => 'État invalide.'], 422);
        }
        $this->connection->beginTransaction();
        try {
            $row = $this->connection->fetchAssociative('SELECT * FROM notification_reminder WHERE id = ? FOR UPDATE', [$id]);
            if ($row === false) {
                $this->connection->rollBack();
                return $this->json(['error' => 'Rappel introuvable.'], 404);
            }
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $next = $row['next_due_at'] === null ? null : new \DateTimeImmutable($row['next_due_at'], new \DateTimeZone('UTC'));
            if ($data['enabled'] && !(bool) $row['enabled']) {
                if ($row['cron_expression'] !== null && ($next === null || $next <= $now)) {
                    $end = $row['ends_at'] === null ? null : new \DateTimeImmutable($row['ends_at'], new \DateTimeZone('UTC'));
                    $next = $this->schedule->next($row['cron_expression'], $now, $end);
                }
                if ($next === null || $next <= $now) {
                    $this->connection->rollBack();
                    return $this->json(['error' => 'Aucune échéance future : modifiez le rappel.'], 422);
                }
            }
            $this->connection->update('notification_reminder', [
                'enabled' => (int) $data['enabled'], 'next_due_at' => $next?->format('Y-m-d H:i:s'),
                'status' => $data['enabled'] ? null : $row['status'], 'updated_at' => $now->format('Y-m-d H:i:s'),
            ], ['id' => $id]);
            $this->connection->commit();
        } catch (\InvalidArgumentException $exception) {
            $this->connection->rollBack();
            return $this->json(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
        return $this->json(['enabled' => $data['enabled']]);
    }
}
