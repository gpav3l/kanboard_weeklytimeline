<?php
use Kanboard\Plugin\WeeklyTimeline\TimelineScheduler;

$days = $timeline['days'];
$dayLabels = array(t('Monday'), t('Tuesday'), t('Wednesday'), t('Thursday'), t('Friday'));
$dayOfWeek = (int) date('w', $today);
$visibleDays = range(1, TimelineScheduler::WEEK_DAYS);
$isTodayColumn = $dayOfWeek >= 1 && $dayOfWeek <= 5;
$priorityLabels = array(
    0 => t('lowest'),
    1 => t('low'),
    2 => t('high'),
    3 => t('highest'),
);
?>
<div class="weekly-timeline"
     data-week-key="<?= $this->text->e(date('Y-m-d', (int) $week_start)) ?>"
     data-initial-weekday="<?= $dayOfWeek ?>"
     data-initial-weekend="<?= $dayOfWeek === 0 || $dayOfWeek === 6 ? '1' : '0' ?>">
<div class="page-header">
    <h2><?= t('Weekly timeline') ?></h2>
    <ul>
        <li><?= $this->url->icon('cog', t('Configuration'), 'TimelineController', 'config', array('plugin' => 'WeeklyTimeline')) ?></li>
    </ul>
</div>

<div class="weekly-timeline-summary">
    <span><?= t('Daily capacity') ?>: <?= $this->text->e((string) $timeline['settings']['hours_per_day']) ?> <?= t('hours') ?></span>
    <?php $totalTasks = 0; foreach ($timeline['days'] as $dayTasks) { $totalTasks += count($dayTasks); } ?>
    <span><?= t('Total tasks') ?>: <?= $totalTasks ?></span>
    <span class="weekly-timeline-priority-legend">
        <?= t('Priority') ?>:
        <?php for ($level = 3; $level >= 0; $level--): ?>
            <span class="timeline-priority timeline-priority-<?= $level ?>"
                  title="<?= $this->text->e(t('Priority').' P'.$level.' ('.$priorityLabels[$level].')') ?>">P<?= $level ?></span>
        <?php endfor ?>
    </span>
</div>

<?php if (! empty($timeline['skipped_tasks'])): ?>
    <div class="alert alert-warning">
        <?= t('Scheduled tasks below the minimum time per task are skipped:') ?>
        <strong><?= (int) $timeline['skipped_tasks'] ?></strong>
    </div>
<?php endif ?>

<?php if (empty($timeline['groups'])): ?>
    <div class="alert alert-info"><?= t('Create groups in the timeline configuration to schedule tasks.') ?></div>
<?php else: ?>
    <div class="weekly-timeline-table-wrap">
    <table class="weekly-timeline-table">
        <thead>
            <tr>
                <th><?= t('Group') ?></th>
                <?php foreach ($dayLabels as $index => $label): if (! in_array($index + 1, $visibleDays, true)) continue; ?>
                    <th class="<?= $isTodayColumn && $dayOfWeek === $index + 1 ? 'is-today' : '' ?>">
                        <?= $label ?>
                        <span class="timeline-workload">(<?= number_format($timeline['workload'][$index + 1] ?? 0, 2, '.', '') ?> h <?= t('per task') ?>)</span>
                    </th>
                <?php endforeach ?>
                <th><?= t('Summary') ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($timeline['groups'] as $group): ?>
            <tr>
                <th>
                    <?= $this->text->e($group['name']) ?>
                </th>
        <?php foreach ($visibleDays as $day): ?>
                    <td class="<?= $isTodayColumn && $dayOfWeek === $day ? 'is-today' : '' ?>">
                        <?php foreach ($days[$day] as $task): if ((int) $task['group_id'] !== (int) $group['id']) continue; ?>
                            <div class="timeline-task timeline-task-<?= $this->text->e($task['task_status']) ?>"
                                 title="<?= $task['status_reason'] ? $this->text->e($task['status_reason']) : '' ?>">
                                <?php if ($task['color_id']): ?><span class="timeline-color" style="background:#<?= $this->text->e($task['color_id']) ?>"></span><?php endif ?>
                                <?php
                                    $priority = (int) ($task['priority'] ?? 0);
                                    $priorityLevel = in_array($priority, array(0, 1, 2, 3), true) ? (string) $priority : 'other';
                                    $priorityLabel = $priorityLabels[$priority] ?? '';
                                    $priorityText = ($priority >= 0 ? 'P'.$priority : '-P'.abs($priority)).($priorityLabel !== '' ? ' ('.$priorityLabel.')' : '');
                                ?>
                                <span class="timeline-priority timeline-priority-<?= $priorityLevel ?>"
                                      title="<?= $this->text->e(t('Priority').' '.$priorityText) ?>"><?= $this->text->e($priority >= 0 ? 'P'.$priority : '-P'.abs($priority)) ?></span>
                                <?= $this->url->link($this->text->e($task['task_title']), 'TaskViewController', 'show', array('task_id' => $task['task_id'])) ?><br>
                                <small><?= $this->text->e($task['project_name']) ?><?= $task['column_name'] ? ' / '.$this->text->e($task['column_name']) : '' ?></small>
                                <?php if ($task['status_reason']): ?><br><small><?= $this->text->e($task['status_reason']) ?></small><?php endif ?>
                            </div>
                        <?php endforeach ?>
                    </td>
                <?php endforeach ?>
                <td><?= (int) $group['task_count'] ?> <?= t('tasks') ?><br><small><?= $this->text->e($group['project_name'] ?: t('All projects')) ?><?= $group['label_name'] ? ' / '.$this->text->e($group['label_name']) : '' ?><?= $group['tag_name'] ? ' / '.$this->text->e($group['tag_name']) : '' ?></small></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    </div>
<?php endif ?>
</div>
