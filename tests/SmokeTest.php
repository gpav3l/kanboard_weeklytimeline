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
require '/var/www/app/plugins/WeeklyTimeline/Model/TimelineGroupModel.php';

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
