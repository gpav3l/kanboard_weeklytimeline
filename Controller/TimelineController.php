<?php

namespace Kanboard\Plugin\WeeklyTimeline\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\WeeklyTimeline\Model\TimelineGroupModel;
use Kanboard\Plugin\WeeklyTimeline\Model\TimelineGroupFilterModel;
use Kanboard\Plugin\WeeklyTimeline\TimelineScheduler;
use Kanboard\Plugin\WeeklyTimeline\TimelineSettingsModel;

class TimelineController extends BaseController
{
    public function show()
    {
        $userId = $this->userSession->getId();
        $settings = $this->timelineSettingsModel->get($userId);
        $weekStart = $this->timelineScheduler->getWeekStart();
        $refresh = $this->request->getStringParam('refresh') === '1';
        $newWeek = (int) $settings['week_start'] !== (int) $weekStart;
        $weekend = in_array((int) date('w'), array(0, 6), true);
        $autoRefresh = $newWeek || $weekend;
        if ($newWeek || $refresh) {
            $settings['week_start'] = $weekStart;
            $this->timelineSettingsModel->save($userId, $settings);
        }
        $showWeek = $this->request->getStringParam('week') === '1' || $settings['show_week'] || $refresh;
        $result = $this->timelineScheduler->build($userId, $weekStart, $refresh || $autoRefresh);
        $days = $this->timelineScheduler->getDays($weekStart);
        $today = time();

        $this->response->html($this->helper->layout->app('WeeklyTimeline:timeline/show', array(
            'title' => t('Weekly timeline'),
            'timeline' => $result,
            'days' => $days,
            'today' => $today,
            'show_week' => $showWeek,
            'week_start' => $weekStart,
            'refreshed' => $refresh,
            'auto_refresh' => $autoRefresh,
        )));
    }

    public function config()
    {
        $userId = $this->userSession->getId();
        $settings = $this->timelineSettingsModel->get($userId);
        $groups = $this->groupsWithFilters($userId);
        $values = array(
            'hours_per_day' => $settings['hours_per_day'],
            'min_time_per_task' => $settings['min_time_per_task'],
            'week_start' => $settings['week_start'],
            'show_week' => $settings['show_week'] ? 1 : 0,
            'groups' => empty($groups) ? $this->defaultGroups() : $groups,
        );

        $this->response->html($this->helper->layout->app('WeeklyTimeline:timeline/config', array(
            'title' => t('Weekly timeline configuration'),
            'values' => $values,
            'errors' => array(),
            'projects' => $this->projectOptions($userId),
            'filterOptions' => $this->filterOptions($userId, $values['groups']),
        )));
    }

