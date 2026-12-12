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
               show_week TINYINT(1) NOT NULL DEFAULT 0,
               FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8');

    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_groups (
        id INT NOT NULL AUTO_INCREMENT,
        user_id INT NOT NULL,
        position INT NOT NULL DEFAULT 0,
        name VARCHAR(255) NOT NULL,
               project_name VARCHAR(255) DEFAULT NULL,
               label_name VARCHAR(255) DEFAULT NULL,
               tag_name VARCHAR(255) DEFAULT NULL,
               column_name VARCHAR(255) DEFAULT NULL,
               hours_per_day DECIMAL(10,2) NOT NULL DEFAULT 8,
               PRIMARY KEY(id),
               UNIQUE KEY weekly_timeline_groups_user_position (user_id, position),
               KEY weekly_timeline_groups_user_idx (user_id, position),
               FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8');

    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_snapshots (
        id INT NOT NULL AUTO_INCREMENT,
        user_id INT NOT NULL,
        group_id INT NOT NULL,
        week_start INT NOT NULL,
        task_id INT NOT NULL,
        scheduled_day TINYINT NOT NULL,
        day_position INT NOT NULL,
        task_title TEXT NOT NULL,
        project_name VARCHAR(255) NOT NULL,
               column_name VARCHAR(255) DEFAULT NULL,
               color_id VARCHAR(50) DEFAULT NULL,
               tag_names TEXT DEFAULT NULL,
               time_estimated FLOAT DEFAULT 0,
               task_status VARCHAR(20) NOT NULL DEFAULT \'active\',
               PRIMARY KEY(id),
               UNIQUE KEY weekly_timeline_snapshots_unique (user_id, group_id, week_start, task_id),
               KEY weekly_timeline_snapshots_user_week_idx (user_id, week_start, scheduled_day, day_position),
               KEY weekly_timeline_snapshots_task_idx (task_id),
               FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
               FOREIGN KEY(group_id) REFERENCES weekly_timeline_groups(id) ON DELETE CASCADE,
               FOREIGN KEY(task_id) REFERENCES tasks(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8');
}

function version_2(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS weekly_timeline_group_filters (
        id INT NOT NULL AUTO_INCREMENT,
        user_id INT NOT NULL,
        group_id INT NOT NULL,
        position INT NOT NULL DEFAULT 0,
        project_id INT NOT NULL,
        category_id INT DEFAULT NULL,
        column_id INT DEFAULT NULL,
        tag_id INT DEFAULT NULL,
        PRIMARY KEY(id),
               UNIQUE KEY weekly_timeline_group_filters_unique (user_id, group_id, position),
               KEY weekly_timeline_group_filters_group_idx (group_id, position),
               KEY weekly_timeline_group_filters_task_idx (project_id, category_id, column_id, tag_id),
               FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
               FOREIGN KEY(group_id) REFERENCES weekly_timeline_groups(id) ON DELETE CASCADE,
               FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8');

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
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP INDEX weekly_timeline_group_filters_task_idx');
    } catch (PDOException $e) {
        // Ignore if index was already dropped
    }

    $columns = array('category_ids', 'tag_ids', 'included_column_ids', 'excluded_column_ids');
    foreach ($columns as $column) {
        try {
            $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD '.$column.' TEXT NULL AFTER project_id');
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'Duplicate column') === false) {
                throw $e;
            }
        }
    }

    try {
        $pdo->exec('UPDATE weekly_timeline_group_filters SET category_ids = category_id, tag_ids = tag_id, included_column_ids = column_id, excluded_column_ids = NULL');
        $pdo->exec('ALTER TABLE weekly_timeline_group_filters DROP COLUMN category_id, DROP COLUMN column_id, DROP COLUMN tag_id');
    } catch (PDOException $e) {
        // Ignore if old columns were already migrated and dropped
    }

    try {
        $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD INDEX weekly_timeline_group_filters_project_idx (project_id)');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate key name') === false) {
            throw $e;
        }
    }
}

function version_4(PDO $pdo)
{
    $columns = array('category_names', 'tag_names', 'included_column_names', 'excluded_column_names');
    foreach ($columns as $column) {
        try {
            $pdo->exec('ALTER TABLE weekly_timeline_group_filters ADD '.$column.' TEXT NULL');
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'Duplicate column') === false) {
                throw $e;
            }
        }
    }
}

function version_5(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD time_estimated FLOAT DEFAULT 0');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate column') === false) {
            throw $e;
        }
    }
}

function version_6(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_settings ADD min_time_per_task DECIMAL(10,2) NOT NULL DEFAULT 0');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate column') === false) {
            throw $e;
        }
    }
}

function version_7(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots DROP INDEX weekly_timeline_snapshots_unique');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Can\'t DROP') === false && strpos($e->getMessage(), "check that column/key exists") === false) {
            throw $e;
        }
    }
    $pdo->exec('DELETE FROM weekly_timeline_snapshots WHERE id NOT IN (
        SELECT id FROM (
            SELECT MIN(id) AS id FROM weekly_timeline_snapshots
            GROUP BY user_id, group_id, week_start, task_id
        ) AS duplicates
    )');
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD UNIQUE KEY weekly_timeline_snapshots_unique (user_id, group_id, week_start, task_id)');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate key name') === false) {
            throw $e;
        }
    }
}

function version_8(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_settings DROP COLUMN show_week');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), "Can't DROP") === false && strpos($e->getMessage(), 'check that column/key exists') === false) {
            throw $e;
        }
    }
}

function version_9(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD subtask_id INT DEFAULT NULL AFTER task_id');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate column') === false) {
            throw $e;
        }
    }
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots DROP INDEX weekly_timeline_snapshots_unique');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), "Can't DROP") === false && strpos($e->getMessage(), 'check that column/key exists') === false) {
            throw $e;
        }
    }
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD UNIQUE KEY weekly_timeline_snapshots_unique (user_id, group_id, week_start, task_id, subtask_id)');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate key name') === false) {
            throw $e;
        }
    }
}

function version_10(PDO $pdo)
{
    try {
        $pdo->exec('ALTER TABLE weekly_timeline_snapshots ADD priority INT NOT NULL DEFAULT 0');
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate column') === false) {
            throw $e;
        }
    }
}
