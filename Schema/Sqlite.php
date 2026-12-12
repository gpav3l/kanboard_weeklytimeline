<?php

namespace Kanboard\Plugin\WeeklyTimeline\Schema;

use PDO;

const VERSION = 10;

function version_1(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_settings (
        user_id INTEGER PRIMARY KEY,
        hours_per_day REAL NOT NULL DEFAULT 8,
        week_start INTEGER NOT NULL,
        show_week INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_groups (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        position INTEGER NOT NULL DEFAULT 0,
        name TEXT NOT NULL,
        project_name TEXT DEFAULT NULL,
        label_name TEXT DEFAULT NULL,
        tag_name TEXT DEFAULT NULL,
        column_name TEXT DEFAULT NULL,
        hours_per_day REAL NOT NULL DEFAULT 8,
        UNIQUE(user_id, position),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        group_id INTEGER NOT NULL,
        week_start INTEGER NOT NULL,
        task_id INTEGER NOT NULL,
        scheduled_day INTEGER NOT NULL,
        day_position INTEGER NOT NULL,
        task_title TEXT NOT NULL,
        project_name TEXT NOT NULL,
        column_name TEXT DEFAULT NULL,
        color_id TEXT DEFAULT NULL,
        tag_names TEXT DEFAULT NULL,
        time_estimated NUMERIC DEFAULT 0,
        task_status TEXT NOT NULL DEFAULT \'active\',
        UNIQUE(user_id, group_id, task_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(group_id) REFERENCES weekly_timeline_groups(id) ON DELETE CASCADE,
        FOREIGN KEY(task_id) REFERENCES tasks(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_groups_user_idx ON weekly_timeline_groups(user_id, position)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_snapshots_user_week_idx ON weekly_timeline_snapshots(user_id, week_start, scheduled_day, day_position)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_snapshots_task_idx ON weekly_timeline_snapshots(task_id)');
}

function version_2(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_group_filters (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        group_id INTEGER NOT NULL,
        position INTEGER NOT NULL DEFAULT 0,
        project_id INTEGER NOT NULL,
        category_id INTEGER DEFAULT NULL,
        column_id INTEGER DEFAULT NULL,
        tag_id INTEGER DEFAULT NULL,
        UNIQUE(user_id, group_id, position),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(group_id) REFERENCES weekly_timeline_groups(id) ON DELETE CASCADE,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');

    $pdo->exec('INSERT INTO weekly_timeline_group_filters
        (user_id, group_id, position, project_id, category_id, column_id, tag_id)
        SELECT g.user_id, g.id, 0, p.id, NULL, NULL, NULL
        FROM weekly_timeline_groups g
        LEFT JOIN projects p ON p.name = g.project_name
        WHERE p.id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM weekly_timeline_group_filters f
            WHERE f.group_id = g.id
        )');

    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_group_filters_group_idx ON weekly_timeline_group_filters(group_id, position)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_group_filters_task_idx ON weekly_timeline_group_filters(project_id, category_id, column_id, tag_id)');
}

function version_3(PDO $pdo)
{
    $indexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'weekly_timeline_group_filters'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($indexes as $index) {
        if ($index !== 'sqlite_autoindex_weekly_timeline_group_filters_1') {
            $pdo->exec('DROP INDEX IF EXISTS '.$index);
        }
    }
    $columns = array('category_ids', 'tag_ids', 'included_column_ids', 'excluded_column_ids');
    foreach ($columns as $column) {
        $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD COLUMN '.$column.' TEXT DEFAULT NULL');
    }
    $pdo->exec('UPDATE weekly_timeline_group_filters SET category_ids = category_id, tag_ids = tag_id, included_column_ids = column_id, excluded_column_ids = NULL');
    $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP COLUMN category_id');
    $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP COLUMN column_id');
    $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP COLUMN tag_id');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_group_filters_group_idx ON weekly_timeline_group_filters(group_id, position)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_group_filters_project_idx ON weekly_timeline_group_filters(project_id)');
}

function version_4(PDO $pdo)
{
    $columns = array('category_names', 'tag_names', 'included_column_names', 'excluded_column_names');
    foreach ($columns as $column) {
        $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD COLUMN '.$column.' TEXT DEFAULT NULL');
    }
}

function version_5(PDO $pdo)
{
    $columns = $pdo->query('PRAGMA table_info(weekly_timeline_snapshots)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('time_estimated', $columns, true)) {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD COLUMN time_estimated NUMERIC DEFAULT 0');
    }
}

function version_6(PDO $pdo)
{
    $columns = $pdo->query('PRAGMA table_info(weekly_timeline_settings)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (! in_array('min_time_per_task', $columns, true)) {
        $pdo->exec('ALTER TABLE weekly_timeline_settings ADD COLUMN min_time_per_task REAL NOT NULL DEFAULT 0');
    }
}

function version_7(PDO $pdo)
{
    $indexes = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'weekly_timeline_snapshots' AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $indexes = array_filter($indexes, function ($index) {
        return stripos($index, 'weekly_timeline_snapshots_user_week_idx') === false
            && stripos($index, 'weekly_timeline_snapshots_task_idx') === false;
    });
    $columns = $pdo->query('PRAGMA table_info(weekly_timeline_snapshots)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (! in_array('user_id', $columns, true) || ! in_array('group_id', $columns, true) || ! in_array('week_start', $columns, true) || ! in_array('task_id', $columns, true)) {
        return;
    }

    $columns = array();
    foreach ($pdo->query('PRAGMA table_info(weekly_timeline_snapshots)')->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $columns[] = $column['name'];
    }
    $columnList = implode(', ', array_map(function ($column) use ($pdo) {
        return '"'.str_replace('"', '""', $column).'"';
    }, $columns));
    $columnListWithoutId = implode(', ', array_map(function ($column) use ($pdo) {
        return '"'.str_replace('"', '""', $column).'"';
    }, array_diff($columns, array('id'))));

    $startedTransaction = $pdo->inTransaction();
    if (! $startedTransaction) {
        $pdo->exec('BEGIN IMMEDIATE');
    }
    try {
        $pdo->exec('DROP INDEX IF EXISTS weekly_timeline_snapshots_user_week_idx');
        $pdo->exec('DROP INDEX IF EXISTS weekly_timeline_snapshots_task_idx');
        $pdo->exec('CREATE TABLE weekly_timeline_snapshots_migrated (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            group_id INTEGER NOT NULL,
            week_start INTEGER NOT NULL,
            task_id INTEGER NOT NULL,
            scheduled_day INTEGER NOT NULL,
            day_position INTEGER NOT NULL,
            task_title TEXT NOT NULL,
            project_name TEXT NOT NULL,
            column_name TEXT DEFAULT NULL,
            color_id TEXT DEFAULT NULL,
            tag_names TEXT DEFAULT NULL,
            time_estimated NUMERIC DEFAULT 0,
            task_status TEXT NOT NULL DEFAULT \'active\',
            UNIQUE(user_id, group_id, week_start, task_id),
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(group_id) REFERENCES weekly_timeline_groups(id) ON DELETE CASCADE,
            FOREIGN KEY(task_id) REFERENCES tasks(id) ON DELETE CASCADE
        )');
        $pdo->exec('INSERT INTO weekly_timeline_snapshots_migrated ('.$columnListWithoutId.')
            SELECT '.$columnListWithoutId.' FROM weekly_timeline_snapshots
            WHERE id IN (
                SELECT MIN(id) FROM weekly_timeline_snapshots
                GROUP BY user_id, group_id, week_start, task_id
            )');
        $pdo->exec('DROP TABLE weekly_timeline_snapshots');
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots_migrated RENAME TO weekly_timeline_snapshots');
        $pdo->exec('CREATE INDEX weekly_timeline_snapshots_user_week_idx ON weekly_timeline_snapshots(user_id, week_start, scheduled_day, day_position)');
        $pdo->exec('CREATE INDEX weekly_timeline_snapshots_task_idx ON weekly_timeline_snapshots(task_id)');
        foreach ($indexes as $index) {
            $pdo->exec($index);
        }
        if (! $startedTransaction) {
            $pdo->exec('COMMIT');
        }
    } catch (\Exception $e) {
        if (! $startedTransaction) {
            $pdo->exec('ROLLBACK');
        }
        throw $e;
    }
}

function version_8(PDO $pdo)
{
    $columns = $pdo->query('PRAGMA table_info(weekly_timeline_settings)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (in_array('show_week', $columns, true)) {
        $pdo->exec('ALTER TABLE weekly_timeline_settings DROP COLUMN show_week');
    }
}

function version_9(PDO $pdo)
{
    $columns = $pdo->query('PRAGMA table_info(weekly_timeline_snapshots)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (in_array('subtask_id', $columns, true)) {
        return;
    }

    $indexes = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'weekly_timeline_snapshots' AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $indexes = array_filter($indexes, function ($index) {
        return stripos($index, 'weekly_timeline_snapshots_user_week_idx') === false
            && stripos($index, 'weekly_timeline_snapshots_task_idx') === false;
    });

    $columns = array();
    foreach ($pdo->query('PRAGMA table_info(weekly_timeline_snapshots)')->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $columns[] = $column['name'];
    }
    $columnListWithoutId = implode(', ', array_map(function ($column) use ($pdo) {
        return '"'.str_replace('"', '""', $column).'"';
    }, array_diff($columns, array('id'))));

    $startedTransaction = $pdo->inTransaction();
    if (! $startedTransaction) {
        $pdo->exec('BEGIN IMMEDIATE');
    }
    try {
        $pdo->exec('DROP INDEX IF EXISTS weekly_timeline_snapshots_user_week_idx');
        $pdo->exec('DROP INDEX IF EXISTS weekly_timeline_snapshots_task_idx');
        $pdo->exec('CREATE TABLE weekly_timeline_snapshots_migrated (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            group_id INTEGER NOT NULL,
            week_start INTEGER NOT NULL,
            task_id INTEGER NOT NULL,
            subtask_id INTEGER DEFAULT NULL,
            scheduled_day INTEGER NOT NULL,
            day_position INTEGER NOT NULL,
            task_title TEXT NOT NULL,
            project_name TEXT NOT NULL,
            column_name TEXT DEFAULT NULL,
            color_id TEXT DEFAULT NULL,
            tag_names TEXT DEFAULT NULL,
            time_estimated NUMERIC DEFAULT 0,
            task_status TEXT NOT NULL DEFAULT \'active\',
            UNIQUE(user_id, group_id, week_start, task_id, subtask_id),
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(group_id) REFERENCES weekly_timeline_groups(id) ON DELETE CASCADE,
            FOREIGN KEY(task_id) REFERENCES tasks(id) ON DELETE CASCADE
        )');
        $pdo->exec('INSERT INTO weekly_timeline_snapshots_migrated ('.$columnListWithoutId.')
            SELECT '.$columnListWithoutId.' FROM weekly_timeline_snapshots');
        $pdo->exec('DROP TABLE weekly_timeline_snapshots');
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots_migrated RENAME TO weekly_timeline_snapshots');
        $pdo->exec('CREATE INDEX weekly_timeline_snapshots_user_week_idx ON weekly_timeline_snapshots(user_id, week_start, scheduled_day, day_position)');
        $pdo->exec('CREATE INDEX weekly_timeline_snapshots_task_idx ON weekly_timeline_snapshots(task_id)');
        foreach ($indexes as $index) {
            $pdo->exec($index);
        }
        if (! $startedTransaction) {
            $pdo->exec('COMMIT');
        }
    } catch (\Exception $e) {
        if (! $startedTransaction) {
            $pdo->exec('ROLLBACK');
        }
        throw $e;
    }
}

function version_10(PDO $pdo)
{
    $columns = $pdo->query('PRAGMA table_info(weekly_timeline_snapshots)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (! in_array('priority', $columns, true)) {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD COLUMN priority INTEGER NOT NULL DEFAULT 0');
    }
}