    public function save()
    {
        $userId = $this->userSession->getId();
        $settings = array(
            'hours_per_day' => $this->request->getRawValue('hours_per_day'),
            'min_time_per_task' => $this->request->getRawValue('min_time_per_task') ?: 0,
            'week_start' => $this->request->getRawValue('week_start') ?: $this->timelineScheduler->getWeekStart(),
            'show_week' => $this->postedCheckboxValue('show_week'),
        );
        $posted = $this->request->getRawValue('groups');
        $postedGroups = is_array($posted) ? $posted : array();
        $storedGroups = $this->groupsWithFilters($userId);
        $filterOptions = $this->filterOptions($userId, $storedGroups);
        $projectOptions = $this->projectOptions($userId);
        $errors = array();
        $groups = array();
        if (empty($postedGroups)) {
            $errors['groups[0][name]'] = t('Create at least one timeline group.');
        }

        foreach ($postedGroups as $groupIndex => $group) {
            if (! is_array($group)) {
                $errors['groups['.$groupIndex.'][name]'] = t('The group is invalid.');
                continue;
            }

            $name = trim((string) ($group['name'] ?? ''));
            if ($name === '') {
                $errors['groups['.$groupIndex.'][name]'] = t('The group name is required.');
            }

            $filters = $this->postedFilters(
                $group,
                isset($storedGroups[$groupIndex]) ? $storedGroups[$groupIndex]['filters'] : array(),
                $projectOptions,
                $filterOptions,
                $groupIndex,
                $errors
            );

            if (empty($filters)) {
                $filterIndex = 0;
                $errors['groups['.$groupIndex.'][filters]['.$filterIndex.'][project_id]'] = t('Select at least one project for the group.');
            }

            $groups[] = array(
                'id' => (int) ($group['id'] ?? 0),
                'name' => $name,
                'project_name' => $this->normalize($group, 'project_name'),
                'label_name' => $this->normalize($group, 'label_name'),
                'tag_name' => $this->normalize($group, 'tag_name'),
                'column_name' => $this->normalize($group, 'column_name'),
                'hours_per_day' => $settings['hours_per_day'],
                'filters' => $filters,
            );
        }

        if (! empty($errors) || empty($groups)) {
            $this->flash->failure(t('Check the timeline configuration.'));
            $this->renderConfig($userId, $postedGroups, $errors);
            return;
        }

        $this->timelineSettingsModel->save($userId, $settings);
        $savedGroups = $this->timelineGroupModel->save($userId, $groups);
        foreach ($savedGroups as $savedGroup) {
            $groupId = (int) $savedGroup['id'];
            if ($groupId > 0) {
                $this->timelineGroupFilterModel->save($userId, $groupId, $savedGroup['filters']);
            }
        }
        $postedIds = array_map(function ($group) {
            return (int) ($group['id'] ?? 0);
        }, $savedGroups);
        $this->removeOrphanedFilters($userId, $postedIds);
        $this->timelineScheduler->build($userId, $settings['week_start'], true);
        $this->flash->success(t('Timeline configuration saved.'));
        $this->response->redirect($this->helper->url->to('TimelineController', 'config', array('plugin' => 'WeeklyTimeline')));
    }

    public function save_row()
    {
        $userId = $this->userSession->getId();
        $posted = $this->request->getRawValue('groups');
        $postedGroups = is_array($posted) ? $posted : array();
        $storedGroups = $this->groupsWithFilters($userId);
        $projectOptions = $this->projectOptions($userId);
        $filterOptions = $this->filterOptions($userId, $storedGroups);
        $errors = array();
        $updatedGroups = array();

        foreach ($postedGroups as $groupIndex => $postedGroup) {
            if (! is_array($postedGroup)) {
                continue;
            }
            $storedGroup = isset($storedGroups[$groupIndex]) && is_array($storedGroups[$groupIndex])
                ? $storedGroups[$groupIndex]
                : $this->emptyGroup();
            $storedGroup['id'] = (int) ($postedGroup['id'] ?? 0);
            $storedGroup['name'] = trim((string) ($postedGroup['name'] ?? $storedGroup['name']));
            $storedGroup['hours_per_day'] = $postedGroup['hours_per_day'] ?? $storedGroup['hours_per_day'];
            $storedGroup['filters'] = $this->postedFilters($postedGroup, $storedGroup['filters'], $projectOptions, $filterOptions, $groupIndex, $errors);
            $updatedGroups[] = $storedGroup;
        }

        if (! empty($errors)) {
            $this->flash->failure(t('Check the timeline configuration.'));
            $this->renderConfig($userId, $postedGroups, $errors);
            return;
        }

        $savedGroups = $this->timelineGroupModel->save($userId, $updatedGroups);
        foreach ($savedGroups as $savedGroup) {
            $groupId = (int) $savedGroup['id'];
            if ($groupId > 0) {
                $this->timelineGroupFilterModel->save($userId, $groupId, $savedGroup['filters']);
            }
        }
        $postedGroupIds = array_map(function ($group) {
            return (int) ($group['id'] ?? 0);
        }, $savedGroups);
        $this->removeOrphanedFilters($userId, $postedGroupIds);
        $this->timelineScheduler->build($userId, $this->timelineScheduler->getWeekStart(), true);
        $this->flash->success(t('Timeline configuration saved.'));
        $this->response->redirect($this->helper->url->to('TimelineController', 'config', array('plugin' => 'WeeklyTimeline')));
    }

    public function saveRow()
    {
        return $this->save_row();
    }

