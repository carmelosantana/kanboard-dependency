<?php

require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\DependencyPlugin\Model\DependencyModel;
use Kanboard\Plugin\DependencyPlugin\Model\McpDependencies;
use Kanboard\Plugin\DependencyPlugin\Plugin;
use KanboardTests\units\Base;

/** The MCP dependency tool, called as McpServer calls it. */
class McpDependenciesTest extends Base
{
    private int $projectId;
    private array $users = array();

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['dependencyModel'] = fn ($c) => new DependencyModel($c);
        $this->projectId = $this->project('Build');
        foreach (array('manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer', 'stranger' => '') as $name => $role) {
            $this->users[$name] = (int) $this->container['userModel']->create(array('username' => $name, 'password' => 'x1234567', 'role' => 'app-user'));
            if ($role !== '') {
                $this->container['projectUserRoleModel']->addUser($this->projectId, $this->users[$name], $role);
            }
        }
        $this->users['admin'] = 1;
        $this->signIn('viewer');
    }

    private function project(string $name): int
    {
        return (int) $this->container['projectModel']->create(array('name' => $name));
    }

    private function task(string $title, array $extra = array()): int
    {
        return (int) $this->container['taskCreationModel']->create($extra + array('project_id' => $this->projectId, 'title' => $title));
    }

    private function block(int $task, int $blocker): void
    {
        $link = $this->container['linkModel']->getByLabel('is blocked by');
        $this->assertNotFalse($this->container['taskLinkModel']->create($task, $blocker, $link['id']));
    }

    private function signIn(string $name): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->users[$name]));
        // Core caches project access for the request, which has one user.
        $this->container['memoryCache']->flush();
    }

    private function blocked(array $args = array()): array
    {
        return (new McpDependencies($this->container))->listBlocked($args + array('project_id' => $this->projectId));
    }

    private function check(int $task, int $blocker): array
    {
        return (new McpDependencies($this->container))->checkLink(array('task_id' => $task, 'blocked_by_task_id' => $blocker));
    }

    private function assertDenied(callable $call): void
    {
        try {
            $call();
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('The call was allowed');
    }

    private function assertInvalid(callable $call, string $contains): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString($contains, $error->getMessage());
            return;
        }
        $this->fail('The call was accepted');
    }

    // ── blocked ──────────────────────────────────────────────────────────────

    /** Catches: a missing project check, and a different answer for missing and forbidden projects. */
    public function testBlockedFollowsBoardAccess(): void
    {
        $task = $this->task('Ship');
        $this->block($task, $this->task('Test'));
        foreach (array('viewer', 'member', 'manager', 'admin') as $name) {
            $this->signIn($name);
            $this->assertSame(array($task), array_column($this->blocked()['tasks'], 'task_id'), $name);
            $this->assertDenied(fn () => $this->blocked(array('project_id' => 99999)));
        }
        $this->signIn('stranger');
        $this->assertDenied(fn () => $this->blocked());
        $_SESSION = array();
        $this->assertDenied(fn () => $this->blocked());
    }

    /** Catches: counting closed blockers, a missing field, and a task that stays listed once it is free. */
    public function testOnlyOpenBlockersCount(): void
    {
        $task = $this->task('Ship', array('owner_id' => $this->users['member']));
        $open = $this->task('Test');
        $done = $this->task('Design');
        $this->block($task, $open);
        $this->block($task, $done);
        $this->container['taskStatusModel']->close($done);

        $this->assertSame(array(
            'links_configured' => true,
            'total'            => 1,
            'tasks'            => array(array(
                'task_id'         => $task,
                'title'           => 'Ship',
                'column'          => 'Backlog',
                'assignee'        => 'member',
                'open_blockers'   => 1,
                'blockers'        => array(array('task_id' => $open, 'title' => 'Test', 'project_id' => $this->projectId)),
                'hidden_blockers' => 0,
            )),
            'next_offset'      => null,
        ), $this->blocked());

        $this->container['taskStatusModel']->close($open);
        $this->assertSame(array('links_configured' => true, 'total' => 0, 'tasks' => array(), 'next_offset' => null), $this->blocked());
    }

    /** Catches: dropping the is_active filter. The board's map counts closed tasks too. */
    public function testAClosedTaskIsNotListed(): void
    {
        $task = $this->task('Ship');
        $this->block($task, $this->task('Test'));
        $this->container['taskStatusModel']->close($task);

        $this->assertSame(0, $this->blocked()['total']);
        $this->assertSame(1, $this->container['dependencyModel']->getProjectBlockedMap($this->projectId)[$task]['open_blockers']);
    }

    /** Catches: a blocker's title leaking from a project the caller cannot open. */
    public function testBlockersInHiddenProjectsAreOnlyCounted(): void
    {
        $task = $this->task('Ship');
        $hidden = $this->task('Secret merger', array('project_id' => $this->project('Private')));
        $this->block($task, $hidden);
        $this->block($task, $this->task('Test'));

        foreach (array('viewer', 'member', 'manager') as $name) {
            $this->signIn($name);
            $reply = $this->blocked();
            $this->assertSame(array(2, 1), array($reply['tasks'][0]['open_blockers'], $reply['tasks'][0]['hidden_blockers']), $name);
            $this->assertSame(array('Test'), array_column($reply['tasks'][0]['blockers'], 'title'), $name);
            $this->assertStringNotContainsString('Secret', json_encode($reply), $name);
        }
        $this->signIn('admin');
        $row = $this->blocked()['tasks'][0];
        $this->assertSame(array(0, array($hidden, $hidden + 1)), array($row['hidden_blockers'], array_column($row['blockers'], 'task_id')));
    }

    /** Catches: an unbounded list, pages that overlap, and bounds that only the schema checks. */
    public function testBlockedTasksPage(): void
    {
        $blocker = $this->task('Test');
        $this->container['db']->startTransaction();
        for ($i = 0; $i < 51; $i++) {
            $tasks[] = $this->task('T' . $i);
            $this->block($tasks[$i], $blocker);
        }
        $this->container['db']->closeTransaction();

        $first = $this->blocked();
        $last = $this->blocked(array('offset' => 50));
        $this->assertSame(array(51, 50, 50), array($first['total'], count($first['tasks']), $first['next_offset']));
        $this->assertSame(array(51, 1, null), array($last['total'], count($last['tasks']), $last['next_offset']));
        $this->assertSame($tasks, array_column(array_merge($first['tasks'], $last['tasks']), 'task_id'));
        $this->assertNull($this->blocked(array('limit' => 51))['next_offset']);
        $this->assertSame(array(), $this->blocked(array('offset' => 500))['tasks']);

        $this->assertInvalid(fn () => $this->blocked(array('limit' => 0)), 'limit');
        $this->assertInvalid(fn () => $this->blocked(array('limit' => 101)), 'limit');
        $this->assertInvalid(fn () => $this->blocked(array('offset' => -1)), 'offset');
    }

    /** Catches: unbounded blockers and titles, and a count taken after the cut. */
    public function testBlockersAndTitlesAreBounded(): void
    {
        $task = $this->task(str_repeat('é', 250));
        for ($i = 0; $i < 11; $i++) {
            $this->block($task, $this->task(str_repeat('b', 250)));
        }

        $row = $this->blocked()['tasks'][0];
        $this->assertSame(array(11, 10, 0), array($row['open_blockers'], count($row['blockers']), $row['hidden_blockers']));
        $this->assertSame(array(200, 200), array(mb_strlen($row['title']), mb_strlen($row['blockers'][0]['title'])));
    }

    /** Catches: a chunk that is lost when the blocker ids are split up. */
    public function testMoreBlockersThanOneQueryTakes(): void
    {
        $task = $this->task('Ship');
        $link = $this->container['linkModel']->getByLabel('is blocked by');
        $column = $this->container['columnModel']->getFirstColumnId($this->projectId);
        $swimlane = $this->container['swimlaneModel']->getFirstActiveSwimlaneId($this->projectId);
        $db = $this->container['db'];
        $db->startTransaction();
        for ($i = 0; $i < 501; $i++) {
            $db->table('tasks')->insert(array('project_id' => $this->projectId, 'column_id' => $column, 'swimlane_id' => $swimlane, 'title' => 'B' . $i, 'is_active' => 1));
            $db->table('task_has_links')->insert(array('link_id' => $link['id'], 'task_id' => $task, 'opposite_task_id' => $db->getLastId()));
        }
        $db->closeTransaction();

        $this->assertSame(501, $this->container['dependencyModel']->getProjectBlockedMap($this->projectId)[$task]['open_blockers']);
        $this->assertSame(501, $this->blocked()['tasks'][0]['open_blockers']);
    }

    // ── check_link ───────────────────────────────────────────────────────────

    /** Catches: checking only one of the two tasks, and telling a missing task from a forbidden one. */
    public function testCheckLinkNeedsBothTasks(): void
    {
        $mine = $this->task('Ship');
        $foreign = $this->task('Secret', array('project_id' => $this->project('Private')));
        foreach (array('viewer', 'member', 'manager') as $name) {
            $this->signIn($name);
            $this->assertFalse($this->check($mine, $this->task('Test'))['would_create_cycle'], $name);
            foreach (array($foreign, 99999) as $other) {
                $this->assertDenied(fn () => $this->check($mine, $other));
                $this->assertDenied(fn () => $this->check($other, $mine));
            }
        }
        $this->signIn('admin');
        $this->assertFalse($this->check($mine, $foreign)['would_create_cycle']);
        $this->assertDenied(fn () => $this->check($mine, 99999));
        $this->assertDenied(fn () => $this->check(99999, $mine));
        $this->signIn('stranger');
        $this->assertDenied(fn () => $this->check($mine, $mine));
        $_SESSION = array();
        $this->assertDenied(fn () => $this->check($mine, $mine));
    }

    /** Catches: swapped arguments, and an answer that differs from what the guard then does. */
    public function testCheckLinkPredictsTheCycleGuard(): void
    {
        (new Plugin($this->container))->initialize();
        [$a, $b, $c, $other] = array($this->task('A'), $this->task('B'), $this->task('C'), $this->task('Other'));
        $this->block($a, $b);
        $this->block($b, $c);

        foreach (array(array($b, $a, true), array($c, $a, true), array($a, $c, false), array($other, $a, false), array($a, $a, true)) as [$task, $blocker, $cycle]) {
            $this->assertSame(array('would_create_cycle' => $cycle, 'links_configured' => true), $this->check($task, $blocker));
            if ($task !== $blocker) {
                $this->block($task, $blocker);
                $kept = in_array($blocker, array_column($this->container['dependencyModel']->getBlockers($task), 'task_id'));
                $this->assertSame(! $cycle, $kept, "$task blocked by $blocker");
            }
        }
    }

    // ── both ─────────────────────────────────────────────────────────────────

    /** Catches: "nothing is blocked" when the plugin cannot read the links at all. */
    public function testRenamedLabelsAreReported(): void
    {
        $task = $this->task('Ship');
        $blocker = $this->task('Test');
        $this->block($task, $blocker);
        $links = $this->container['linkModel'];
        foreach (array('blocks', 'is blocked by') as $label) {
            $link = $links->getByLabel($label);
            $this->container['db']->table('links')->eq('id', $link['id'])->update(array('label' => 'renamed'));
            $this->assertSame(array('links_configured' => false, 'total' => 0, 'tasks' => array(), 'next_offset' => null), $this->blocked(), $label);
            $this->assertFalse($this->check($task, $blocker)['links_configured'], $label);
            $this->container['db']->table('links')->eq('id', $link['id'])->update(array('label' => $label));
        }
        $this->assertTrue($this->blocked()['links_configured']);
    }

    /** Catches: any write behind a tool that read-only tokens may call. */
    public function testReadsWriteNothing(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Counts writes with SQLite\'s total_changes().');
        }
        $task = $this->task('Ship');
        $blocker = $this->task('Test');
        $this->block($task, $blocker);
        $writes = fn (): int => (int) $this->container['db']->getConnection()->query('SELECT total_changes()')->fetchColumn();
        $before = $writes();
        $this->blocked();
        $this->check($blocker, $task);
        $this->assertSame($before, $writes());
    }
}
