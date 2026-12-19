<?php

require_once 'tests/units/Base.php';

use Kanboard\Plugin\DependencyPlugin\Model\DependencyModel;
use KanboardTests\units\Base;

class DependencyModelTest extends Base
{
    public function testBlockedMapCountsOpenBlockersOnly()
    {
        $p = new \Kanboard\Model\ProjectModel($this->container);
        $tc = new \Kanboard\Model\TaskCreationModel($this->container);
        $tl = new \Kanboard\Model\TaskLinkModel($this->container);
        $ts = new \Kanboard\Model\TaskStatusModel($this->container);
        $linkModel = new \Kanboard\Model\LinkModel($this->container);

        $blockedById = $linkModel->getByLabel('is blocked by');
        $this->assertNotEmpty($blockedById);
        $blockedById = $blockedById['id'];

        $pid = $p->create(array('name' => 'Blk'));
        $a = $tc->create(array('project_id' => $pid, 'title' => 'A'));
        $b = $tc->create(array('project_id' => $pid, 'title' => 'B (blocker)'));
        $tl->create($a, $b, $blockedById); // "A is blocked by B"

        $model = new DependencyModel($this->container);
        $map = $model->getProjectBlockedMap($pid);
        $this->assertSame(1, $map[$a]['open_blockers']);   // B is open
        $this->assertSame(1, $map[$b]['blocks']);          // B blocks A

        $ts->close($b);                                    // complete the blocker
        $model2 = new DependencyModel($this->container);
        $map2 = $model2->getProjectBlockedMap($pid);
        $this->assertTrue(empty($map2[$a]['open_blockers']) || $map2[$a]['open_blockers'] === 0);
    }

    public function testWouldCreateCycleDetectsDirectAndSelf()
    {
        $p = new \Kanboard\Model\ProjectModel($this->container);
        $tc = new \Kanboard\Model\TaskCreationModel($this->container);
        $tl = new \Kanboard\Model\TaskLinkModel($this->container);
        $linkModel = new \Kanboard\Model\LinkModel($this->container);

        $blockedById = $linkModel->getByLabel('is blocked by');
        $this->assertNotEmpty($blockedById);
        $blockedById = $blockedById['id'];

        $pid = $p->create(array('name' => 'CycleDirect'));
        $a = $tc->create(array('project_id' => $pid, 'title' => 'A'));
        $b = $tc->create(array('project_id' => $pid, 'title' => 'B'));
        $tl->create($a, $b, $blockedById); // "A is blocked by B" => A -> B

        $model = new DependencyModel($this->container);

        // B blocked-by A would close A <-> B
        $this->assertTrue($model->wouldCreateCycle($b, $a));

        // self
        $this->assertTrue($model->wouldCreateCycle($a, $a));
    }

    public function testWouldCreateCycleDetectsTransitive()
    {
        $p = new \Kanboard\Model\ProjectModel($this->container);
        $tc = new \Kanboard\Model\TaskCreationModel($this->container);
        $tl = new \Kanboard\Model\TaskLinkModel($this->container);
        $linkModel = new \Kanboard\Model\LinkModel($this->container);

        $blockedById = $linkModel->getByLabel('is blocked by');
        $this->assertNotEmpty($blockedById);
        $blockedById = $blockedById['id'];

        $pid = $p->create(array('name' => 'CycleTransitive'));
        $a = $tc->create(array('project_id' => $pid, 'title' => 'A'));
        $b = $tc->create(array('project_id' => $pid, 'title' => 'B'));
        $c = $tc->create(array('project_id' => $pid, 'title' => 'C'));
        $x = $tc->create(array('project_id' => $pid, 'title' => 'X'));

        $tl->create($a, $b, $blockedById); // A -> B
        $tl->create($b, $c, $blockedById); // B -> C

        $model = new DependencyModel($this->container);

        // C blocked-by A would close A->B->C->A
        $this->assertTrue($model->wouldCreateCycle($c, $a));

        // A blocked-by C is acyclic (C reaches nothing)
        $this->assertFalse($model->wouldCreateCycle($a, $c));

        // self, unrelated task
        $this->assertTrue($model->wouldCreateCycle($x, $x));
    }

