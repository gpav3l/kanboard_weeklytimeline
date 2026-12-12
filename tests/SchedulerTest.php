<?php

namespace KanboardTests\units\Plugin\WeeklyTimeline;

use KanboardTests\units\Base;
use Kanboard\Plugin\WeeklyTimeline\TimelineScheduler;
use Kanboard\Plugin\WeeklyTimeline\TaskFinder;
use Kanboard\Plugin\WeeklyTimeline\Model\TimelineGroupModel;
use Kanboard\Plugin\WeeklyTimeline\Model\TimelineGroupFilterModel;
use Kanboard\Plugin\WeeklyTimeline\Model\TimelineSnapshotModel;
use Kanboard\Plugin\WeeklyTimeline\TimelineSettingsModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TagModel;
use Kanboard\Model\TaskTagModel;

class SchedulerTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once PLUGINS_DIR.'/WeeklyTimeline/Plugin.php';
        require_once PLUGINS_DIR.'/WeeklyTimeline/Model/TimelineGroupModel.php';
        require_once PLUGINS_DIR.'/WeeklyTimeline/Model/TimelineGroupFilterModel.php';
        require_once PLUGINS_DIR.'/WeeklyTimeline/Model/TimelineSnapshotModel.php';
        require_once PLUGINS_DIR.'/WeeklyTimeline/TimelineSettingsModel.php';
        require_once PLUGINS_DIR.'/WeeklyTimeline/TaskFinder.php';
        require_once PLUGINS_DIR.'/WeeklyTimeline/TimelineScheduler.php';
        $schemaFile = PLUGINS_DIR.'/WeeklyTimeline/Schema/'.ucfirst(DB_DRIVER).'.php';
        require_once $schemaFile;
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_1($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_2($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_3($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_4($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_5($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_6($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_7($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_8($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_9($this->container['db']->getConnection());
        \Kanboard\Plugin\WeeklyTimeline\Schema\version_10($this->container['db']->getConnection());

        $this->container['timelineGroupModel'] = function ($container) {
            return new TimelineGroupModel($container);
        };
        $this->container['timelineGroupFilterModel'] = function ($container) {
            return new TimelineGroupFilterModel($container);
        };
        $this->container['timelineSnapshotModel'] = function ($container) {
            return new TimelineSnapshotModel($container);
        };
        $this->container['timelineSettingsModel'] = function ($container) {
            return new TimelineSettingsModel($container);
        };
        $this->container['taskFinder'] = function ($container) {
            return new TaskFinder($container);
        };
    }

    public function testWeekStartsOnMondayAndEndsAfterFriday()
    {
        $scheduler = $this->scheduler();
        $weekStart = $scheduler->getWeekStart(strtotime('2026-11-19'));
        $this->assertEquals('2026-11-16', date('Y-m-d', $weekStart));
        $this->assertEquals('2026-11-21', date('Y-m-d', $scheduler->getWeekEnd($weekStart)));
    }

    public function testSnapshotsCanBeScheduledAgainInTheNextWeek()
    {
        $userId = 1;
        $currentWeek = $this->scheduler()->getWeekStart();
        $nextWeek = $currentWeek + 7 * 86400;
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $this->createTasks($userId, $projectId, 3);

        $currentResult = $this->scheduler()->build($userId, $currentWeek, true);
        $nextResult = $this->scheduler()->build($userId, $nextWeek, true);

        $this->assertCount(3, $this->scheduledTasks($currentResult));
        $this->assertCount(3, $this->scheduledTasks($nextResult));
        $this->assertCount(3, $this->container['timelineSnapshotModel']->getByUserAndWeek($userId, $currentWeek));
        $this->assertCount(3, $this->container['timelineSnapshotModel']->getByUserAndWeek($userId, $nextWeek));
    }

    public function testRegularLoadReusesSnapshotWithoutRefresh()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $this->createTasks($userId, $projectId, 1);

        $first = $this->scheduler()->build($userId, $weekStart, false);
        $snapshotBefore = $this->container['timelineSnapshotModel']->getByUserAndWeek($userId, $weekStart);
        $regularLoad = $this->scheduler()->build($userId, $weekStart, false);
        $snapshotAfter = $this->container['timelineSnapshotModel']->getByUserAndWeek($userId, $weekStart);

        $this->assertCount(1, $this->scheduledTasks($first));
        $this->assertCount(1, $this->scheduledTasks($regularLoad));
        $this->assertEquals($snapshotBefore, $snapshotAfter);
    }

    public function testStartDateControlsMinimumScheduledDay()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 3);
        $this->container['db']->table('tasks')->eq('id', $taskIds[0])->update(array('date_started' => $weekStart - 86400));
        $this->container['db']->table('tasks')->eq('id', $taskIds[1])->update(array('date_started' => $weekStart + 2 * 86400));
        $this->container['db']->table('tasks')->eq('id', $taskIds[2])->update(array('date_started' => $weekStart + 7 * 86400));

        $result = $this->scheduler()->build($userId, $weekStart, true);
        $scheduled = $this->scheduledTasks($result);

        $this->assertArrayHasKey($taskIds[0], $scheduled);
        $this->assertArrayHasKey($taskIds[1], $scheduled);
        $this->assertGreaterThanOrEqual(3, $this->scheduledDayForTask($result, $taskIds[1]));
        $this->assertArrayNotHasKey($taskIds[2], $scheduled);
    }

    public function testStartDateChangesDisableExistingSnapshot()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 2);
        $this->scheduler()->build($userId, $weekStart, true);

        $this->container['db']->table('tasks')->eq('id', $taskIds[0])->update(array('date_started' => $weekStart + 7 * 86400));
        $this->container['db']->table('tasks')->eq('id', $taskIds[1])->update(array('date_started' => $weekStart + 2 * 86400));
        $result = $this->scheduler()->build($userId, $weekStart, false);
        $scheduled = $this->scheduledTasks($result);

        $this->assertSame('disabled', $scheduled[$taskIds[0]]['task_status']);
        $this->assertSame('Task starts after this week', $scheduled[$taskIds[0]]['status_reason']);
        $this->assertSame('active', $scheduled[$taskIds[1]]['task_status']);
        $this->assertGreaterThanOrEqual(3, $this->scheduledDayForTask($result, $taskIds[1]));
    }

    public function testSchedulesGroupsSeparatelyAndSortsByPriorityThenAge()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectIds = $this->createProjects($userId, 2);
        $savedGroups = $groupModel->save($userId, array(
            array('name' => 'Group A', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectIds[0]))),
            array('name' => 'Group B', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectIds[1]))),
        ));
        $this->assertCount(2, $savedGroups);
        $this->assertEquals('Group A', $savedGroups[0]['name']);
        $this->assertEquals('Group B', $savedGroups[1]['name']);
        $groups = $groupModel->getAllByUser($userId);
        $this->assertEquals(0, (int) $groups[0]['position']);
        $this->assertEquals(1, (int) $groups[1]['position']);

        $taskIds = $this->createTasks($userId, $projectIds[0], 10);
        $this->assertCount(10, $taskIds);
        $this->container['db']->table('tasks')->eq('id', $taskIds[8])->update(array('priority' => 9));

        $finder = new TaskFinder($this->container);
        $tasks = $finder->find($userId, $groups[0]);
        $this->assertCount(10, $tasks);
        $this->assertEquals(9, $tasks[0]['id']);
        $this->assertEquals(1, $tasks[1]['id']);
        $this->assertEquals(10, $tasks[9]['id']);
    }

    public function testSnapshotsStoreFiveDaysAndGroupSummary()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $this->createTasks($userId, $projectId, 7);

        $result = $this->scheduler()->build($userId, $weekStart, true);
        $scheduled = array_merge(
            $result['days'][1], $result['days'][2], $result['days'][3], $result['days'][4], $result['days'][5]
        );
        $this->assertCount(7, $scheduled);
        $this->assertEquals(7, $result['groups'][0]['task_count']);
        $this->assertEquals(2, $result['groups'][0]['tasks_per_day']);
        $this->assertNotEmpty($result['days'][1]);
        $this->assertNotEmpty($result['days'][5]);
        foreach ($result['days'] as $dayTasks) {
            $expected = empty($dayTasks) ? 0 : 8 / count($dayTasks);
            $this->assertEquals($expected, $result['workload'][count($dayTasks) > 0 ? array_search($dayTasks, $result['days'], true) + 1 : 1]);
        }
    }

    public function testNewTaskRefreshesSnapshotsAndBalancesAcrossWeek()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $this->createTasks($userId, $projectId, 1);
        $first = $this->scheduler()->build($userId, $weekStart, false);
        $this->assertCount(0, $first['days'][1]);
        $this->assertCount(1, $first['days'][2]);

        $this->createTasks($userId, $projectId, 1);
        $second = $this->scheduler()->build($userId, $weekStart, false);
        $this->assertCount(2, $second['days'][1] + $second['days'][2] + $second['days'][3] + $second['days'][4] + $second['days'][5]);
        $this->assertCount(1, $second['days'][1]);
        $this->assertCount(1, $second['days'][3]);
    }

    public function testCategoryFiltersAreAppliedPerGroup()
    {
        $userId = 1;
        $projectId = $this->createProjects($userId, 1)[0];
        $columnId = $this->container['db']->table('columns')->insert(array(
            'title' => 'Timeline Category column',
            'position' => 1,
            'project_id' => $projectId,
        ));
        $categoryOne = $this->container['db']->table('project_has_categories')->insert(array(
            'project_id' => $projectId,
            'name' => 'Category one',
        ));
        $categoryTwo = $this->container['db']->table('project_has_categories')->insert(array(
            'project_id' => $projectId,
            'name' => 'Category two',
        ));
        $taskCreationModel = new TaskCreationModel($this->container);
        $taskCreationModel->create(array(
            'title' => 'Category one task',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'owner_id' => $userId,
            'category_id' => $categoryOne,
        ));
        $taskCreationModel->create(array(
            'title' => 'Category two task',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'owner_id' => $userId,
            'category_id' => $categoryTwo,
        ));
        $taskCreationModel->create(array(
            'title' => 'No category task',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'owner_id' => $userId,
            'category_id' => 0,
        ));

        $groupModel = new TimelineGroupModel($this->container);
        $filterModel = new TimelineGroupFilterModel($this->container);
        $saved = $groupModel->save($userId, array(
            array('name' => 'First category', 'hours_per_day' => 8, 'filters' => array(array(
                'project_id' => $projectId,
                'category_ids' => array($categoryOne),
            ))),
            array('name' => 'Second category', 'hours_per_day' => 8, 'filters' => array(array(
                'project_id' => $projectId,
                'category_ids' => array($categoryTwo),
            ))),
        ));
        $filterModel->save($userId, (int) $saved[0]['id'], $saved[0]['filters']);
        $filterModel->save($userId, (int) $saved[1]['id'], $saved[1]['filters']);
        $groups = $groupModel->getAllByUser($userId);
        foreach ($groups as $index => $group) {
            $groups[$index]['filters'] = $filterModel->getByUserAndGroup($userId, $group['id']);
        }

        $finder = new TaskFinder($this->container);
        $this->assertSame(array('Category one task'), array_column($finder->find($userId, $groups[0]), 'title'));
        $this->assertSame(array('Category two task'), array_column($finder->find($userId, $groups[1]), 'title'));
    }

    public function testMinimumTimePerTaskSkipsExtraTasks()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $projectIds = $this->createProjects($userId, 1);
        $groupModel = new TimelineGroupModel($this->container);
        $groupModel->save($userId, array(
            array('name' => 'Threshold', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectIds[0]))),
        ));
        $this->createTasks($userId, $projectIds[0], 7);

        $this->timelineSettings()->save($userId, array(
            'hours_per_day' => 8,
            'min_time_per_task' => 4,
            'week_start' => $weekStart,
        ));
        $result = $this->scheduler()->build($userId, $weekStart, true);

        $scheduled = array_merge($result['days'][1], $result['days'][2], $result['days'][3], $result['days'][4], $result['days'][5]);
        $this->assertCount(4, $scheduled);
        $this->assertSame(3, (int) $result['skipped_tasks']);
    }

    private function timelineSettings()
    {
        return new TimelineSettingsModel($this->container);
    }

    public function testExcludesTasksThatNoLongerMatchAfterRefresh()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 2);
        $this->scheduler()->build($userId, $weekStart, true);

        $this->container['db']->table('tasks')->eq('id', $taskIds[0])->update(array('is_active' => 0));
        $result = $this->scheduler()->build($userId, $weekStart, true);
        $scheduled = array_merge(
            $result['days'][1], $result['days'][2], $result['days'][3], $result['days'][4], $result['days'][5]
        );
        $this->assertCount(1, $scheduled);
        $this->assertEquals($taskIds[1], (int) $scheduled[0]['task_id']);
    }

    public function testLifecycleChangesDisableSnapshotsUntilRefresh()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $columnIds = array_column($this->container['db']->table('columns')->eq('project_id', $projectId)->findAll(), 'id');
        $columnId = (int) $columnIds[1];
        $groupModel->save($userId, array(
            array('name' => 'Lifecycle', 'hours_per_day' => 8, 'filters' => array(
                array('project_id' => $projectId, 'excluded_column_ids' => array($columnId)),
            )),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 4);
        $this->scheduler()->build($userId, $weekStart, true);
        $this->container['db']->table('tasks')->eq('id', $taskIds[1])->update(array('is_active' => 0));
        $this->container['db']->table('tasks')->eq('id', $taskIds[2])->update(array('owner_id' => 2));
        $this->container['db']->table('tasks')->eq('id', $taskIds[3])->update(array('column_id' => $columnId));
        $result = $this->scheduler()->build($userId, $weekStart, false);
        $scheduled = $this->scheduledTasks($result);

        $this->assertSame('active', $scheduled[$taskIds[0]]['task_status']);
        $this->assertSame('disabled', $scheduled[$taskIds[1]]['task_status']);
        $this->assertSame('disabled', $scheduled[$taskIds[2]]['task_status']);
        $this->assertSame('disabled', $scheduled[$taskIds[3]]['task_status']);
    }

    public function testDeletedSnapshotRemainsDisabledUntilRefresh()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Deleted', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 2);
        $this->scheduler()->build($userId, $weekStart, true);
        $this->container['db']->table('tasks')->eq('id', $taskIds[0])->remove();

        $result = $this->scheduler()->build($userId, $weekStart, false);
        $scheduled = $this->scheduledTasks($result);
        $this->assertSame('removed', $scheduled[$taskIds[0]]['task_status']);
        $this->assertSame('active', $scheduled[$taskIds[1]]['task_status']);

        $refreshed = $this->scheduler()->build($userId, $weekStart, true);
        $refreshedTasks = $this->scheduledTasks($refreshed);
        $this->assertArrayNotHasKey($taskIds[0], $refreshedTasks);
    }

    public function testTaskWithSubtasksIsPlannedOncePerOpenSubtask()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 2);
        $this->createSubtasks($taskIds[0], array(
            array('title' => 'Sub A', 'status' => 0, 'position' => 0),
            array('title' => 'Sub B', 'status' => 1, 'position' => 1),
        ));

        $result = $this->scheduler()->build($userId, $weekStart, true);

        $this->assertCount(3, $this->scheduledRows($result));
        $this->assertSame(
            array('Task 1:Sub A', 'Task 1:Sub B'),
            $this->titlesForTask($result, $taskIds[0])
        );
        $subtaskIds = array_map(function ($row) {
            return (int) $row['subtask_id'];
        }, $this->rowsForTask($result, $taskIds[0]));
        sort($subtaskIds);
        $this->assertSame(array(1, 2), $subtaskIds);

        $plainRows = $this->rowsForTask($result, $taskIds[1]);
        $this->assertCount(1, $plainRows);
        $this->assertSame('Task 2', $plainRows[0]['task_title']);
        $this->assertNull($plainRows[0]['subtask_id']);
    }

    public function testDoneSubtasksAreSkippedAndAllDoneFallsBackToTheTask()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 2);
        $this->createSubtasks($taskIds[0], array(
            array('title' => 'Finished', 'status' => 2, 'position' => 0),
            array('title' => 'Open', 'status' => 0, 'position' => 1),
        ));
        $this->createSubtasks($taskIds[1], array(
            array('title' => 'All done', 'status' => 2, 'position' => 0),
        ));

        $result = $this->scheduler()->build($userId, $weekStart, true);

        $this->assertSame(array('Task 1:Open'), $this->titlesForTask($result, $taskIds[0]));
        $this->assertSame(array('Task 2'), $this->titlesForTask($result, $taskIds[1]));
    }

    public function testClosedSubtaskIsDisabledThenRemovedAfterRefresh()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 1);
        $subtaskIds = $this->createSubtasks($taskIds[0], array(
            array('title' => 'Sub', 'status' => 0, 'position' => 0),
        ));
        $this->scheduler()->build($userId, $weekStart, true);

        $this->container['db']->table('subtasks')->eq('id', $subtaskIds[0])->update(array('status' => 2));
        $disabled = $this->scheduler()->build($userId, $weekStart, false);
        $disabledRow = $this->rowsForTask($disabled, $taskIds[0]);
        $this->assertCount(1, $disabledRow);
        $this->assertSame('disabled', $disabledRow[0]['task_status']);
        $this->assertSame('Subtask closed', $disabledRow[0]['status_reason']);

        $refreshed = $this->scheduler()->build($userId, $weekStart, true);
        $refreshedRow = $this->rowsForTask($refreshed, $taskIds[0]);
        $this->assertCount(1, $refreshedRow);
        $this->assertSame('Task 1', $refreshedRow[0]['task_title']);
        $this->assertNull($refreshedRow[0]['subtask_id']);
    }

    public function testDeletedSubtaskIsRemovedFromThePlan()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 1);
        $subtaskIds = $this->createSubtasks($taskIds[0], array(
            array('title' => 'Sub', 'status' => 0, 'position' => 0),
        ));
        $this->scheduler()->build($userId, $weekStart, true);

        $this->container['db']->table('subtasks')->eq('id', $subtaskIds[0])->remove();
        $result = $this->scheduler()->build($userId, $weekStart, false);
        $rows = $this->rowsForTask($result, $taskIds[0]);
        $this->assertCount(1, $rows);
        $this->assertSame('removed', $rows[0]['task_status']);
        $this->assertSame('Subtask removed', $rows[0]['status_reason']);
    }

    public function testSubtasksArePlannedInSequence()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 1);
        $this->createSubtasks($taskIds[0], array(
            array('title' => 'Step 1', 'status' => 0, 'position' => 0),
            array('title' => 'Step 2', 'status' => 0, 'position' => 1),
            array('title' => 'Step 3', 'status' => 0, 'position' => 2),
            array('title' => 'Step 4', 'status' => 0, 'position' => 3),
        ));

        $result = $this->scheduler()->build($userId, $weekStart, true);
        $days = $this->subtaskDaysForTask($result, $taskIds[0]);

        $this->assertCount(4, $days);
        for ($index = 1; $index < count($days); $index++) {
            $this->assertGreaterThanOrEqual(
                $days[$index - 1],
                $days[$index],
                'Subtask '.$index.' must not be planned before subtask '.($index - 1)
            );
        }
    }

    public function testSubtaskSequenceIsPreservedWhenThresholdMovesTasks()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 1);
        $this->createSubtasks($taskIds[0], array(
            array('title' => 'Step 1', 'status' => 0, 'position' => 0),
            array('title' => 'Step 2', 'status' => 0, 'position' => 1),
            array('title' => 'Step 3', 'status' => 0, 'position' => 2),
        ));
        $this->timelineSettings()->save($userId, array(
            'hours_per_day' => 8,
            'min_time_per_task' => 4,
            'week_start' => $weekStart,
        ));

        $result = $this->scheduler()->build($userId, $weekStart, true);
        $days = $this->subtaskDaysForTask($result, $taskIds[0]);

        $this->assertNotEmpty($days);
        for ($index = 1; $index < count($days); $index++) {
            $this->assertGreaterThanOrEqual($days[$index - 1], $days[$index]);
        }
    }

    public function testSubtaskChainIsSpreadEvenlyAcrossTheWeek()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 3);
        $subtasks = array();
        for ($index = 0; $index < 7; $index++) {
            $subtasks[] = array('title' => 'Step '.($index + 1), 'status' => 0, 'position' => $index);
        }
        $this->createSubtasks($taskIds[0], $subtasks);

        $result = $this->scheduler()->build($userId, $weekStart, true);
        $rows = $this->scheduledRows($result);
        $this->assertCount(9, $rows);

        $counts = array(1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0);
        foreach ($rows as $row) {
            $counts[(int) $row['scheduled_day']]++;
        }
        $this->assertLessThanOrEqual(1, max($counts) - min($counts), 'Days should stay balanced: '.json_encode($counts));

        $days = $this->subtaskDaysForTask($result, $taskIds[0]);
        $this->assertCount(7, $days);
        for ($index = 1; $index < count($days); $index++) {
            $this->assertGreaterThanOrEqual($days[$index - 1], $days[$index]);
        }
    }

    public function testHigherPriorityWorkIsPlannedEarlier()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 2);
        // Equal creation dates so the priority is what decides the order.
        $this->container['db']->table('tasks')->eq('id', $taskIds[0])->update(array('priority' => 0, 'date_creation' => 5000));
        $this->container['db']->table('tasks')->eq('id', $taskIds[1])->update(array('priority' => 3, 'date_creation' => 5000));
        $this->createSubtasks($taskIds[1], array(
            array('title' => 'Step 1', 'status' => 0, 'position' => 0),
            array('title' => 'Step 2', 'status' => 0, 'position' => 1),
            array('title' => 'Step 3', 'status' => 0, 'position' => 2),
            array('title' => 'Step 4', 'status' => 0, 'position' => 3),
        ));

        $result = $this->scheduler()->build($userId, $weekStart, true);

        $highDays = $this->subtaskDaysForTask($result, $taskIds[1]);
        $this->assertCount(4, $highDays);
        for ($index = 1; $index < count($highDays); $index++) {
            $this->assertGreaterThanOrEqual($highDays[$index - 1], $highDays[$index]);
        }

        $lowRows = $this->rowsForTask($result, $taskIds[0]);
        $this->assertCount(1, $lowRows);
        $lowDay = (int) $lowRows[0]['scheduled_day'];

        $this->assertLessThan($lowDay, min($highDays), 'High-priority work should start before the low-priority task');
        $this->assertLessThanOrEqual($lowDay, max($highDays), 'High-priority work should not finish after the low-priority task');
    }

    public function testSnapshotStoresTaskAndSubtaskPriority()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 2);
        $this->container['db']->table('tasks')->eq('id', $taskIds[0])->update(array('priority' => 3));
        $this->container['db']->table('tasks')->eq('id', $taskIds[1])->update(array('priority' => 1));
        $this->createSubtasks($taskIds[0], array(
            array('title' => 'Sub', 'status' => 0, 'position' => 0),
        ));

        $result = $this->scheduler()->build($userId, $weekStart, true);

        $highRows = $this->rowsForTask($result, $taskIds[0]);
        $this->assertCount(1, $highRows);
        $this->assertSame('Task 1:Sub', $highRows[0]['task_title']);
        $this->assertSame(3, (int) $highRows[0]['priority']);

        $lowRows = $this->rowsForTask($result, $taskIds[1]);
        $this->assertCount(1, $lowRows);
        $this->assertSame(1, (int) $lowRows[0]['priority']);
    }

    public function testTasksInACellAreOrderedByPriorityDescending()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $groupModel = new TimelineGroupModel($this->container);
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 4);
        $priorities = array(0, 1, 3, 2);
        foreach ($taskIds as $index => $taskId) {
            $this->container['db']->table('tasks')->eq('id', $taskId)->update(array(
                'priority' => $priorities[$index],
                'date_creation' => 5000 + $index,
                'date_started' => $weekStart + 4 * 86400,
            ));
        }

        $result = $this->scheduler()->build($userId, $weekStart, true);

        $this->assertCount(4, $result['days'][5]);
        $ordered = array_map(function ($row) {
            return (int) $row['priority'];
        }, $result['days'][5]);
        $this->assertSame(array(3, 2, 1, 0), $ordered, 'Within one cell the highest priority must come first');
    }

    private function scheduledTasks(array $result)
    {
        $tasks = array();
        foreach (array_merge($result['days'][1], $result['days'][2], $result['days'][3], $result['days'][4], $result['days'][5]) as $task) {
            $tasks[(int) $task['task_id']] = $task;
        }
        return $tasks;
    }

    private function scheduledRows(array $result)
    {
        return array_merge(
            $result['days'][1],
            $result['days'][2],
            $result['days'][3],
            $result['days'][4],
            $result['days'][5]
        );
    }

    private function rowsForTask(array $result, $taskId)
    {
        return array_values(array_filter($this->scheduledRows($result), function ($row) use ($taskId) {
            return (int) $row['task_id'] === (int) $taskId;
        }));
    }

    private function titlesForTask(array $result, $taskId)
    {
        $titles = array_map(function ($row) {
            return $row['task_title'];
        }, $this->rowsForTask($result, $taskId));
        sort($titles);
        return $titles;
    }

    private function subtaskDaysForTask(array $result, $taskId)
    {
        $rows = $this->rowsForTask($result, $taskId);
        usort($rows, function ($left, $right) {
            return (int) $left['subtask_id'] - (int) $right['subtask_id'];
        });
        return array_map(function ($row) {
            return (int) $row['scheduled_day'];
        }, $rows);
    }

    private function createSubtasks($taskId, array $subtasks)
    {
        $subtaskIds = array();
        foreach ($subtasks as $subtask) {
            $subtaskIds[] = $this->container['db']->table('subtasks')->insert(array(
                'title' => $subtask['title'],
                'status' => isset($subtask['status']) ? (int) $subtask['status'] : 0,
                'time_estimated' => 0,
                'time_spent' => 0,
                'task_id' => (int) $taskId,
                'user_id' => 1,
                'position' => isset($subtask['position']) ? (int) $subtask['position'] : 0,
            ));
        }
        return $subtaskIds;
    }

    public function testSavesMultipleProjectAlternativesAndSeparatesGroups()
    {
        $userId = 1;
        $projectIds = $this->createProjects($userId, 2);
        $groupModel = new TimelineGroupModel($this->container);
        $filterModel = new TimelineGroupFilterModel($this->container);
        $saved = $groupModel->save($userId, array(
            array('name' => 'Alternatives', 'hours_per_day' => 8, 'filters' => array(
                array('project_id' => $projectIds[0], 'category_id' => 0, 'column_id' => 0, 'tag_id' => 0),
                array('project_id' => $projectIds[1], 'category_id' => 0, 'column_id' => 0, 'tag_id' => 0),
            )),
            array('name' => 'Second group', 'hours_per_day' => 8, 'filters' => array(
                array('project_id' => $projectIds[0]),
            )),
        ));

        $firstId = (int) $saved[0]['id'];
        $secondId = (int) $saved[1]['id'];
        $filterModel->save($userId, $firstId, $saved[0]['filters']);
        $filterModel->save($userId, $secondId, $saved[1]['filters']);

        $this->assertCount(2, $filterModel->getByUserAndGroup($userId, $firstId));
        $this->assertCount(1, $filterModel->getByUserAndGroup($userId, $secondId));
        $this->assertEquals($projectIds[0], (int) $filterModel->getByUserAndGroup($userId, $firstId)[0]['project_id']);
        $this->assertEquals($projectIds[1], (int) $filterModel->getByUserAndGroup($userId, $firstId)[1]['project_id']);

        $this->createTasks($userId, $projectIds[0], 2);
        $this->createTasks($userId, $projectIds[1], 1);
        $groups = $groupModel->getAllByUser($userId);
        foreach ($groups as $index => $group) {
            $groups[$index]['filters'] = $filterModel->getByUserAndGroup($userId, $group['id']);
        }

        $finder = new TaskFinder($this->container);
        $this->assertCount(3, $finder->find($userId, $groups[0]));
        $this->assertCount(2, $finder->find($userId, $groups[1]));
    }

    public function testGroupRemovalCleansUpItsAlternatives()
    {
        $userId = 1;
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel = new TimelineGroupModel($this->container);
        $filterModel = new TimelineGroupFilterModel($this->container);
        $saved = $groupModel->save($userId, array(
            array('name' => 'Remove me', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $groupId = (int) $saved[0]['id'];
        $filterModel->save($userId, $groupId, $saved[0]['filters']);

        $filterModel->removeByUserAndGroup($userId, $groupId);
        $groupModel->remove($userId, $groupId);

        $this->assertEmpty($filterModel->getByUserAndGroup($userId, $groupId));
        $this->assertEmpty($groupModel->getAllByUser($userId));
    }

    public function testThresholdMoveRespectsMinimumScheduledDay()
    {
        $userId = 1;
        $weekStart = $this->scheduler()->getWeekStart();
        $projectId = $this->createProjects($userId, 1)[0];
        $groupModel = new TimelineGroupModel($this->container);
        $groupModel->save($userId, array(
            array('name' => 'Group', 'hours_per_day' => 8, 'filters' => array(array('project_id' => $projectId))),
        ));
        $taskIds = $this->createTasks($userId, $projectId, 5);
        foreach ($taskIds as $index => $taskId) {
            $this->container['db']->table('tasks')->eq('id', $taskId)->update(array(
                'date_started' => $weekStart + 4 * 86400,
            ));
        }
        $this->timelineSettings()->save($userId, array(
            'hours_per_day' => 8,
            'min_time_per_task' => 8,
            'week_start' => $weekStart,
        ));

        $result = $this->scheduler()->build($userId, $weekStart, true);
        $scheduled = $this->scheduledTasks($result);

        $this->assertCount(1, $scheduled);
        foreach ($scheduled as $task) {
            $this->assertSame(5, (int) $task['scheduled_day']);
        }
    }

    public function testCategoryAndTagFiltersRequireBothWhenBothSet()
    {
        $userId = 1;
        $projectId = $this->createProjects($userId, 1)[0];
        $columnId = $this->container['db']->table('columns')->insert(array(
            'title' => 'Timeline category tag column',
            'position' => 1,
            'project_id' => $projectId,
        ));
        $categoryId = $this->container['db']->table('project_has_categories')->insert(array(
            'project_id' => $projectId,
            'name' => 'Only category',
        ));
        $tagModel = new TagModel($this->container);
        $tagId = $tagModel->create($projectId, 'Only tag');

        $taskCreationModel = new TaskCreationModel($this->container);
        $bothTask = $taskCreationModel->create(array(
            'title' => 'Both task',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'owner_id' => $userId,
            'category_id' => $categoryId,
        ));
        $categoryOnlyTask = $taskCreationModel->create(array(
            'title' => 'Category only task',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'owner_id' => $userId,
            'category_id' => $categoryId,
        ));
        $tagOnlyTask = $taskCreationModel->create(array(
            'title' => 'Tag only task',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'owner_id' => $userId,
            'category_id' => 0,
        ));
        $taskTagModel = new TaskTagModel($this->container);
        $taskTagModel->associateTag($bothTask, $tagId);
        $taskTagModel->associateTag($tagOnlyTask, $tagId);

        $groupModel = new TimelineGroupModel($this->container);
        $filterModel = new TimelineGroupFilterModel($this->container);
        $saved = $groupModel->save($userId, array(
            array('name' => 'Both filters', 'hours_per_day' => 8, 'filters' => array(array(
                'project_id' => $projectId,
                'category_ids' => array($categoryId),
                'tag_ids' => array($tagId),
            ))),
        ));
        $filterModel->save($userId, (int) $saved[0]['id'], $saved[0]['filters']);
        $groups = $groupModel->getAllByUser($userId);
        foreach ($groups as $index => $group) {
            $groups[$index]['filters'] = $filterModel->getByUserAndGroup($userId, $group['id']);
        }

        $finder = new TaskFinder($this->container);
        $titles = array_column($finder->find($userId, $groups[0]), 'title');
        $this->assertSame(array('Both task'), $titles);
        $this->assertNotContains('Category only task', $titles);
        $this->assertNotContains('Tag only task', $titles);
    }

    private function scheduler()
    {
        return new TimelineScheduler($this->container);
    }

    private function scheduledDayForTask(array $result, $taskId)
    {
        foreach ($result['days'] as $day => $tasks) {
            foreach ($tasks as $task) {
                if ((int) $task['task_id'] === (int) $taskId) {
                    return (int) $day;
                }
            }
        }
        return 0;
    }

    private function createProjects($ownerId, $count)
    {
        $this->createUser($ownerId);
        $projectIds = array();
        for ($i = 1; $i <= $count; $i++) {
            $projectIds[] = (new ProjectModel($this->container))->create(
                array('name' => 'Timeline project '.$i),
                $ownerId,
                true
            );
        }
        return $projectIds;
    }

    private function createTasks($ownerId, $projectId, $count)
    {
        $this->createUser($ownerId);
        $columnId = $this->container['db']->table('columns')->insert(array(
            'title' => 'Timeline Todo '.$projectId, 'position' => 1, 'project_id' => $projectId,
        ));
        $taskIds = array();
        $taskCreationModel = new TaskCreationModel($this->container);
        for ($i = 1; $i <= $count; $i++) {
            $taskId = $taskCreationModel->create(array(
                'title' => 'Task '.$i,
                'project_id' => $projectId,
                'column_id' => $columnId,
                'owner_id' => $ownerId,
                'date_creation' => 1000 + $i,
                'date_modification' => 2000 - $i,
            ));
            $this->container['db']->table('tasks')->eq('id', $taskId)->update(array(
                'date_creation' => 1000 + $i,
                'date_modification' => 2000 - $i,
                'is_active' => 1,
            ));
            $taskIds[] = $taskId;
        }
        return $taskIds;
    }

    private function createUser($userId)
    {
        if ($this->container['db']->table('users')->eq('id', $userId)->exists()) {
            return;
        }
        $this->container['db']->table('users')->insert(array(
            'id' => $userId,
            'username' => 'timeline-test-user-'.$userId,
            'password' => 'x',
            'is_active' => 1,
            'is_admin' => 0,
            'is_project_admin' => 0,
            'email' => 'timeline-test-'.$userId.'@example.test',
        ));
    }
}