    public function remove()
    {
        $this->checkCSRFParam();
        $userId = $this->userSession->getId();
        $id = $this->request->getIntegerParam('group_id');
        $this->timelineGroupFilterModel->removeByUserAndGroup($userId, $id);
        $this->timelineGroupModel->remove($userId, $id);
        $this->flash->success(t('Timeline group removed.'));
        $this->response->redirect($this->helper->url->to('TimelineController', 'config', array('plugin' => 'WeeklyTimeline')));
    }

    public function confirmRemove()
    {
        $userId = $this->userSession->getId();
        $group = $this->timelineGroupModel->getByUserAndId($userId, $this->request->getIntegerParam('group_id'));
        if (empty($group)) {
            throw new \Kanboard\Core\Controller\PageNotFoundException();
        }
        $this->response->html($this->template->render('WeeklyTimeline:timeline/remove', array('group' => $group)));
    }

    private function emptyGroup()
    {
        return array(
            'id' => 0,
            'name' => '',
            'project_name' => '',
            'label_name' => '',
            'tag_name' => '',
            'column_name' => '',
            'hours_per_day' => 8,
            'filters' => array($this->emptyFilter()),
        );
    }

    private function defaultGroups()
    {
        $groups = array();
        for ($index = 0; $index < 4; $index++) {
            $groups[] = array(
                'id' => 0,
                'name' => t('Group').' '.($index + 1),
                'project_name' => '',
                'label_name' => '',
                'tag_name' => '',
                'column_name' => '',
                'hours_per_day' => 8,
                'filters' => array($this->emptyFilter()),
            );
        }
        return $groups;
    }

    private function emptyFilter()
    {
        return array(
            'project_id' => 0,
            'category_ids' => array(),
            'tag_ids' => array(),
            'included_column_ids' => array(),
            'excluded_column_ids' => array(),
        );
    }

    private function projectOptions($userId)
    {
        $projectIds = $this->userModel->isAdmin($userId)
            ? $this->projectModel->getAllIds()
            : $this->projectPermissionModel->getActiveProjectIds($userId);
        if (empty($projectIds)) {
            return array();
        }
        $projects = $this->projectModel->getAllByIds($projectIds);
        $options = array();
        foreach ($projects as $project) {
            $options[(int) $project['id']] = $project['name'];
        }
        asort($options);
        return $options;
    }

    private function filterOptions($userId, array $groups)
    {
        $options = array();
        foreach ($this->projectOptions($userId) as $projectId => $projectName) {
            $project = $this->projectModel->getById($projectId);
            $options[$projectId] = array(
                'categories' => $this->categoryModel->getList($projectId, false),
                'columns' => $this->columnModel->getList($projectId),
                'tags' => $this->tagModel->getAssignableList($projectId, ! empty($project['enable_global_tags'])),
            );
        }

        foreach ($groups as $group) {
            foreach ($group['filters'] as $filter) {
                $projectId = (int) ($filter['project_id'] ?? 0);
                if ($projectId <= 0 || isset($options[$projectId])) {
                    continue;
                }
                if ($this->projectPermissionModel->isUserAllowed($projectId, $userId)) {
                    $project = $this->projectModel->getById($projectId);
                    $options[$projectId] = array(
                        'categories' => $this->categoryModel->getList($projectId, false),
                        'columns' => $this->columnModel->getList($projectId),
                        'tags' => $this->tagModel->getAssignableList($projectId, ! empty($project['enable_global_tags'])),
                    );
                }
            }
        }
        return $options;
    }

    private function groupsWithFilters($userId)
    {
        $groups = $this->timelineGroupModel->getAllByUser($userId);
        $filters = $this->timelineGroupFilterModel->getAllByUser($userId);
        $filtersByGroup = array();
        foreach ($filters as $filter) {
            $filtersByGroup[(int) $filter['group_id']][] = $filter;
        }

        foreach ($groups as $index => $group) {
            $group['filters'] = isset($filtersByGroup[(int) $group['id']])
                ? $filtersByGroup[(int) $group['id']]
                : array($this->emptyFilter());
            $groups[$index] = $group;
        }

        if (empty($groups)) {
            $groups[] = $this->emptyGroup();
        }

        return $groups;
    }

