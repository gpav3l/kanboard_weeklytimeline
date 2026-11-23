<div class="page-header">
    <h2><?= t('Remove timeline group') ?></h2>
</div>

<div class="confirm">
    <p class="alert alert-info">
        <?= t('Do you really want to remove this group: "%s"?', $this->text->e($group['name'])) ?>
    </p>
    <?= $this->modal->confirmButtons(
        'TimelineController',
        'remove',
        array('group_id' => (int) $group['id'], 'plugin' => 'WeeklyTimeline')
    ) ?>
</div>
