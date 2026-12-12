<?php

require '/var/www/app/vendor/autoload.php';

$dbPath = '/tmp/weeklytimeline_smoke.sqlite';
@unlink($dbPath);

$pdo = new PDO('sqlite:'.$dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$pdo->exec('CREATE TABLE weekly_timeline_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    name TEXT NOT NULL,
    project_name TEXT DEFAULT NULL,
    label_name TEXT DEFAULT NULL,
    tag_name TEXT DEFAULT NULL,
    column_name TEXT DEFAULT NULL,
    hours_per_day REAL NOT NULL DEFAULT 8,
    UNIQUE(user_id, position)
)');
$pdo->exec("INSERT INTO projects(name) VALUES ('Old project')");
$pdo->exec("INSERT INTO weekly_timeline_groups(user_id, position, name, project_name, hours_per_day) VALUES (1, 0, 'Legacy group', 'Old project', 8)");

require '/var/www/app/plugins/WeeklyTimeline/Schema/Sqlite.php';
\Kanboard\Plugin\WeeklyTimeline\Schema\version_1($pdo);
\Kanboard\Plugin\WeeklyTimeline\Schema\version_2($pdo);
\Kanboard\Plugin\WeeklyTimeline\Schema\version_3($pdo);
\Kanboard\Plugin\WeeklyTimeline\Schema\version_4($pdo);
\Kanboard\Plugin\WeeklyTimeline\Schema\version_5($pdo);
\Kanboard\Plugin\WeeklyTimeline\Schema\version_6($pdo);
\Kanboard\Plugin\WeeklyTimeline\Schema\version_7($pdo);
\Kanboard\Plugin\WeeklyTimeline\Schema\version_8($pdo);

// Seed a v8 snapshot so the v9 table rebuild can be checked for data loss.
$pdo->exec("INSERT INTO weekly_timeline_snapshots
    (user_id, group_id, week_start, task_id, scheduled_day, day_position, task_title, project_name)
    VALUES (1, 1, 900, 7, 1, 0, 'Legacy task', 'Old project')");
\Kanboard\Plugin\WeeklyTimeline\Schema\version_9($pdo);
\Kanboard\Plugin\WeeklyTimeline\Schema\version_10($pdo);
require '/var/www/app/plugins/WeeklyTimeline/Model/TimelineGroupModel.php';

$snapshotColumns = $pdo->query('PRAGMA table_info(weekly_timeline_snapshots)')->fetchAll(PDO::FETCH_COLUMN, 1);
if (! in_array('subtask_id', $snapshotColumns, true)) {
    throw new RuntimeException('Subtask column migration failed: '.json_encode($snapshotColumns));
}
if (! in_array('priority', $snapshotColumns, true)) {
    throw new RuntimeException('Priority column migration failed: '.json_encode($snapshotColumns));
}
$legacy = $pdo->query("SELECT task_title, subtask_id FROM weekly_timeline_snapshots WHERE week_start = 900")->fetch(PDO::FETCH_ASSOC);
if ($legacy === false || $legacy['task_title'] !== 'Legacy task' || $legacy['subtask_id'] !== null) {
    throw new RuntimeException('Snapshot data lost during subtask migration: '.json_encode($legacy));
}

// Multiple subtasks of the same task must be storable side by side.
$pdo->exec("INSERT INTO weekly_timeline_snapshots
    (user_id, group_id, week_start, task_id, subtask_id, scheduled_day, day_position, task_title, project_name)
    VALUES (1, 1, 100, 1, 10, 1, 0, 'Task:Sub A', 'Old project')");
$pdo->exec("INSERT INTO weekly_timeline_snapshots
    (user_id, group_id, week_start, task_id, subtask_id, scheduled_day, day_position, task_title, project_name)
    VALUES (1, 1, 100, 1, 11, 2, 0, 'Task:Sub B', 'Old project')");
$subtaskRows = $pdo->query('SELECT COUNT(*) FROM weekly_timeline_snapshots WHERE task_id = 1')->fetchColumn();
if ((int) $subtaskRows !== 2) {
    throw new RuntimeException('Sibling subtask snapshots were rejected: '.$subtaskRows);
}

// The priority column defaults to 0 and accepts the Kanboard levels.
$defaultPriority = $pdo->query('SELECT priority FROM weekly_timeline_snapshots WHERE task_id = 1 LIMIT 1')->fetchColumn();
if ((int) $defaultPriority !== 0) {
    throw new RuntimeException('Priority default should be 0: '.$defaultPriority);
}
$pdo->exec("INSERT INTO weekly_timeline_snapshots
    (user_id, group_id, week_start, task_id, priority, scheduled_day, day_position, task_title, project_name)
    VALUES (1, 1, 100, 2, 3, 3, 0, 'High priority task', 'Old project')");
$storedPriority = $pdo->query('SELECT priority FROM weekly_timeline_snapshots WHERE task_id = 2')->fetchColumn();
if ((int) $storedPriority !== 3) {
    throw new RuntimeException('Priority column not stored: '.$storedPriority);
}

$migrated = $pdo->query('SELECT group_id, project_id FROM weekly_timeline_group_filters')->fetchAll(PDO::FETCH_ASSOC);
if (count($migrated) !== 1 || (int) $migrated[0]['group_id'] !== 1 || (int) $migrated[0]['project_id'] !== 1) {
    throw new RuntimeException('Legacy migration failed: '.json_encode($migrated));
}

$container = new Pimple\Container(array(
    'db' => new PicoDb\Database(array(
        'driver' => 'sqlite',
        'filename' => $dbPath,
        'wal_mode' => false,
    )),
));
$groupModel = new Kanboard\Plugin\WeeklyTimeline\Model\TimelineGroupModel($container);
$saved = $groupModel->save(1, array(
    array('id' => 1, 'name' => 'First', 'hours_per_day' => 8, 'filters' => array(array('project_id' => 1))),
    array('name' => 'Second', 'hours_per_day' => 8, 'filters' => array(array('project_id' => 1))),
    array('name' => 'Third', 'hours_per_day' => 8, 'filters' => array(array('project_id' => 1))),
));
if (count($saved) !== 3 || (int) $saved[0]['id'] !== 1) {
    throw new RuntimeException('Group save failed');
}

$groups = $pdo->query('SELECT name FROM weekly_timeline_groups WHERE user_id=1 ORDER BY position')->fetchAll(PDO::FETCH_COLUMN);
if ($groups !== array('First', 'Second', 'Third')) {
    throw new RuntimeException('Group ordering failed: '.json_encode($groups));
}

$groupModel->save(1, array(
    array('id' => 3, 'name' => 'Third', 'hours_per_day' => 8),
    array('id' => 1, 'name' => 'First', 'hours_per_day' => 8),
    array('id' => 2, 'name' => 'Second', 'hours_per_day' => 8),
));
$groups = $pdo->query('SELECT name FROM weekly_timeline_groups WHERE user_id=1 ORDER BY position')->fetchAll(PDO::FETCH_COLUMN);
if ($groups !== array('Third', 'First', 'Second')) {
    throw new RuntimeException('Group swap failed: '.json_encode($groups));
}

echo "WeeklyTimeline SQLite smoke test passed\n";
@unlink($dbPath);