    private function validateFilter($projectId, array $filter, array $projectOptions, array $filterOptions)
    {
        if ($projectId <= 0 || ! isset($projectOptions[$projectId])) {
            return t('Select an existing project.');
        }

        $selected = array(
            'categories' => $this->postedIds($filter, 'category_ids', 'category_id'),
            'columns' => $this->postedIds($filter, 'included_column_ids', 'column_id'),
            'tags' => $this->postedIds($filter, 'tag_ids', 'tag_id'),
        );
        foreach ($selected as $type => $valueIds) {
            foreach ($valueIds as $valueId) {
                $available = isset($filterOptions[$projectId][$type]) ? $filterOptions[$projectId][$type] : array();
                if (array_key_exists($valueId, $available)) {
                    continue;
                }
                if ($type === 'categories') {
                    return t('The selected category does not belong to the selected project.');
                }
                if ($type === 'columns') {
                    return t('The selected column does not belong to the selected project.');
                }
                return t('The selected tag is not available for the selected project.');
            }
        }

        $excludedColumnIds = $this->postedIds($filter, 'excluded_column_ids');
        if (! empty($excludedColumnIds)) {
            $columns = isset($filterOptions[$projectId]['columns']) ? $filterOptions[$projectId]['columns'] : array();
            foreach ($excludedColumnIds as $columnId) {
                if (! array_key_exists($columnId, $columns)) {
                    return t('The excluded column does not belong to the selected project.');
                }
            }
        }

        $includedColumnIds = $selected['columns'];
        if (! empty($includedColumnIds) && ! empty($excludedColumnIds) && array_intersect($includedColumnIds, $excludedColumnIds)) {
            return t('A column cannot be included and excluded at the same time.');
        }

        return null;
    }

    private function postedFilters(array $group, array $storedFilters, array $projectOptions, array $filterOptions, $groupIndex, array &$errors)
    {
        $postedFilters = isset($group['filters']) && is_array($group['filters']) ? $group['filters'] : array();
        if (empty($postedFilters)) return $storedFilters;
        $filters = array();
        foreach ($postedFilters as $filterIndex => $postedFilter) {
            if (! is_array($postedFilter)) continue;
            $projectId = (int) ($postedFilter['project_id'] ?? 0);
            $columns = isset($filterOptions[$projectId]['columns']) ? $filterOptions[$projectId]['columns'] : array();
            $categories = isset($filterOptions[$projectId]['categories']) ? $filterOptions[$projectId]['categories'] : array();
            $tags = isset($filterOptions[$projectId]['tags']) ? $filterOptions[$projectId]['tags'] : array();
            $included = $this->resolveNames($columns, $this->filterValue($postedFilter, 'included_column_names'), true);
            $excluded = $this->resolveNames($columns, $this->filterValue($postedFilter, 'excluded_column_names'), true);
            $categoryNames = $this->filterValue($postedFilter, 'category_names');
            $tagNames = $this->filterValue($postedFilter, 'tag_names');
            $categoryIds = $this->resolveNames($categories, $categoryNames, true);
            $tagIds = $this->resolveNames($tags, $tagNames, true);
            $unresolvedCategoryNames = $this->unresolvedNames($categories, $categoryNames, $categoryIds);
            $unresolvedTagNames = $this->unresolvedNames($tags, $tagNames, $tagIds);
            $field = 'groups['.$groupIndex.'][filters]['.$filterIndex.'][project_id]';
            if ($projectId <= 0 || ! isset($projectOptions[$projectId])) {
                $errors[$field] = t('Select an existing project.');
                continue;
            }
            $filters[] = array(
                'project_id' => $projectId,
                'included_column_ids' => $included,
                'excluded_column_ids' => $excluded,
                'category_ids' => $categoryIds,
                'tag_ids' => $tagIds,
                'included_column_names' => $this->filterValue($postedFilter, 'included_column_names'),
                'excluded_column_names' => $this->filterValue($postedFilter, 'excluded_column_names'),
                'category_names' => $this->joinNames($categoryIds, $categories, $unresolvedCategoryNames),
                'tag_names' => $this->joinNames($tagIds, $tags, $unresolvedTagNames),
            );
        }
        return $filters;
    }

    private function filterValue(array $filter, $field)
    {
        return trim((string) ($filter[$field] ?? ''));
    }

