<?php

declare(strict_types=1);

namespace Kanboard\Plugin\DependencyPlugin\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** The MCP dependency tool. McpServer has already authenticated a named token. */
final class McpDependencies extends Base
{
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 100;
    private const MAX_BLOCKERS = 10;
    private const MAX_TEXT = 200;

    public function listBlocked(array $args): array
    {
        $projectId = $args['project_id'];
        if (! $this->projectModel->exists($projectId) || ! $this->helper->user->hasProjectAccess('BoardViewController', 'show', $projectId)) {
            throw new AccessDeniedException();
        }
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be from 1 to ' . self::MAX_LIMIT . '.');
        }
        $offset = $args['offset'] ?? 0;
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be 0 or more.');
        }

        $blocked = $this->dependencyModel->blockedTasks($projectId, $limit, $offset);
        $visible = $this->visibleBlockers($blocked['tasks']);

        return [
            'links_configured' => $this->dependencyModel->linksConfigured(),
            'total'            => $blocked['total'],
            'tasks'            => array_map(static function (array $task) use ($visible): array {
                $blockers = array_intersect_key($visible, array_flip($task['blocker_ids']));
                return [
                    'task_id'         => (int) $task['id'],
                    'title'           => self::text($task['title']),
                    'column'          => self::text($task['column_name']),
                    'assignee'        => self::text($task['assignee_name'] ?: $task['assignee_username']),
                    'open_blockers'   => count($task['blocker_ids']),
                    'blockers'        => array_slice(array_values($blockers), 0, self::MAX_BLOCKERS),
                    'hidden_blockers' => count($task['blocker_ids']) - count($blockers),
                ];
            }, $blocked['tasks']),
            'next_offset'      => $blocked['total'] > $offset + $limit ? $offset + $limit : null,
        ];
    }

    public function checkLink(array $args): array
    {
        foreach (['task_id', 'blocked_by_task_id'] as $argument) {
            // A missing task and a forbidden one get the same answer.
            $projectId = $this->taskFinderModel->getProjectId($args[$argument]);
            if ($projectId < 1 || ! $this->canOpenTasks($projectId)) {
                throw new AccessDeniedException();
            }
        }

        return [
            'would_create_cycle' => $this->dependencyModel->wouldCreateCycle($args['task_id'], $args['blocked_by_task_id']),
            'links_configured'   => $this->dependencyModel->linksConfigured(),
        ];
    }

    /** The blockers of these tasks that the caller may open, by task id. */
    private function visibleBlockers(array $tasks): array
    {
        $visible = [];
        $ids = array_unique(array_merge(...array_column($tasks, 'blocker_ids')));
        foreach ($this->dependencyModel->getTasks($ids) as $blocker) {
            if ($this->canOpenTasks((int) $blocker['project_id'])) {
                $visible[$blocker['id']] = [
                    'task_id'    => (int) $blocker['id'],
                    'title'      => self::text($blocker['title']),
                    'project_id' => (int) $blocker['project_id'],
                ];
            }
        }

        return $visible;
    }

    private function canOpenTasks(int $projectId): bool
    {
        return $this->helper->user->hasProjectAccess('TaskViewController', 'show', $projectId);
    }

    private static function text(?string $text): ?string
    {
        return $text === null ? null : mb_substr($text, 0, self::MAX_TEXT);
    }
}
