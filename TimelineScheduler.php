<?php

namespace Kanboard\Plugin\WeeklyTimeline;

use Pimple\Container;
use Kanboard\Model\ColumnModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\WeeklyTimeline\Model\TimelineGroupModel;
use Kanboard\Plugin\WeeklyTimeline\Model\TimelineGroupFilterModel;
use Kanboard\Plugin\WeeklyTimeline\Model\TimelineSnapshotModel;
use Kanboard\Plugin\WeeklyTimeline\TimelineSettingsModel;
use Kanboard\Plugin\WeeklyTimeline\TaskFinder;

class TimelineScheduler
{
    const WEEK_DAYS = 5;

    private $timelineGroupModel;
    private $timelineGroupFilterModel;
    private $timelineSnapshotModel;
    private $timelineSettingsModel;
    private $taskFinder;
    private $db;
    private $projectModel;
    private $columnModel;

    public function __construct(Container $container)
    {
        $this->timelineGroupModel = $container['timelineGroupModel'];
        $this->timelineGroupFilterModel = $container['timelineGroupFilterModel'];
        $this->timelineSnapshotModel = $container['timelineSnapshotModel'];
        $this->timelineSettingsModel = $container['timelineSettingsModel'];
        $this->taskFinder = $container['taskFinder'];
        $this->db = $container['db'];
        $this->projectModel = $container['projectModel'];
        $this->columnModel = $container['columnModel'];
    }

    public function getWeekStart($timestamp = null)
    {
        $timestamp = $timestamp === null ? time() : $timestamp;
        $date = getdate($timestamp);
        $daysSinceMonday = ($date['wday'] + 6) % 7;
        return mktime(0, 0, 0, $date['mon'], $date['mday'] - $daysSinceMonday, $date['year']);
    }

    public function getWeekEnd($timestamp = null)
    {
        return $this->getWeekStart($timestamp) + (self::WEEK_DAYS * 86400);
    }

    public function getDays($weekStart)
    {
        $days = array();
        for ($day = 0; $day < self::WEEK_DAYS; $day++) {
            $days[] = strtotime('+'.$day.' days', $weekStart);
        }
        return $days;
    }

    public function build($userId, $weekStart = null, $refresh = false)
    {
        $weekStart = $weekStart === null ? $this->getWeekStart() : $this->getWeekStart($weekStart);
        $groups = $this->timelineGroupModel->getAllByUser($userId);
        $filters = $this->timelineGroupFilterModel->getAllByUser($userId);
        $filtersByGroup = array();
        foreach ($filters as $filter) {
            $filtersByGroup[(int) $filter['group_id']][] = $filter;
        }
        foreach ($groups as $index => $group) {
            $group['filters'] = isset($filtersByGroup[(int) $group['id']]) ? $filtersByGroup[(int) $group['id']] : array();
            $groups[$index] = $group;
        }
        $settings = $this->timelineSettingsModel->get($userId);
        $existing = $this->timelineSnapshotModel->getByUserAndWeek($userId, $weekStart);
        $existing = $this->decorateSnapshotStatus($userId, $groups, $existing, $weekStart);

        if (! $refresh && $this->snapshotsAreCurrent($userId, $groups, $existing) && $this->snapshotsMeetThreshold($settings, $existing)) {
            $result = $this->groupSnapshots($groups, $existing, $settings);
            $result['skipped_tasks'] = $this->skippedTaskCount($groups, $settings, $existing);
            return $result;
        }

        $this->timelineSnapshotModel->removeByUserAndWeek($userId, $weekStart);
        $items = array();
        $skippedTasks = 0;
        $capacity = $this->maxTasksPerDay($settings);
        $dayPositions = array_fill(1, self::WEEK_DAYS, 0);
        $groupPositions = array_fill(1, self::WEEK_DAYS, array());
        $placements = array();
        $schedules = array();

        foreach ($groups as $group) {
            $tasks = array_values(array_filter($this->taskFinder->find($userId, $group), function ($task) use ($weekStart) {
                return $this->isEligibleForWeek($task, $weekStart);
            }));
            $schedules[] = array(
                'group' => $group,
                'tasks' => $this->sortTasks($tasks),
            );
        }

        $placements = $this->balanceGroups($schedules, $capacity, $skippedTasks, $dayPositions, $weekStart);

        foreach ($placements as $placement) {
            $group = $placement['group'];
            $day = $placement['day'];
            $groupId = (int) $group['id'];
            $groupPositions[$day][$groupId] = isset($groupPositions[$day][$groupId])
                ? $groupPositions[$day][$groupId] + 1
                : 1;
            $items[] = $this->snapshotItem(
                $userId,
                $group,
                $placement['task'],
                $weekStart,
                $day - 1,
                $groupPositions[$day][$groupId] - 1
            );
        }

        $this->timelineSnapshotModel->save($userId, $items);
        $saved = $this->timelineSnapshotModel->getByUserAndWeek($userId, $weekStart);
        $saved = $this->decorateSnapshotStatus($userId, $groups, $saved, $weekStart);
        $result = $this->groupSnapshots($groups, $saved, $settings);
        $result['skipped_tasks'] = $skippedTasks;
        return $result;
    }

