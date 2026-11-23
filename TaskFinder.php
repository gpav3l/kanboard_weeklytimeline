<?php

namespace Kanboard\Plugin\WeeklyTimeline;

use Pimple\Container;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\TaskTagModel;

class TaskFinder
{
    private $db;
    private $taskTagModel;

    public function __construct(Container $container)
    {
        $this->db = $container['db'];
        $this->taskTagModel = $container['taskTagModel'];
    }

    public function find($userId, array $group)
    {
        $filters = isset($group['filters']) && is_array($group['filters']) ? $group['filters'] : array();
        if (empty($filters)) {
            return $this->findLegacy($userId, $group);
        }

        $tasks = array();
        foreach ($filters as $filter) {
            if (! is_array($filter) || (int) ($filter['project_id'] ?? 0) <= 0) {
                continue;
            }

            $projectId = (int) $filter['project_id'];
            $categoryIds = $this->positiveIds($filter, 'category_ids', 'category_id');
            $tagIds = $this->positiveIds($filter, 'tag_ids', 'tag_id');
            $includedColumnIds = $this->positiveIds($filter, 'included_column_ids', 'column_id');
            $excludedColumnIds = $this->positiveIds($filter, 'excluded_column_ids', 'excluded_column_id');
            $query = $this->db->table(TaskModel::TABLE)
                ->columns(
                    TaskModel::TABLE.'.id',
                    TaskModel::TABLE.'.title',
                    TaskModel::TABLE.'.date_creation',
                    TaskModel::TABLE.'.date_modification',
                    TaskModel::TABLE.'.color_id',
                    TaskModel::TABLE.'.project_id',
                    TaskModel::TABLE.'.column_id',
                    TaskModel::TABLE.'.owner_id',
                    TaskModel::TABLE.'.position',
                    TaskModel::TABLE.'.is_active',
                    TaskModel::TABLE.'.date_completed',
                    TaskModel::TABLE.'.date_due',
                    TaskModel::TABLE.'.priority',
                    TaskModel::TABLE.'.category_id',
                    TaskModel::TABLE.'.creator_id',
                    TaskModel::TABLE.'.date_started',
                    TaskModel::TABLE.'.time_estimated'
                )
                ->eq(TaskModel::TABLE.'.owner_id', $userId)
                ->eq(TaskModel::TABLE.'.is_active', TaskModel::STATUS_OPEN)
                ->eq(TaskModel::TABLE.'.project_id', $projectId)
                ->eq(ProjectModel::TABLE.'.is_active', ProjectModel::ACTIVE)
                ->join(ProjectModel::TABLE, 'id', 'project_id')
                ->asc(TaskModel::TABLE.'.date_creation')
                ->asc(TaskModel::TABLE.'.id');

            if (! empty($includedColumnIds)) {
                $query->in(TaskModel::TABLE.'.column_id', $includedColumnIds);
            }
            if (! empty($excludedColumnIds)) {
                $query->notin(TaskModel::TABLE.'.column_id', $excludedColumnIds);
            }

            $matching = $query->findAll();
            if (! empty($matching)) {
                $matching = $this->filterByCategoryAndTags($matching, $categoryIds, $tagIds);
            }

            foreach ($matching as $task) {
                $tasks[(int) $task['id']] = $task;
            }
        }

        $tasks = $this->sortTasks($tasks);
        return $this->decorateTags($tasks);
    }

    private function positiveIds(array $filter, $field, $legacyField)
    {
        $values = $filter[$field] ?? $filter[$legacyField] ?? array();
        if (! is_array($values)) {
            $values = array($values);
        }
        $ids = array();
        foreach ($values as $value) {
            $value = (int) $value;
            if ($value > 0) {
                $ids[] = $value;
            }
        }
        return array_values(array_unique($ids));
    }

