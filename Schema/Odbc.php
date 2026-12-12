<?php

namespace Kanboard\Plugin\WeeklyTimeline\Schema;

use PDO;
use PDOException;

const VERSION = 10;

function version_1(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_settings (
        user_id INT NOT NULL PRIMARY KEY,
        hours_per_day DECIMAL(10,2) NOT NULL DEFAULT 8,
        week_start INT NOT NULL,
        show_week TINYINT NOT NULL DEFAULT 0
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_groups (
        id INT IDENTITY(1,1) PRIMARY KEY,
        user_id INT NOT NULL,
        position INT NOT NULL DEFAULT 0,
        name NVARCHAR(255) NOT NULL,
        project_name NVARCHAR(255) NULL,
        label_name NVARCHAR(255) NULL,
        tag_name NVARCHAR(255) NULL,
        column_name NVARCHAR(255) NULL,
        hours_per_day DECIMAL(10,2) NOT NULL DEFAULT 8,
        CONSTRAINT weekly_timeline_groups_user_position UNIQUE(user_id, position)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_groups_user_idx ON weekly_timeline_groups(user_id, position)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_snapshots (
        id INT IDENTITY(1,1) PRIMARY KEY,
        user_id INT NOT NULL,
        group_id INT NOT NULL,
        week_start INT NOT NULL,
        task_id INT NOT NULL,
        scheduled_day TINYINT NOT NULL,
        day_position INT NOT NULL,
        task_title NVARCHAR(MAX) NOT NULL,
        project_name NVARCHAR(255) NOT NULL,
        column_name NVARCHAR(255) NULL,
        color_id NVARCHAR(50) NULL,
        tag_names NVARCHAR(MAX) NULL,
        time_estimated FLOAT NULL,
        task_status NVARCHAR(20) NOT NULL DEFAULT \'active\',
        CONSTRAINT weekly_timeline_snapshots_unique UNIQUE(user_id, group_id, week_start, task_id)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_snapshots_user_week_idx ON weekly_timeline_snapshots(user_id, week_start, scheduled_day, day_position)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_snapshots_task_idx ON weekly_timeline_snapshots(task_id)');
}

function version_2(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_group_filters (
        id INT IDENTITY(1,1) PRIMARY KEY,
        user_id INT NOT NULL,
        group_id INT NOT NULL,
        position INT NOT NULL DEFAULT 0,
        project_id INT NOT NULL,
        category_id INT NULL,
        column_id INT NULL,
        tag_id INT NULL,
        CONSTRAINT weekly_timeline_group_filters_unique UNIQUE(user_id, group_id, position)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_group_filters_group_idx ON weekly_timeline_group_filters(group_id, position)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS weekly_timeline_group_filters_task_idx ON weekly_timeline_group_filters(project_id, category_id, column_id, tag_id)');

    $pdo->exec('INSERT INTO weekly_timeline_group_filters
        (user_id, group_id, position, project_id, category_id, column_id, tag_id)
        SELECT g.user_id, g.id, 0, p.id, NULL, NULL, NULL
        FROM weekly_timeline_groups g
        LEFT JOIN projects p ON p.name = g.project_name
        WHERE p.id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM weekly_timeline_group_filters f
            WHERE f.group_id = g.id
        )');
}

function version_3(PDO $pdo)
{
    $pdo->exec('DROP INDEX IF EXISTS weekly_timeline_group_filters_task_idx ON weekly_timeline_group_filters');
    $columns = array('category_ids', 'tag_ids', 'included_column_ids', 'excluded_column_ids');
    foreach ($columns as $column) {
        try {
            $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD '.$column.' NVARCHAR(MAX) NULL');
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'already exists') === false && strpos($e->getMessage(), 'duplicate') === false) {
                throw $e;
            }
        }
    }
    $pdo->exec('UPDATE weekly_timeline_group_filters SET category_ids = CASE WHEN category_id IS NULL THEN NULL ELSE CAST(category_id AS NVARCHAR(MAX)) END, tag_ids = CASE WHEN tag_id IS NULL THEN NULL ELSE CAST(tag_id AS NVARCHAR(MAX)) END, included_column_ids = CASE WHEN column_id IS NULL THEN NULL ELSE CAST(column_id AS NVARCHAR(MAX)) END, excluded_column_ids = NULL');
    $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP COLUMN category_id');
    $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP COLUMN column_id');
    $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP COLUMN tag_id');
    $pdo->exec('CREATE INDEX weekly_timeline_group_filters_project_idx ON weekly_timeline_group_filters(project_id)');
}

function version_4(PDO $pdo)
{
    $columns = array('category_names', 'tag_names', 'included_column_names', 'excluded_column_names');
    foreach ($columns as $column) {
        try {
            $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD '.$column.' NVARCHAR(MAX) NULL');
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'already exists') === false && strpos($e->getMessage(), 'duplicate') === false) {
                throw $e;
            }
        }
    }
}

function version_5(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD time_estimated FLOAT NULL');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'already exists') === false && strpos($e->getMessage(), 'duplicate') === false) {
            throw $e;
        }
    }
}

function version_6(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_settings ADD min_time_per_task DECIMAL(10,2) NOT NULL DEFAULT 0');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'already exists') === false && strpos($e->getMessage(), 'duplicate') === false) {
            throw $e;
        }
    }
}

function version_7(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots DROP CONSTRAINT weekly_timeline_snapshots_unique');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'does not exist') === false) {
            throw $e;
        }
    }
    $pdo->exec('WITH ranked AS (
        SELECT id, ROW_NUMBER() OVER (
            PARTITION BY user_id, group_id, week_start, task_id ORDER BY id
        ) AS duplicate_rank FROM weekly_timeline_snapshots
    )
    DELETE snapshots FROM weekly_timeline_snapshots snapshots
    INNER JOIN ranked ON ranked.id = snapshots.id
    WHERE ranked.duplicate_rank > 1');
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD CONSTRAINT weekly_timeline_snapshots_unique UNIQUE(user_id, group_id, week_start, task_id)');
}

function version_8(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_settings DROP COLUMN show_week');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'does not exist') === false) {
            throw $e;
        }
    }
}

function version_9(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD subtask_id INT NULL');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'already exists') === false && strpos($e->getMessage(), 'duplicate') === false) {
            throw $e;
        }
    }
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots DROP CONSTRAINT weekly_timeline_snapshots_unique');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'does not exist') === false) {
            throw $e;
        }
    }
    $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD CONSTRAINT weekly_timeline_snapshots_unique UNIQUE(user_id, group_id, week_start, task_id, subtask_id)');
}

function version_10(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD priority INT NOT NULL DEFAULT 0');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'already exists') === false && strpos($e->getMessage(), 'duplicate') === false) {
            throw $e;
        }
    }
}