    private function balanceGroups(array $schedules, $maxTasks, &$skippedTasks, array &$dayPositions, $weekStart)
    {
        $initialPlans = $this->initialGroupPlans($schedules, $weekStart);
        $merged = $this->mergeGroupPlans($initialPlans);
        $placements = $this->assignMergedPlans($merged, $skippedTasks);
        $placements = $this->fineTuneThreshold($placements, $maxTasks, $skippedTasks);

        $dayPositions = array_fill(1, self::WEEK_DAYS, 0);
        foreach ($placements as $placement) {
            $dayPositions[$placement['day']]++;
        }

        return $placements;
    }

    private function initialGroupPlans(array $schedules, $weekStart)
    {
        $plans = array();
        foreach ($schedules as $scheduleIndex => $schedule) {
            $tasks = $this->sortTasksForDistribution($schedule['tasks']);
            $maxPriority = empty($tasks) ? 0 : max(array_map(function ($task) {
                return (int) ($task['priority'] ?? 0);
            }, $tasks));

            foreach ($tasks as $position => $task) {
                $plans[] = array(
                    'schedule_index' => (int) $scheduleIndex,
                    'group' => $schedule['group'],
                    'task' => $task,
                    'initial_day' => $position % self::WEEK_DAYS + 1,
                    'priority' => (int) ($task['priority'] ?? 0),
                    'date_creation' => (int) ($task['date_creation'] ?? 0),
                    'task_id' => (int) $task['id'],
                    'is_top_priority' => (int) ($task['priority'] ?? 0) === $maxPriority && $maxPriority > 0,
                    'minimum_day' => $this->minimumScheduledDay($task, $weekStart),
                );
            }
        }
        return $plans;
    }

    private function sortTasksForDistribution(array $tasks)
    {
        $buckets = array();
        foreach ($tasks as $task) {
            $priority = (int) ($task['priority'] ?? 0);
            $buckets[$priority][] = $task;
        }
        krsort($buckets, SORT_NUMERIC);

        $ordered = array();
        foreach ($buckets as $bucket) {
            usort($bucket, function ($left, $right) {
                $leftAge = (int) ($left['date_creation'] ?? 0);
                $rightAge = (int) ($right['date_creation'] ?? 0);
                if ($leftAge !== $rightAge) {
                    return $leftAge - $rightAge;
                }
                return (int) $left['id'] - (int) $right['id'];
            });
            foreach ($bucket as $task) {
                $ordered[] = $task;
            }
        }
        return $ordered;
    }

    private function mergeGroupPlans(array $plans)
    {
        usort($plans, function ($left, $right) {
            if ($left['date_creation'] !== $right['date_creation']) {
                return $left['date_creation'] - $right['date_creation'];
            }
            if ($left['priority'] !== $right['priority']) {
                return $right['priority'] - $left['priority'];
            }
            if ($left['task_id'] !== $right['task_id']) {
                return $left['task_id'] - $right['task_id'];
            }
            return $left['schedule_index'] - $right['schedule_index'];
        });
        return $plans;
    }