    private function resolveNames(array $options, $raw, $allowMultiple)
    {
        $parts = array_filter(array_map('trim', preg_split('/;/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY)));
        $ids = array();
        foreach ($parts as $part) {
            $id = (int) $part;
            if ($id <= 0) {
                foreach ($options as $optionId => $label) {
                    if (strcasecmp(trim((string) $label), $part) === 0) {
                        $id = (int) $optionId;
                        break;
                    }
                }
            }
            if ($id > 0 && isset($options[$id])) {
                $ids[] = $id;
            }
        }
        if (! $allowMultiple && count($ids) > 1) {
            return null;
        }
        return array_values(array_unique($ids));
    }

    private function unresolvedNames(array $options, $raw, array $resolvedIds)
    {
        $names = array();
        foreach (array_filter(array_map('trim', preg_split('/;/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY))) as $part) {
            $resolved = false;
            foreach ($resolvedIds as $id) {
                if ($options[$id] === $part || strcasecmp((string) $options[$id], $part) === 0) {
                    $resolved = true;
                    break;
                }
            }
            if (! $resolved) {
                $names[] = $part;
            }
        }
        return array_values(array_unique($names));
    }

    private function joinNames(array $ids, array $options, array $unresolvedNames)
    {
        $names = $unresolvedNames;
        foreach ($ids as $id) {
            $names[] = (string) $options[$id];
        }
        return implode('; ', array_values(array_unique($names)));
    }

    private function postedIds(array $filter, $field, $legacyField = null)
    {
        $values = $filter[$field] ?? ($legacyField !== null ? ($filter[$legacyField] ?? null) : null);
        if ($values === null) {
            $values = array();
        }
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

    private function normalizeFilter(array $filter)
    {
        foreach (array('category_ids', 'tag_ids', 'included_column_ids', 'excluded_column_ids') as $field) {
            $filter[$field] = $this->postedIds($filter, $field);
        }
        return $filter;
    }

    private function normalize(array $group, $field)
    {
        $value = isset($group[$field]) ? trim((string) $group[$field]) : '';
        return $value === '' ? null : $value;
    }

    private function removeOrphanedFilters($userId, array $postedIds)
    {
        foreach ($this->timelineGroupFilterModel->getAllByUser($userId) as $filter) {
            if (! in_array((int) $filter['group_id'], $postedIds, true)) {
                $this->timelineGroupFilterModel->removeByUserAndGroup($userId, (int) $filter['group_id']);
            }
        }
    }

    private function postedCheckboxValue($name)
    {
        $value = $this->request->getRawValue($name);
        if (is_array($value)) {
            $value = end($value);
        }

        return in_array(strtolower(trim((string) $value)), array('1', 'true', 'yes', 'on'), true);
    }

    private function renderConfig($userId, array $postedGroups, array $errors)
    {
        $settings = $this->timelineSettingsModel->get($userId);
        $groups = array();
        foreach ($postedGroups as $groupIndex => $group) {
            if (! is_array($group)) {
                $group = array();
            }
            $group['id'] = (int) ($group['id'] ?? 0);
            $group['filters'] = isset($group['filters']) && is_array($group['filters']) ? $group['filters'] : array($this->emptyFilter());
            foreach ($group['filters'] as $filterIndex => $filter) {
                if (is_array($filter)) {
                    $group['filters'][$filterIndex] = $this->normalizeFilter($filter);
                }
            }
            $groups[] = $group;
        }
        if (empty($groups)) {
            $groups[] = $this->emptyGroup();
        }

        $this->response->html($this->helper->layout->app('WeeklyTimeline:timeline/config', array(
            'title' => t('Weekly timeline configuration'),
            'values' => array(
                'hours_per_day' => $this->request->getRawValue('hours_per_day'),
                'min_time_per_task' => $this->request->getRawValue('min_time_per_task') ?: 0,
                'week_start' => $this->request->getRawValue('week_start') ?: $settings['week_start'],
                'show_week' => $this->postedCheckboxValue('show_week') ? 1 : 0,
                'groups' => $groups,
            ),
            'errors' => $errors,
            'projects' => $this->projectOptions($userId),
            'filterOptions' => $this->filterOptions($userId, $groups),
        )));
    }
}
