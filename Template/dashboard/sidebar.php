<li <?= $this->app->checkMenuSelection('TimelineController', 'show', 'WeeklyTimeline') ?>>
    <?= $this->url->icon('calendar', t('Weekly timeline'), 'TimelineController', 'show', array('plugin' => 'WeeklyTimeline')) ?>
</li>