    private function assignMergedPlans(array $merged, &$skippedTasks)
    {
        $placements = array();
        $dayCounts = array_fill(1, self::WEEK_DAYS, 0);
        $dayGroupCounts = array_fill(1, self::WEEK_DAYS, array());
        $dayTopPriorityGroups = array_fill(1, self::WEEK_DAYS, array());

        foreach ($merged as $candidate) {
            $bestDay = 1;
            $bestScore = null;
            $groupId = (int) $candidate['group']['id'];

            foreach ($dayCounts as $day => $count) {
                if ($day < (int) $candidate['minimum_day']) {
                    continue;
                }
                $otherTopPriority = false;
                if ($candidate['is_top_priority']) {
                    foreach ($dayTopPriorityGroups[$day] as $topGroupId => $unused) {
                        if ((int) $topGroupId !== $groupId) {
                            $otherTopPriority = true;
                            break;
                        }
                    }
                }
                $groupCount = isset($dayGroupCounts[$day][$groupId]) ? $dayGroupCounts[$day][$groupId] : 0;
                $score = array(
                    $count,
                    $otherTopPriority ? 1 : 0,
                    $groupCount,
                    abs($candidate['initial_day'] - $day),
                    $day,
                );
                if ($bestScore === null || $score < $bestScore) {
                    $bestDay = (int) $day;
                    $bestScore = $score;
                }
            }

            $dayCounts[$bestDay]++;
            $dayGroupCounts[$bestDay][$groupId] = isset($dayGroupCounts[$bestDay][$groupId])
                ? $dayGroupCounts[$bestDay][$groupId] + 1
                : 1;
            if ($candidate['is_top_priority']) {
                $dayTopPriorityGroups[$bestDay][$groupId] = true;
            }
            $placements[] = array(
                'group' => $candidate['group'],
                'task' => $candidate['task'],
                'day' => $bestDay,
            );
        }

        return $placements;
    }

    private function fineTuneThreshold(array $placements, $maxTasks, &$skippedTasks)
    {
        if ($maxTasks === PHP_INT_MAX) {
            return $placements;
        }

        $dayCounts = array_fill(1, self::WEEK_DAYS, 0);
        foreach ($placements as $placement) {
            $dayCounts[$placement['day']]++;
        }

        foreach ($dayCounts as $day => $count) {
            while ($count > $maxTasks) {
                $moveIndex = $this->chooseThresholdMove($placements, $day);
                if ($moveIndex === null) {
                    break;
                }
                $targetDay = $this->findNeighboringDay($day, $dayCounts, $maxTasks, (int) $placements[$moveIndex]['minimum_day']);
                if ($targetDay === 0) {
                    unset($placements[$moveIndex]);
                    $dayCounts[$day]--;
                    $count--;
                    $skippedTasks++;
                    continue;
                }

                $dayCounts[$day]--;
                $dayCounts[$targetDay]++;
                $placements[$moveIndex]['day'] = $targetDay;
                $count--;
            }
        }

        return array_values($placements);
    }

    private function chooseThresholdMove(array $placements, $day)
    {
        $bestIndex = null;
        $bestScore = null;
        foreach ($placements as $index => $placement) {
            if ((int) $placement['day'] !== (int) $day) {
                continue;
            }
            $score = array(
                (int) ($placement['task']['priority'] ?? 0),
                -(int) ($placement['task']['date_creation'] ?? 0),
                -(int) $placement['task']['id'],
            );
            if ($bestScore === null || $score < $bestScore) {
                $bestIndex = $index;
                $bestScore = $score;
            }
        }
        return $bestIndex;
    }

    private function findNeighboringDay($day, array $dayCounts, $maxTasks, $minimumDay = 0)
    {
        foreach (array(1, 2) as $distance) {
            $candidates = array();
            foreach (array(-$distance, $distance) as $offset) {
                $candidateDay = $day + $offset;
                if ($candidateDay >= max(1, $minimumDay) && $candidateDay <= self::WEEK_DAYS && $dayCounts[$candidateDay] < $maxTasks) {
                    $candidates[] = $candidateDay;
                }
            }
            if (! empty($candidates)) {
                usort($candidates, function ($left, $right) use ($dayCounts) {
                    if ($dayCounts[$left] !== $dayCounts[$right]) {
                        return $dayCounts[$left] - $dayCounts[$right];
                    }
                    return $left - $right;
                });
                return (int) $candidates[0];
            }
        }
        return 0;
    }

    private function isEligibleForWeek(array $task, $weekStart)
    {
        $startedAt = (int) ($task['date_started'] ?? 0);
        if ($startedAt <= 0 || $startedAt < (int) $weekStart) {
            return true;
        }
        if ($startedAt >= $weekStart + self::WEEK_DAYS * 86400) {
            return false;
        }
        $startDay = (int) date('w', $startedAt);
        return $startDay >= 1 && $startDay <= self::WEEK_DAYS;
    }

    private function minimumScheduledDay(array $task, $weekStart)
    {
        $startedAt = (int) ($task['date_started'] ?? 0);
        if ($startedAt <= 0 || $startedAt < (int) $weekStart) {
            return 1;
        }

        $startDay = (int) date('w', $startedAt);
        $weekDay = $startDay === 0 ? 7 : $startDay;
        return max(1, min(self::WEEK_DAYS, $weekDay));
    }

