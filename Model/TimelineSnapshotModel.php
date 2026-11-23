<?php

namespace Kanboard\Plugin\WeeklyTimeline\Model;

use Kanboard\Core\Base;

class TimelineSnapshotModel extends Base
{
    const TABLE = 'weekly_timeline_snapshots';

    public function getByUserAndWeek($userId, $weekStart)
    {
        return $this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->eq('week_start', $weekStart)
            ->asc('scheduled_day')
            ->asc('day_position')
            ->asc('id')
            ->findAll();
    }

    public function removeByUserAndWeek($userId, $weekStart)
    {
        return $this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->eq('week_start', $weekStart)
            ->remove();
    }

    public function save($userId, array $items)
    {
        foreach ($items as $item) {
            $this->db->table(self::TABLE)->insert(array_merge($item, array('user_id' => $userId)));
        }
        return true;
    }

    public function setStatus($userId, $taskId, $status)
    {
        return $this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->eq('task_id', $taskId)
            ->update(array('task_status' => $status));
    }
}
