<?php

namespace Kanboard\Plugin\WeeklyTimeline\Schema;

use PDO;

const VERSION = 10;

function version_1(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_settings (
        user_id INTEGER PRIMARY KEY,
        hours_per_day NUMERIC(10,2) NOT NULL DEFAULT 8,
        week_start INTEGER NOT NULL,
        show_week SMALLINT NOT NULL DEFAULT 0,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_groups (
        id SERIAL PRIMARY KEY,
        user_id INTEGER NOT NULL,
        position INTEGER NOT NULL DEFAULT 0,
        name VARCHAR(255) NOT NULL,
        project_name VARCHAR(255) DEFAULT NULL,
        label_name VARCHAR(255) DEFAULT NULL,
        tag_name VARCHAR(255) DEFAULT NULL,
        column_name VARCHAR(255) DEFAULT NULL,
        hours_per_day NUMERIC(10,2) NOT NULL DEFAULT 8,
        UNIQUE(user_id, position),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_groups_user_idx ON weekly_timeline_groups(user_id, position)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_snapshots (
        id SERIAL PRIMARY KEY,
        user_id INTEGER NOT NULL,
        group_id INTEGER NOT NULL,
        week_start INTEGER NOT NULL,
        task_id INTEGER NOT NULL,
        scheduled_day SMALLINT NOT NULL,
        day_position INTEGER NOT NULL,
        task_title TEXT NOT NULL,
        project_name VARCHAR(255) NOT NULL,
        column_name VARCHAR(255) DEFAULT NULL,
        color_id VARCHAR(50) DEFAULT NULL,
        tag_names TEXT DEFAULT NULL,
        time_estimated NUMERIC DEFAULT 0,
        task_status VARCHAR(20) NOT NULL DEFAULT \'active\',
        UNIQUE(user_id, group_id, week_start, task_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(group_id) REFERENCES weekly_timeline_groups(id) ON DELETE CASCADE,
        FOREIGN KEY(task_id) REFERENCES tasks(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_snapshots_user_week_idx ON weekly_timeline_snapshots(user_id, week_start, scheduled_day, day_position)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_snapshots_task_idx ON weekly_timeline_snapshots(task_id)');
}

function version_2(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_group_filters (
        id SERIAL PRIMARY KEY,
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
    $pdo->exec('DROP INDEX IF EXISTS weekly_timeline_group_filters_task_idx');
    $columns = array('category_ids', 'tag_ids', 'included_column_ids', 'excluded_column_ids');
    foreach ($columns as $column) {
        $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD COLUMN IF NOT EXISTS '.$column.' TEXT NULL');
    }
    $pdo->exec('UPDATE weekly_timeline_group_filters SET category_ids = category_id::text, tag_ids = tag_id::text, included_column_ids = column_id::text, excluded_column_ids = NULL');
    $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP COLUMN category_id, DROP COLUMN column_id, DROP COLUMN tag_id');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_group_filters_project_idx ON weekly_timeline_group_filters(project_id)');
}

function version_4(PDO $pdo)
{
    $columns = array('category_names', 'tag_names', 'included_column_names', 'excluded_column_names');
    foreach ($columns as $column) {
        $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD COLUMN IF NOT EXISTS '.$column.' TEXT NULL');
    }
}

function version_5(PDO $pdo)
{
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD COLUMN IF NOT EXISTS time_estimated NUMERIC DEFAULT 0');
}

function version_6(PDO $pdo)
{
    $pdo->exec('ALTER TABLE weekly_timeline_settings ADD COLUMN IF NOT EXISTS min_time_per_task NUMERIC(10,2) NOT NULL DEFAULT 0');
}

function version_7(PDO $pdo)
{
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots DROP CONSTRAINT IF EXISTS weekly_timeline_snapshots_user_group_id_task_id_key');
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots DROP CONSTRAINT IF EXISTS weekly_timeline_snapshots_unique');
    $pdo->exec('DELETE FROM weekly_timeline_snapshots WHERE id NOT IN (
        SELECT MIN(id) FROM weekly_timeline_snapshots
        GROUP BY user_id, group_id, week_start, task_id
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS weekly_timeline_snapshots_unique ON weekly_timeline_snapshots(user_id, group_id, week_start, task_id)');
}

function version_8(PDO $pdo)
{
    $pdo->exec('ALTER TABLE weekly_timeline_settings DROP COLUMN IF EXISTS show_week');
}

function version_9(PDO $pdo)
{
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD COLUMN IF NOT EXISTS subtask_id INTEGER DEFAULT NULL');
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots DROP CONSTRAINT IF EXISTS weekly_timeline_snapshots_unique');
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots DROP CONSTRAINT IF EXISTS weekly_timeline_snapshots_user_group_id_task_id_key');
    $pdo->exec('DROP INDEX IF EXISTS weekly_timeline_snapshots_unique');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS weekly_timeline_snapshots_unique ON weekly_timeline_snapshots(user_id, group_id, week_start, task_id, subtask_id)');
}

function version_10(PDO $pdo)
{
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD COLUMN IF NOT EXISTS priority INTEGER NOT NULL DEFAULT 0');
}