    private function skippedTaskCount(array $groups, array $settings, array $snapshots)
    {
        $skipped = 0;
        foreach ($groups as $group) {
            $maxTasks = $this->maxTasksPerDay($settings);
            $scheduledCount = count(array_filter($snapshots, function ($snapshot) use ($group) {
                return (int) $snapshot['group_id'] === (int) $group['id'];
            }));
            if ($maxTasks < PHP_INT_MAX) {
                $allowed = $maxTasks * self::WEEK_DAYS;
                if ($scheduledCount > $allowed) {
                    $skipped += $scheduledCount - $allowed;
                }
            }
        }
        return $skipped;
    }

    private function snapshotsMeetThreshold(array $settings, array $snapshots)
    {
        $maxTasks = $this->maxTasksPerDay($settings);
        if ($maxTasks === PHP_INT_MAX) {
            return true;
        }
        $counts = array_fill(1, self::WEEK_DAYS, 0);
        foreach ($snapshots as $snapshot) {
            $day = (int) $snapshot['scheduled_day'];
            if ($day >= 1 && $day <= self::WEEK_DAYS) {
                $counts[$day]++;
                if ($counts[$day] > $maxTasks) return false;
            }
        }
        return true;
    }

    private function maxTasksPerDay(array $settings)
    {
        $threshold = max(0, (float) ($settings['min_time_per_task'] ?? 0));
        if ($threshold <= 0) {
            return PHP_INT_MAX;
        }
        $capacity = max(0, (float) ($settings['hours_per_day'] ?? 0));
        if ($capacity <= 0) {
            return 0;
        }
        return (int) floor($capacity / $threshold);
    }

    private function snapshotsAreCurrent($userId, array $groups, array $snapshots)
    {
        if (empty($snapshots)) {
            return false;
        }

        $groupIds = array();
        foreach ($groups as $group) {
            $groupIds[(int) $group['id']] = true;
        }

        $snapshotTasks = array();
        foreach ($snapshots as $snapshot) {
            $snapshotTasks[(int) $snapshot['group_id']][(int) $snapshot['task_id']] = true;
        }

        foreach ($snapshotTasks as $groupId => $unused) {
            if (! isset($groupIds[$groupId])) {
                return false;
            }
        }

        return true;
    }

    private function decorateSnapshotStatus($userId, array $groups, array $snapshots, $weekStart)
    {
        if (empty($snapshots)) {
            return $snapshots;
        }

        $matchedTasks = array();
        foreach ($groups as $group) {
            foreach ($this->taskFinder->find($userId, $group) as $task) {
                if (! $this->isEligibleForWeek($task, (int) $weekStart)) {
                    continue;
                }
                $matchedTasks[(int) $group['id']][(int) $task['id']] = true;
            }
        }

        $taskIds = array_values(array_unique(array_map(function ($snapshot) {
            return (int) $snapshot['task_id'];
        }, $snapshots)));
        $liveTasks = array();
        if (! empty($taskIds)) {
            foreach ($this->db->table(TaskModel::TABLE)->in('id', $taskIds)->findAll() as $task) {
                $liveTasks[(int) $task['id']] = $task;
            }
        }

        $excludedColumnIds = array();
        foreach ($groups as $group) {
            foreach ($group['filters'] ?? array() as $filter) {
                $projectId = (int) ($filter['project_id'] ?? 0);
                foreach ($this->positiveIds($filter, 'excluded_column_ids', 'excluded_column_ids') as $columnId) {
                    $excludedColumnIds[(int) $group['id']][$projectId][(int) $columnId] = true;
                }
            }
        }

        foreach ($snapshots as $index => $snapshot) {
            $taskId = (int) $snapshot['task_id'];
            $groupId = (int) $snapshot['group_id'];
            if (! isset($liveTasks[$taskId])) {
                $snapshots[$index]['task_status'] = 'removed';
                $snapshots[$index]['status_reason'] = t('Task removed');
                continue;
            }
            if (! $this->isEligibleForWeek($liveTasks[$taskId], (int) $weekStart)) {
                $snapshots[$index]['task_status'] = 'disabled';
                $snapshots[$index]['status_reason'] = t('Task starts after this week');
                continue;
            }
            $minimumDay = $this->minimumScheduledDay($liveTasks[$taskId], (int) $weekStart);
            if ((int) $snapshot['scheduled_day'] < $minimumDay) {
                $snapshots[$index]['task_status'] = 'disabled';
                $snapshots[$index]['status_reason'] = t('Task starts later this week');
                continue;
            }
            if ((int) $liveTasks[$taskId]['owner_id'] !== (int) $userId) {
                $snapshots[$index]['task_status'] = 'disabled';
                $snapshots[$index]['status_reason'] = t('Task reassigned');
                continue;
            }
            if ((int) $liveTasks[$taskId]['is_active'] === 0 || (int) $liveTasks[$taskId]['is_active'] === 2) {
                $snapshots[$index]['task_status'] = 'disabled';
                $snapshots[$index]['status_reason'] = t('Task closed');
                continue;
            }
            $projectId = (int) $liveTasks[$taskId]['project_id'];
            $columnId = (int) $liveTasks[$taskId]['column_id'];
            if (isset($excludedColumnIds[$groupId][$projectId][$columnId])) {
                $snapshots[$index]['task_status'] = 'disabled';
                $snapshots[$index]['status_reason'] = t('Task moved to ignored column');
                continue;
            }
            if (! isset($matchedTasks[$groupId][$taskId])) {
                $snapshots[$index]['task_status'] = 'disabled';
                $snapshots[$index]['status_reason'] = t('Task no longer matches group filters');
                continue;
            }
            $snapshots[$index]['task_status'] = 'active';
            $snapshots[$index]['status_reason'] = null;
        }

        return $snapshots;
    }

