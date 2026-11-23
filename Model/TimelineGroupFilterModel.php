<?php

namespace Kanboard\Plugin\WeeklyTimeline\Model;

use Kanboard\Core\Base;

class TimelineGroupFilterModel extends Base
{
    const TABLE = 'weekly_timeline_group_filters';

    public function getAllByUser($userId)
    {
        return $this->normalizeAll($this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->asc('group_id')
            ->asc('position')
            ->asc('id')
            ->findAll());
    }

    public function getByUserAndGroup($userId, $groupId)
    {
        return $this->normalizeAll($this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->eq('group_id', $groupId)
            ->asc('position')
            ->asc('id')
            ->findAll());
    }

    public function save($userId, $groupId, array $filters)
    {
        $normalized = array();
        foreach ($filters as $filter) {
            if (! is_array($filter) || (int) ($filter['project_id'] ?? 0) <= 0) {
                continue;
            }

            $projectId = (int) $filter['project_id'];
            $normalized[] = array(
                'user_id' => $userId,
                'group_id' => $groupId,
                'position' => count($normalized),
                'project_id' => $projectId,
                'category_names' => $this->textValue($filter, 'category_names'),
                'tag_names' => $this->textValue($filter, 'tag_names'),
                'included_column_names' => $this->textValue($filter, 'included_column_names'),
                'excluded_column_names' => $this->textValue($filter, 'excluded_column_names'),
                'category_ids' => $this->encodeIds($this->ids($filter, 'category_ids', 'category_id', $projectId)),
                'tag_ids' => $this->encodeIds($this->ids($filter, 'tag_ids', 'tag_id', $projectId)),
                'included_column_ids' => $this->encodeIds($this->ids($filter, 'included_column_ids', 'column_id', $projectId)),
                'excluded_column_ids' => $this->encodeIds($this->ids($filter, 'excluded_column_ids', 'excluded_column_id', $projectId)),
            );
        }

        $this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->eq('group_id', $groupId)
            ->remove();

        foreach ($normalized as $filter) {
            $this->db->table(self::TABLE)->insert($filter);
        }

        return $this->normalizeAll($normalized);
    }

    public function removeByUserAndGroup($userId, $groupId)
    {
        return $this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->eq('group_id', $groupId)
            ->remove();
    }

    private function normalizeAll(array $filters)
    {
        foreach ($filters as $index => $filter) {
            foreach (array('category_ids', 'tag_ids', 'included_column_ids', 'excluded_column_ids') as $field) {
                $filters[$index][$field] = $this->decodeIds($filter[$field] ?? null);
            }
        }
        return $filters;
    }

    private function ids(array $filter, $field, $legacyField, $projectId)
    {
        $values = $filter[$field] ?? $filter[$legacyField] ?? array();
        if (! is_array($values)) {
            $values = array($values);
        }
        $ids = array();
        foreach ($values as $value) {
            $value = (int) $value;
            if ($value > 0 && $value !== $projectId) {
                $ids[] = $value;
            }
        }
        return array_values(array_unique($ids));
    }

    private function encodeIds(array $ids)
    {
        return empty($ids) ? null : json_encode(array_values(array_unique($ids)));
    }

    private function textValue(array $filter, $field)
    {
        $value = trim((string) ($filter[$field] ?? ''));
        return $value === '' ? null : $value;
    }

    private function decodeIds($value)
    {
        if (is_array($value)) {
            return array_values(array_unique(array_filter(array_map('intval', $value))));
        }
        if ($value === null || $value === '') {
            return array();
        }
        $decoded = json_decode((string) $value, true);
        if (! is_array($decoded)) {
            $decoded = preg_split('/\s*,\s*/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        }
        return array_values(array_unique(array_filter(array_map('intval', $decoded))));
    }
}
