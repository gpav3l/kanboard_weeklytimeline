<?php
$groups = $values['groups'];
$options = $filterOptions;
function wt_value($filter, $field)
{
    return isset($filter[$field]) ? trim((string) $filter[$field]) : '';
}
function wt_ids($filter, $field, $nameField)
{
    $value = wt_value($filter, $nameField);
    if ($value !== '') return $value;
    $names = isset($filter[$nameField]) ? trim((string) $filter[$nameField]) : '';
    if ($names !== '') return $names;
    $ids = $filter[$field] ?? array();
    return implode('; ', array_filter(array_map('intval', is_array($ids) ? $ids : array($ids))));
}
function wt_option_id($list, $name)
{
    foreach ($list as $id => $label) if (strcasecmp(trim((string) $label), trim((string) $name)) === 0) return (int) $id;
    return 0;
}
function wt_resolve($list, $raw, $allowMultiple)
{
    $parts = array_filter(array_map('trim', preg_split('/;/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY)));
    $ids = array();
    foreach ($parts as $part) {
        $id = (int) $part;
        if ($id <= 0) $id = wt_option_id($list, $part);
        if ($id > 0 && isset($list[$id])) $ids[] = $id;
    }
    if (! $allowMultiple && count($ids) > 1) return null;
    return array_values(array_unique($ids));
}
function wt_display_ids(array $list, $raw)
{
    $parts = array_filter(array_map('trim', preg_split('/;/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY)));
    $names = array();
    foreach ($parts as $part) {
        $id = (int) $part;
        if ($id > 0 && isset($list[$id])) $names[] = $list[$id];
        else $names[] = $part;
    }
    return implode('; ', $names);
}
function wt_field($field, $label, $value, $placeholder)
{
    echo '<td><input type="text" name="'.$field.'" value="'.htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8').'" placeholder="'.htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8').'" data-timeline-filter-field></td>';
}
function wt_single_field($field, $label, $value, $placeholder)
{
    echo '<td><input type="text" name="'.$field.'" value="'.htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8').'" placeholder="'.htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8').'" data-timeline-filter-field data-single="1"></td>';
}
?>
<div class="page-header">
    <h2><?= t('Weekly timeline configuration') ?></h2>
    <ul>
        <li><?= $this->url->icon('calendar', t('Timeline'), 'TimelineController', 'show', array('plugin' => 'WeeklyTimeline', 'v' => 2)) ?></li>
        <li><?= $this->url->icon('refresh', t('Refresh timeline / start new week'), 'TimelineController', 'show', array('refresh' => 1, 'plugin' => 'WeeklyTimeline')) ?></li>
    </ul>
</div>

<form method="post" action="<?= $this->url->href('TimelineController', 'save', array('plugin' => 'WeeklyTimeline')) ?>" autocomplete="off">
    <?= $this->form->csrf() ?>
    <?= $this->form->label(t('Total hours per day'), 'hours_per_day') ?>
    <?= $this->form->number('hours_per_day', $values, $errors, array('required', 'min="0"', 'max="24"', 'step="0.25"')) ?>
    <?= $this->form->label(t('Minimum hours per task'), 'min_time_per_task') ?>
    <?= $this->form->number('min_time_per_task', $values, $errors, array('min="0"', 'max="24"', 'step="0.25"')) ?>
    <?= $this->form->checkbox('show_week', t('Open the timeline in week view by default'), 1, ! empty($values['show_week'])) ?>
    <p class="form-help"><?= t('Use ; to separate column, category and tag names. Empty include/exclude fields allow or ignore all columns. Categories and tags match any item in their list.') ?></p>
    <?php foreach ($groups as $groupIndex => $group): ?>
        <fieldset class="timeline-group" data-group="<?= (int) $groupIndex ?>">
            <input type="hidden" name="groups[<?= (int) $groupIndex ?>][id]" value="<?= (int) ($group['id'] ?? 0) ?>">
            <div class="timeline-group-name">
                <label for="group-name-<?= (int) $groupIndex ?>"><?= t('Group name') ?></label>
                <input id="group-name-<?= (int) $groupIndex ?>" type="text" name="groups[<?= (int) $groupIndex ?>][name]" value="<?= htmlspecialchars((string) ($group['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
            </div>
            <div class="timeline-config-table-wrap">
                <table class="timeline-config-table">
                    <thead>
                        <tr>
                            <th><?= t('Project (combobox)') ?></th>
                            <th><?= t('Search columns') ?></th>
                            <th><?= t('Ignore columns') ?></th>
                            <th><?= t('Categories') ?></th>
                            <th><?= t('Tags') ?></th>
                            <th><?= t('Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody class="timeline-filter-rows">
                        <?php foreach ($group['filters'] as $filterIndex => $filter): ?>
                            <?php $projectId = (int) ($filter['project_id'] ?? 0); $projectOptions = isset($options[$projectId]) ? $options[$projectId] : array(); ?>
                            <tr class="timeline-filter" data-filter-index="<?= (int) $filterIndex ?>">
                                <td>
                                    <select name="groups[<?= (int) $groupIndex ?>][filters][<?= (int) $filterIndex ?>][project_id]" class="timeline-select timeline-project-select" required>
                                        <option value=""><?= t('Select project') ?></option>
                                        <?php foreach ($projects as $projectValueId => $projectName): ?>
                                            <option value="<?= (int) $projectValueId ?>"<?= $projectId === (int) $projectValueId ? ' selected' : '' ?>><?= $this->text->e($projectName) ?></option>
                                        <?php endforeach ?>
                                    </select>
                                </td>
                                <?php wt_field('groups['.$groupIndex.'][filters]['.$filterIndex.'][included_column_names]', t('Search columns'), wt_display_ids($projectOptions['columns'] ?? array(), wt_ids($filter, 'included_column_ids', 'included_column_names')), t('e.g. Progress; Ready')) ?>
                                <?php wt_field('groups['.$groupIndex.'][filters]['.$filterIndex.'][excluded_column_names]', t('Ignore columns'), wt_display_ids($projectOptions['columns'] ?? array(), wt_ids($filter, 'excluded_column_ids', 'excluded_column_names')), t('e.g. Done')) ?>
                                <?php wt_field('groups['.$groupIndex.'][filters]['.$filterIndex.'][category_names]', t('Categories'), wt_display_ids($projectOptions['categories'] ?? array(), wt_ids($filter, 'category_ids', 'category_names')), t('Cat1; Cat2')) ?>
                                <?php wt_field('groups['.$groupIndex.'][filters]['.$filterIndex.'][tag_names]', t('Tags'), wt_display_ids($projectOptions['tags'] ?? array(), wt_ids($filter, 'tag_ids', 'tag_names')), t('Tag1; Tag2')) ?>
                                <td class="timeline-row-actions">
                                    <button type="button" class="btn js-remove-timeline-row"><?= t('Delete') ?></button>
                                </td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <button type="button" class="btn js-add-timeline-row"><?= t('Add project row') ?></button>
            <?php if (! empty($group['id'])): ?>
                <div class="timeline-group-actions"><?= $this->modal->confirm('trash-o', t('Remove group'), 'TimelineController', 'confirmRemove', array('group_id' => (int) $group['id'], 'plugin' => 'WeeklyTimeline')) ?></div>
            <?php endif ?>
        </fieldset>
    <?php endforeach ?>
    <div class="timeline-group-actions timeline-actions-bottom">
        <button type="button" class="btn js-add-timeline-group"><?= t('Add group') ?></button>
        <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
    </div>
</form>

<script type="text/template" id="timeline-row-template">
    <tr class="timeline-filter" data-filter-index="__FILTER__">
        <td><select name="groups[__GROUP__][filters][__FILTER__][project_id]" class="timeline-select timeline-project-select" required><option value="">Select project</option>
            <?php foreach ($projects as $projectId => $projectName): ?><option value="<?= (int) $projectId ?>"><?= $this->text->e($projectName) ?></option><?php endforeach ?>
        </select></td>
        <td><input type="text" name="groups[__GROUP__][filters][__FILTER__][included_column_names]" placeholder="e.g. Progress; Ready" data-timeline-filter-field></td>
        <td><input type="text" name="groups[__GROUP__][filters][__FILTER__][excluded_column_names]" placeholder="e.g. Done" data-timeline-filter-field></td>
        <td><input type="text" name="groups[__GROUP__][filters][__FILTER__][category_names]" placeholder="Cat1; Cat2" data-timeline-filter-field></td>
        <td><input type="text" name="groups[__GROUP__][filters][__FILTER__][tag_names]" placeholder="Tag1; Tag2" data-timeline-filter-field></td>
        <td class="timeline-row-actions"><button type="button" class="btn js-remove-timeline-row">Delete</button></td>
    </tr>
</script>
<script type="text/template" id="timeline-group-template">
    <fieldset class="timeline-group" data-group="__GROUP__">
        <input type="hidden" name="groups[__GROUP__][id]" value="0">
        <div class="timeline-group-name"><label for="group-name-__GROUP__">Group name</label><input id="group-name-__GROUP__" type="text" name="groups[__GROUP__][name]" value="New group" required></div>
        <div class="timeline-config-table-wrap"><table class="timeline-config-table"><thead><tr><th>Project (combobox)</th><th>Search columns</th><th>Ignore columns</th><th>Categories</th><th>Tags</th><th>Row</th></tr></thead><tbody class="timeline-filter-rows"></tbody></table></div>
        <button type="button" class="btn js-add-timeline-row">Add project row</button>
    </fieldset>
</script>
