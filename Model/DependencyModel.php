<?php

namespace Kanboard\Plugin\DependencyPlugin\Model;

use Kanboard\Core\Base;
use Kanboard\Model\ColumnModel;
use Kanboard\Model\TaskLinkModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\UserModel;

/**
 * Dependency model
 *
 * Computes, per project, each task's blocked status derived from core
 * task links ("is blocked by" / "blocks") without an N+1 query storm.
 *
 * @package Kanboard\Plugin\DependencyPlugin\Model
 */
class DependencyModel extends Base
{
    /** Ids in one IN (...) list, well under every database's parameter limit. */
    private const CHUNK = 500;

    /**
     * Per-project memoization cache.
     *
     * @var array
     */
    private $cache = array();

    /**
     * Build the blocked/blocks map for a project.
     *
     * map[taskId] = ['open_blockers' => int, 'blocks' => int]
     *
     * Only tasks with a non-zero open_blockers or blocks count are present;
     * callers must treat a missing entry as zeros.
     *
     * @access public
     * @param  int $projectId
     * @return array
     */
    public function getProjectBlockedMap($projectId)
    {
        $projectId = (int) $projectId;

        if (array_key_exists($projectId, $this->cache)) {
            return $this->cache[$projectId];
        }

        $map = array();

        $blockedByLink = $this->linkModel->getByLabel('is blocked by');
        $blocksLink = $this->linkModel->getByLabel('blocks');

        if (empty($blockedByLink) || empty($blocksLink)) {
            $this->cache[$projectId] = array();
            return $this->cache[$projectId];
        }

        $blockedById = $blockedByLink['id'];
        $blocksId = $blocksLink['id'];

        $this->applyOpenBlockers($map, $projectId, $blockedById);
        $this->applyBlocks($map, $projectId, $blocksId);

        $this->cache[$projectId] = $map;

        return $map;
    }

    /**
     * Whether both link labels this plugin reads exist. An admin can rename them.
     *
     * @access public
     * @return bool
     */
    public function linksConfigured()
    {
        return ! empty($this->linkModel->getByLabel('is blocked by')) && ! empty($this->linkModel->getByLabel('blocks'));
    }

    /**
     * One page of the project's open tasks that have an open blocker, by task id.
     * Unlike the map, closed tasks are left out.
     *
     * @access public
     * @param  int $projectId
     * @param  int $limit
     * @param  int $offset
     * @return array{total: int, tasks: array[]} each task carries every open blocker's id in blocker_ids
     */
    public function blockedTasks($projectId, $limit, $offset)
    {
        if (! $this->linksConfigured()) {
            return array('total' => 0, 'tasks' => array());
        }

        $blockers = $this->openBlockerIds((int) $projectId, $this->linkModel->getByLabel('is blocked by')['id']);
        $open = $this->openTaskIds(array_keys($blockers));
        sort($open);
        $page = array_slice($open, $offset, $limit);

        $tasks = array();
        foreach ($this->getTasks($page) as $task) {
            $tasks[] = $task + array('blocker_ids' => $blockers[$task['id']]);
        }

        return array('total' => count($open), 'tasks' => $tasks);
    }

    /**
     * Tasks by id, in id order, with their column and assignee.
     *
     * @access public
     * @param  int[] $taskIds
     * @return array[]
     */
    public function getTasks(array $taskIds)
    {
        $tasks = array();
        sort($taskIds);
        foreach (array_chunk($taskIds, self::CHUNK) as $ids) {
            $tasks = array_merge($tasks, $this->db->table(TaskModel::TABLE)
                ->columns(
                    TaskModel::TABLE.'.id',
                    TaskModel::TABLE.'.title',
                    TaskModel::TABLE.'.project_id',
                    ColumnModel::TABLE.'.title AS column_name',
                    UserModel::TABLE.'.name AS assignee_name',
                    UserModel::TABLE.'.username AS assignee_username'
                )
                ->join(ColumnModel::TABLE, 'id', 'column_id', TaskModel::TABLE)
                ->join(UserModel::TABLE, 'id', 'owner_id', TaskModel::TABLE)
                ->in(TaskModel::TABLE.'.id', $ids)
                ->asc(TaskModel::TABLE.'.id')
                ->findAll());
        }

        return $tasks;
    }

    /**
     * Populate open_blockers counts.
     *
     * @access private
     * @param  array $map
     * @param  int   $projectId
     * @param  int   $blockedById
     * @return void
     */
    private function applyOpenBlockers(array &$map, $projectId, $blockedById)
    {
        foreach ($this->openBlockerIds($projectId, $blockedById) as $taskId => $blockerIds) {
            $map[$taskId] = array('open_blockers' => count($blockerIds), 'blocks' => 0);
        }
    }

