<?php

namespace Kanboard\Plugin\WeeklyTimeline\Model;

use Kanboard\Core\Base;

class TimelineGroupModel extends Base
{
    const TABLE = 'weekly_timeline_groups';

    public function getAllByUser($userId)
    {
        return $this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->asc('position')
            ->asc('id')
            ->findAll();
    }

    public function getById($id)
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne();
    }

    public function getByUserAndId($userId, $id)
    {
        return $this->db->table(self::TABLE)
            ->eq('id', $id)
            ->eq('user_id', $userId)
            ->findOne();
    }

    public function getByName($userId, $name)
    {
        return $this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->eq('name', $name)
            ->findOne();
    }

    public function save($userId, array $groups)
    {
        $existing = $this->getAllByUser($userId);
        $existingIds = array();

        foreach ($existing as $group) {
            $existingIds[] = (int) $group['id'];
        }

        $postedIds = array();
        $savedGroups = array();
        $basePosition = count($existing) + 1;
        foreach ($groups as $index => $group) {
            $id = isset($group['id']) ? (int) $group['id'] : 0;
            if ($id > 0 && ! in_array($id, $existingIds, true)) {
                continue;
            }

            $data = array(
                'user_id' => $userId,
                'position' => $basePosition + $index,
                'name' => trim((string) $group['name']),
                'project_name' => $this->normalize($group, 'project_name'),
                'label_name' => $this->normalize($group, 'label_name'),
                'tag_name' => $this->normalize($group, 'tag_name'),
                'column_name' => $this->normalize($group, 'column_name'),
                'hours_per_day' => $this->hours($group['hours_per_day']),
            );

            if ($id > 0) {
                $this->db->table(self::TABLE)->eq('id', $id)->eq('user_id', $userId)->update($data);
                $postedIds[] = $id;
                $savedGroupId = $id;
            } else {
                $this->db->table(self::TABLE)->insert($data);
                $savedGroupId = $this->db->getLastId();
                $postedIds[] = $savedGroupId;
            }
            $savedGroups[] = array(
                'id' => (int) $savedGroupId,
                'position' => $basePosition + $index,
                'name' => trim((string) $group['name']),
                'filters' => isset($group['filters']) && is_array($group['filters']) ? $group['filters'] : array(),
            );
        }

        if (! empty($existingIds)) {
            $removeIds = array_diff($existingIds, $postedIds);
            if (! empty($removeIds)) {
                $this->db->table(self::TABLE)->eq('user_id', $userId)->in('id', $removeIds)->remove();
            }
        }

        $this->reorder($userId, $postedIds);
        return $savedGroups;
    }

    public function remove($userId, $id)
    {
        return $this->db->table(self::TABLE)->eq('user_id', $userId)->eq('id', $id)->remove();
    }

    private function normalize(array $group, $field)
    {
        $value = isset($group[$field]) ? trim((string) $group[$field]) : '';
        return $value === '' ? null : $value;
    }

    private function hours($value)
    {
        return round(max(0, min(24, (float) $value)), 2);
    }

    private function reorder($userId, array $ids)
    {
        $currentIds = array_map('intval', $ids);
        $groups = $this->getAllByUser($userId);

        foreach ($groups as $group) {
            if (! in_array((int) $group['id'], $currentIds, true)) {
                continue;
            }
            if ((int) $group['position'] !== (int) array_search((int) $group['id'], $currentIds, true)) {
                $this->db->table(self::TABLE)
                    ->eq('id', $group['id'])
                    ->update(array('position' => -1000000 - (int) $group['id']));
            }
        }

        foreach ($currentIds as $index => $id) {
            $this->db->table(self::TABLE)
                ->eq('id', $id)
                ->update(array('position' => $index));
        }
    }
}