    private function filterByCategoryAndTags(array $tasks, array $categoryIds, array $tagIds)
    {
        if (empty($categoryIds) && empty($tagIds)) {
            return $tasks;
        }
        $taskTags = $this->taskTagModel->getTagsByTaskIds(array_column($tasks, 'id'));
        $tagMatches = array();
        foreach ($tasks as $task) {
            $taskTagIds = array();
            foreach (isset($taskTags[(int) $task['id']]) ? $taskTags[(int) $task['id']] : array() as $tag) {
                $taskTagIds[] = (int) ($tag['id'] ?? $tag);
            }
            $tagMatches[(int) $task['id']] = empty($tagIds) || count(array_intersect($tagIds, $taskTagIds)) > 0;
        }

        if (empty($categoryIds)) {
            return array_values(array_filter($tasks, function ($task) use ($tagMatches) {
                return ! empty($tagMatches[(int) $task['id']]);
            }));
        }

        if (empty($tagIds)) {
            return array_values(array_filter($tasks, function ($task) use ($categoryIds) {
                return in_array((int) $task['category_id'], $categoryIds, true);
            }));
        }

        return array_values(array_filter($tasks, function ($task) use ($tagMatches, $categoryIds) {
            return in_array((int) $task['category_id'], $categoryIds, true)
                || ! empty($tagMatches[(int) $task['id']]);
        }));
    }

    private function findLegacy($userId, array $group)
    {
        $query = $this->db->table(TaskModel::TABLE)
            ->columns(
                TaskModel::TABLE.'.id',
                TaskModel::TABLE.'.title',
                TaskModel::TABLE.'.date_creation',
                TaskModel::TABLE.'.date_modification',
                TaskModel::TABLE.'.color_id',
                TaskModel::TABLE.'.project_id',
                TaskModel::TABLE.'.column_id',
                TaskModel::TABLE.'.owner_id',
                TaskModel::TABLE.'.position',
                TaskModel::TABLE.'.is_active',
                TaskModel::TABLE.'.date_completed',
                TaskModel::TABLE.'.date_due',
                TaskModel::TABLE.'.priority',
                TaskModel::TABLE.'.category_id',
                TaskModel::TABLE.'.creator_id',
                TaskModel::TABLE.'.date_started',
                TaskModel::TABLE.'.time_estimated'
            )
            ->eq(TaskModel::TABLE.'.owner_id', $userId)
            ->eq(TaskModel::TABLE.'.is_active', TaskModel::STATUS_OPEN)
            ->eq(ProjectModel::TABLE.'.is_active', ProjectModel::ACTIVE)
            ->join(ProjectModel::TABLE, 'id', 'project_id')
            ->asc(TaskModel::TABLE.'.date_creation')
            ->asc(TaskModel::TABLE.'.id');

        if (! empty($group['project_name'])) {
            $query->ilike(ProjectModel::TABLE.'.name', '%'.$group['project_name'].'%');
        }
        if (! empty($group['column_name'])) {
            $query->join('columns AS timeline_columns', 'id', 'column_id', TaskModel::TABLE, 'timeline_columns');
            $query->ilike('timeline_columns.title', '%'.$group['column_name'].'%');
        }

        $tasks = $query->findAll();
        if (! empty($group['label_name'])) {
            $tasks = array_values(array_filter($tasks, function ($task) use ($group) {
                return stripos($task['title'], $group['label_name']) !== false;
            }));
        }
        if (! empty($group['tag_name'])) {
            $tasks = array_values(array_filter($tasks, function ($task) use ($group) {
                $tags = $this->taskTagModel->getTagsByTask($task['id']);
                foreach ($tags as $tag) {
                    if (stripos($tag['name'], $group['tag_name']) !== false) {
                        return true;
                    }
                }
                return false;
            }));
        }

        $tasks = $this->sortTasks($tasks);
        return $this->decorateTags($tasks);
    }

    private function sortTasks(array $tasks)
    {
        $tasks = array_values($tasks);
        usort($tasks, function ($left, $right) {
            $leftPriority = (int) ($left['priority'] ?? 0);
            $rightPriority = (int) ($right['priority'] ?? 0);
            if ($leftPriority !== $rightPriority) {
                return $rightPriority - $leftPriority;
            }

            $leftAge = (int) ($left['date_creation'] ?? 0);
            $rightAge = (int) ($right['date_creation'] ?? 0);
            if ($leftAge !== $rightAge) {
                return $leftAge - $rightAge;
            }

            return (int) $right['id'] - (int) $left['id'];
        });
        return $tasks;
    }

    private function decorateTags(array $tasks)
    {
        if (empty($tasks)) {
            return array();
        }
        $taskTags = $this->taskTagModel->getTagsByTaskIds(array_column($tasks, 'id'));
        foreach ($tasks as $index => $task) {
            $tags = isset($taskTags[(int) $task['id']]) ? $taskTags[(int) $task['id']] : array();
            $tasks[$index]['tag_names'] = implode(', ', array_column($tags, 'name'));
        }
        return $tasks;
    }
}