    /**
     * For each subject task T in the project that has an "is blocked by" link to an
     * opposite task, the ids of those opposite tasks that are still open.
     *
     * @access private
     * @param  int $projectId
     * @param  int $blockedById
     * @return array<int, int[]>
     */
    private function openBlockerIds($projectId, $blockedById)
    {
        // Query A: all "is blocked by" link rows whose subject task belongs to the project.
        $rows = $this->db->table(TaskLinkModel::TABLE)
            ->columns(
                TaskLinkModel::TABLE.'.task_id',
                TaskLinkModel::TABLE.'.opposite_task_id'
            )
            ->join(TaskModel::TABLE, 'id', 'task_id', TaskLinkModel::TABLE)
            ->eq(TaskLinkModel::TABLE.'.link_id', $blockedById)
            ->eq(TaskModel::TABLE.'.project_id', $projectId)
            ->findAll();

        $open = array_flip($this->openTaskIds(array_unique(array_column($rows, 'opposite_task_id'))));

        $blockers = array();
        foreach ($rows as $row) {
            if (isset($open[$row['opposite_task_id']])) {
                $blockers[$row['task_id']][] = (int) $row['opposite_task_id'];
            }
        }

        return $blockers;
    }

    /**
     * Which of these tasks are open.
     *
     * @access private
     * @param  int[] $taskIds
     * @return int[]
     */
    private function openTaskIds(array $taskIds)
    {
        $open = array();
        foreach (array_chunk($taskIds, self::CHUNK) as $ids) {
            $open = array_merge($open, $this->db->table(TaskModel::TABLE)
                ->in('id', $ids)
                ->eq('is_active', TaskModel::STATUS_OPEN)
                ->findAllByColumn('id'));
        }

        return array_map('intval', $open);
    }

    /**
     * Populate blocks counts: for each subject task T in the project that has a
     * "blocks" link, count how many tasks it blocks.
     *
     * @access private
     * @param  array $map
     * @param  int   $projectId
     * @param  int   $blocksId
     * @return void
     */
    private function applyBlocks(array &$map, $projectId, $blocksId)
    {
        $rows = $this->db->table(TaskLinkModel::TABLE)
            ->columns(
                TaskLinkModel::TABLE.'.task_id',
                'COUNT(*) AS c'
            )
            ->join(TaskModel::TABLE, 'id', 'task_id', TaskLinkModel::TABLE)
            ->eq(TaskLinkModel::TABLE.'.link_id', $blocksId)
            ->eq(TaskModel::TABLE.'.project_id', $projectId)
            ->groupBy(TaskLinkModel::TABLE.'.task_id')
            ->findAll();

        foreach ($rows as $row) {
            $taskId = $row['task_id'];
            if (! isset($map[$taskId])) {
                $map[$taskId] = array('open_blockers' => 0, 'blocks' => 0);
            }
            $map[$taskId]['blocks'] = (int) $row['c'];
        }
    }

    /**
     * Would making $taskId "blocked by" $blockerId close a dependency cycle?
     *
     * True if $taskId === $blockerId, or if $blockerId can already
     * (transitively) reach $taskId by following existing "is blocked by"
     * edges (i.e. $blockerId already depends, directly or indirectly, on
     * $taskId — adding the new edge would form a loop).
     *
     * @access public
     * @param  int $taskId
     * @param  int $blockerId
     * @return bool
     */
    public function wouldCreateCycle($taskId, $blockerId)
    {
        $taskId = (int) $taskId;
        $blockerId = (int) $blockerId;

        if ($taskId === $blockerId) {
            return true;
        }

        $blockedByLink = $this->linkModel->getByLabel('is blocked by');
        if (empty($blockedByLink)) {
            return false;
        }
        $blockedById = $blockedByLink['id'];

        $stack = array($blockerId);
        $seen = array();

        while (! empty($stack)) {
            $node = array_pop($stack);

            if (isset($seen[$node])) {
                continue;
            }
            $seen[$node] = true;

            if ($node === $taskId) {
                return true;
            }

            $blockerIds = $this->db->table(TaskLinkModel::TABLE)
                ->eq('task_id', $node)
                ->eq('link_id', $blockedById)
                ->findAllByColumn('opposite_task_id');

            foreach ($blockerIds as $bid) {
                $stack[] = (int) $bid;
            }
        }

        return false;
    }

    /**
     * Tasks that block $taskId (i.e. $taskId "is blocked by" these tasks).
     *
     * @access public
     * @param  int $taskId
     * @return array
     */
    public function getBlockers($taskId)
    {
        return $this->filterLinksByLabel($taskId, 'is blocked by');
    }

    /**
     * Tasks that $taskId blocks.
     *
     * @access public
     * @param  int $taskId
     * @return array
     */
    public function getBlocking($taskId)
    {
        return $this->filterLinksByLabel($taskId, 'blocks');
    }

    /**
     * @access private
     * @param  int    $taskId
     * @param  string $label
     * @return array
     */
    private function filterLinksByLabel($taskId, $label)
    {
        $links = $this->taskLinkModel->getAll((int) $taskId);

        return array_values(array_filter($links, function (array $link) use ($label) {
            return $link['label'] === $label;
        }));
    }
}
