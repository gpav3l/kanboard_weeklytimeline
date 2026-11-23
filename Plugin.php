<?php

namespace Kanboard\Plugin\WeeklyTimeline;

use Kanboard\Core\Plugin\Base;

class Plugin extends Base
{
    public function initialize()
    {
        try {
            $this->route->addRoute('timeline', 'TimelineController', 'show', 'WeeklyTimeline');
            $this->route->addRoute('timeline/config', 'TimelineController', 'config', 'WeeklyTimeline');
            $this->route->addRoute('timeline/config/v2', 'TimelineController', 'config', 'WeeklyTimeline');
            $this->route->addRoute('timeline/config/save', 'TimelineController', 'save', 'WeeklyTimeline');
            $this->route->addRoute('timeline/config/save_row', 'TimelineController', 'save_row', 'WeeklyTimeline');
            $this->route->addRoute('timeline/config/confirm-remove/:group_id', 'TimelineController', 'confirmRemove', 'WeeklyTimeline');
            $this->route->addRoute('timeline/config/remove/:group_id', 'TimelineController', 'remove', 'WeeklyTimeline');
            $this->template->hook->attach('template:dashboard:page-header:menu', 'WeeklyTimeline:dashboard/menu');
            $this->hook->on('template:layout:css', array(
                'template' => 'plugins/WeeklyTimeline/Assets/css/weeklytimeline.css',
                'variables' => array(),
            ));
            $this->hook->on('template:layout:js', array(
                'template' => 'plugins/WeeklyTimeline/Assets/js/weeklytimeline.js',
                'variables' => array(),
            ));
        } catch (\Throwable $e) {
            if (isset($this->logger)) {
                $this->logger->critical('WeeklyTimeline: '.$e->getMessage());
            }
        }
    }

    public function getPluginName()
    {
        return 'Weekly Timeline';
    }

    public function getPluginDescription()
    {
        return 'Configurable Monday-to-Friday task timeline for the current user.';
    }

    public function getPluginAuthor()
    {
        return 'Pavel Gorbokonenko + Ai';
    }

    public function getPluginVersion()
    {
        return '1.0.0';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.57';
    }

    public function getPluginHomepage()
    {
        return 'https://github.com/yourname/kanboard-task-timetracking';
    }

    public function getClasses()
    {
        return array(
            'Plugin\WeeklyTimeline\Model' => array(
                'TimelineGroupModel',
                'TimelineGroupFilterModel',
                'TimelineSnapshotModel',
            ),
            'Plugin\WeeklyTimeline' => array(
                'TimelineSettingsModel',
                'TaskFinder',
                'TimelineScheduler',
            ),
        );
    }
}
