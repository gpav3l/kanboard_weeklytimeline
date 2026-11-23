<?php

namespace Kanboard\Plugin\WeeklyTimeline;

use Kanboard\Core\Base;

class TimelineSettingsModel extends Base
{
    const TABLE = 'weekly_timeline_settings';

    public function get($userId)
    {
        $row = $this->db->table(self::TABLE)->eq('user_id', $userId)->findOne();
        $settings = $row ?: array();
        $settings['hours_per_day'] = isset($settings['hours_per_day']) && $settings['hours_per_day'] !== '' ? (float) $settings['hours_per_day'] : 8.0;
        $settings['min_time_per_task'] = isset($settings['min_time_per_task']) && $settings['min_time_per_task'] !== '' ? max(0, (float) $settings['min_time_per_task']) : 0.0;
        $settings['week_start'] = isset($settings['week_start']) && $settings['week_start'] ? (int) $settings['week_start'] : $this->currentWeekStart();
        $settings['show_week'] = isset($settings['show_week']) ? (bool) $settings['show_week'] : false;
        return $settings;
    }

    public function save($userId, array $values)
    {
        $data = array(
            'user_id' => $userId,
            'hours_per_day' => round(max(0, min(24, (float) $values['hours_per_day'])), 2),
            'min_time_per_task' => round(max(0, min(24, (float) ($values['min_time_per_task'] ?? 0))), 2),
            'week_start' => isset($values['week_start']) && $values['week_start'] ? (int) $values['week_start'] : $this->currentWeekStart(),
            'show_week' => ! empty($values['show_week']) ? 1 : 0,
        );
        $exists = $this->db->table(self::TABLE)->eq('user_id', $userId)->exists();
        if ($exists) {
            $this->db->table(self::TABLE)->eq('user_id', $userId)->update($data);
        } else {
            $this->db->table(self::TABLE)->insert($data);
        }
        return true;
    }

    private function currentWeekStart()
    {
        $date = getdate();
        $daysSinceMonday = ($date['wday'] + 6) % 7;
        return mktime(0, 0, 0, $date['mon'], $date['mday'] - $daysSinceMonday, $date['year']);
    }
}