    public function testGetBlockersAndGetBlocking()
    {
        $p = new \Kanboard\Model\ProjectModel($this->container);
        $tc = new \Kanboard\Model\TaskCreationModel($this->container);
        $tl = new \Kanboard\Model\TaskLinkModel($this->container);
        $ts = new \Kanboard\Model\TaskStatusModel($this->container);
        $linkModel = new \Kanboard\Model\LinkModel($this->container);

        $blockedById = $linkModel->getByLabel('is blocked by');
        $this->assertNotEmpty($blockedById);
        $blockedById = $blockedById['id'];

        $pid = $p->create(array('name' => 'Panel'));
        $a = $tc->create(array('project_id' => $pid, 'title' => 'A'));
        $b = $tc->create(array('project_id' => $pid, 'title' => 'B (blocker)'));
        $tl->create($a, $b, $blockedById); // "A is blocked by B"

        $model = new DependencyModel($this->container);

        $blockers = $model->getBlockers($a);
        $this->assertCount(1, $blockers);
        $this->assertSame($b, $blockers[0]['task_id']);
        $this->assertEquals(1, $blockers[0]['is_active']);

        $blocking = $model->getBlocking($b);
        $this->assertCount(1, $blocking);
        $this->assertSame($a, $blocking[0]['task_id']);

        $ts->close($b);
        $model2 = new DependencyModel($this->container);
        $blockers2 = $model2->getBlockers($a);
        $this->assertEquals(0, $blockers2[0]['is_active']);
    }

    public function testBlockedMapMemoizedAndEmptyProject()
    {
        $p = new \Kanboard\Model\ProjectModel($this->container);
        $pid = $p->create(array('name' => 'Empty'));

        $model = new DependencyModel($this->container);
        $map1 = $model->getProjectBlockedMap($pid);
        $this->assertSame(array(), $map1);

        // Second call for the same project must return the memoized (identical) result
        // without re-querying. We can't easily count queries from here, so we assert
        // idempotent output and reach into the private cache to confirm it was populated.
        $map2 = $model->getProjectBlockedMap($pid);
        $this->assertSame($map1, $map2);

        $reflection = new \ReflectionClass($model);
        $prop = $reflection->getProperty('cache');
        $prop->setAccessible(true);
        $cache = $prop->getValue($model);
        $this->assertArrayHasKey($pid, $cache);
        $this->assertSame(array(), $cache[$pid]);
    }

    /** Pins the board's map: closed blockers are left out, closed subjects and other projects' blockers are not. */
    public function testBlockedMapForAMixOfLinks()
    {
        $projects = new \Kanboard\Model\ProjectModel($this->container);
        $tasks = new \Kanboard\Model\TaskCreationModel($this->container);
        $links = new \Kanboard\Model\TaskLinkModel($this->container);
        $status = new \Kanboard\Model\TaskStatusModel($this->container);
        $blockedBy = (new \Kanboard\Model\LinkModel($this->container))->getByLabel('is blocked by')['id'];
        $here = $projects->create(array('name' => 'Here'));
        $there = $projects->create(array('name' => 'There'));
        foreach (array('a' => $here, 'b' => $here, 'c' => $here, 'closed' => $here, 'far' => $there) as $name => $project) {
            $id[$name] = $tasks->create(array('project_id' => $project, 'title' => $name));
        }
        foreach (array(array('c', 'closed'), array('b', 'a'), array('b', 'far'), array('b', 'closed'), array('closed', 'a')) as $pair) {
            $links->create($id[$pair[0]], $id[$pair[1]], $blockedBy);
        }
        $status->close($id['closed']);

        $map = (new DependencyModel($this->container))->getProjectBlockedMap($here);
        ksort($map);
        $this->assertSame(array(
            $id['a']      => array('open_blockers' => 0, 'blocks' => 2),
            $id['b']      => array('open_blockers' => 2, 'blocks' => 0),
            $id['closed'] => array('open_blockers' => 1, 'blocks' => 2),
        ), $map);
    }
}