    private function positiveIds(array $filter, $field, $legacyField)
    {
        $values = $filter[$field] ?? $filter[$legacyField] ?? array();
        if (! is_array($values)) {
            $values = $values === '' || $values === null ? array() : explode(',', (string) $values);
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

    private function sortTasks(array $tasks)
    {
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

    private function snapshotItem($userId, array $group, array $task, $weekStart, $day, $dayPosition)
    {
        $project = $this->projectModel->getById($task['project_id']);
        $column = $this->columnModel->getById($task['column_id']);

        return array(
            'user_id' => $userId,
            'group_id' => $group['id'],
            'week_start' => $weekStart,
            'task_id' => $task['id'],
            'scheduled_day' => $day + 1,
            'day_position' => $dayPosition,
            'task_title' => (string) $task['title'],
            'project_name' => (string) ($project ? $project['name'] : ''),
            'column_name' => $column ? (string) $column['title'] : null,
            'color_id' => isset($task['color_id']) ? $task['color_id'] : null,
            'tag_names' => $task['tag_names'] ?? null,
            'time_estimated' => max(0, (float) ($task['time_estimated'] ?? 0)),
            'task_status' => 'active',
        );
    }

    private function groupSnapshots(array $groups, array $snapshots, array $settings)
    {
        $byGroup = array();
        $byDay = array_fill(1, self::WEEK_DAYS, array());

        foreach ($snapshots as $snapshot) {
            if ((int) $snapshot['scheduled_day'] < 1 || (int) $snapshot['scheduled_day'] > self::WEEK_DAYS) {
                continue;
            }
            $byGroup[(int) $snapshot['group_id']][] = $snapshot;
            $byDay[(int) $snapshot['scheduled_day']][] = $snapshot;
        }

        foreach ($groups as $index => $group) {
            $count = isset($byGroup[$group['id']]) ? count($byGroup[$group['id']]) : 0;
            $group['task_count'] = $count;
            $group['tasks_per_day'] = $count > 0 ? ceil($count / self::WEEK_DAYS) : 0;
            $group['tasks'] = $byGroup[$group['id']] ?? array();
            $groups[$index] = $group;
        }

        return array(
            'settings' => $settings,
            'groups' => $groups,
            'days' => $byDay,
            'workload' => $this->dailyWorkload($snapshots, $settings),
        );
    }

    private function dailyWorkload(array $snapshots, array $settings)
    {
        $taskCounts = array_fill(1, self::WEEK_DAYS, 0);
        foreach ($snapshots as $snapshot) {
            $day = (int) $snapshot['scheduled_day'];
            if ($day >= 1 && $day <= self::WEEK_DAYS) {
                $taskCounts[$day]++;
            }
        }

        $capacity = max(0.0, (float) ($settings['hours_per_day'] ?? 0));
        $workload = array();
        foreach ($taskCounts as $day => $taskCount) {
            $workload[$day] = $taskCount > 0 ? $capacity / $taskCount : 0.0;
        }

        return $workload;
    }
}
