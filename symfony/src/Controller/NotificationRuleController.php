<?php

namespace App\Controller;

use App\Service\NotificationRuleManager;
use App\Service\NotificationSources;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class NotificationRuleController extends AbstractController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly NotificationRuleManager $manager,
        private readonly NotificationSources $sources,
    ) {
    }

    #[Route('/api/push/sources', name: 'api_push_sources', methods: ['GET'])]
    public function sources(): JsonResponse
    {
        $response = $this->json(['sources' => $this->sources->definitions()]);
        $response->headers->addCacheControlDirective('no-store');
        return $response;
    }

    #[Route('/api/push/rules', name: 'api_push_rules', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM notification_rule ORDER BY id DESC');
        foreach ($rows as &$row) {
            $id = (int) $row['id'];
            $condition = json_decode($row['condition'], true, 16, JSON_THROW_ON_ERROR);
            $targets = array_map('intval', $this->connection->fetchFirstColumn('SELECT push_device_id FROM notification_rule_target WHERE notification_rule_id = ? ORDER BY push_device_id', [$id]));
            $activeCount = (int) $this->connection->fetchOne((bool) $row['target_all']
                ? 'SELECT COUNT(*) FROM push_device WHERE active = 1'
                : 'SELECT COUNT(*) FROM push_device d INNER JOIN notification_rule_target t ON t.push_device_id = d.id WHERE t.notification_rule_id = ? AND d.active = 1',
                (bool) $row['target_all'] ? [] : [$id]);
            $row = [
                'id' => $id, 'name' => $row['name'], 'title' => $row['title'], 'message' => $row['message'],
                'enabled' => (bool) $row['enabled'], 'source' => $row['source'], 'condition' => $condition,
                'targetAll' => (bool) $row['target_all'], 'targets' => $targets, 'activeTargets' => $activeCount,
                'repeatIntervalSeconds' => $row['repeat_interval_seconds'] === null ? null : (int) $row['repeat_interval_seconds'],
                'lastSentAt' => $row['last_sent_at'] === null ? null : (new \DateTimeImmutable($row['last_sent_at'], new \DateTimeZone('UTC')))->format(DATE_ATOM),
                'measurement' => $this->sources->read($row['source'], $condition['parameter'] ?? null, $now),
            ];
        }
        unset($row);
        $response = $this->json(['rules' => $rows]);
        $response->headers->addCacheControlDirective('no-store');
        return $response;
    }

    #[Route('/api/push/rules', name: 'api_push_rules_create', methods: ['POST'])]
    #[Route('/api/push/rules/{id}', name: 'api_push_rules_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function save(Request $request, ?int $id = null): JsonResponse
    {
        if (strlen($request->getContent()) > 8192) {
            return $this->json(['error' => 'Règle trop volumineuse.'], 413);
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
            $id = $this->manager->save($id, $this->manager->prepare($data), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        } catch (\InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        } catch (\OutOfBoundsException $exception) {
            return $this->json(['error' => $exception->getMessage()], 404);
        }
        return $this->json(['id' => $id], $request->isMethod('POST') ? 201 : 200);
    }

    #[Route('/api/push/rules/{id}/enabled', name: 'api_push_rules_enabled', requirements: ['id' => '\d+'], methods: ['PATCH'])]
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
            $row = $this->connection->fetchAssociative('SELECT enabled FROM notification_rule WHERE id = ? FOR UPDATE', [$id]);
            if ($row === false) {
                $this->connection->rollBack();
                return $this->json(['error' => 'Règle introuvable.'], 404);
            }
            $values = ['enabled' => (int) $data['enabled'], 'updated_at' => gmdate('Y-m-d H:i:s')];
            if ($data['enabled'] && !(bool) $row['enabled']) {
                $values += ['previous_match' => null, 'previous_subject' => null, 'last_sent_at' => null];
            }
            $this->connection->update('notification_rule', $values, ['id' => $id]);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
        return $this->json(['enabled' => $data['enabled']]);
    }

    #[Route('/api/push/rules/{id}', name: 'api_push_rules_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function delete(int $id): JsonResponse
    {
        if ($this->connection->delete('notification_rule', ['id' => $id]) === 0) {
            return $this->json(['error' => 'Règle introuvable.'], 404);
        }
        return $this->json(['deleted' => true]);
    }
}
