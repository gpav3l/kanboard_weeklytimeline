# Weekly Timeline

Configurable Monday-to-Friday timeline for tasks assigned to the current
Kanboard user. The plugin stores a per-user weekly snapshot so an open week
does not reshuffle while the user is working through it.

## Setup

Copy this directory to `kanboard/plugins/WeeklyTimeline` and open
**My dashboard → Weekly timeline**. The plugin creates its own tables on
first load. Groups, capacity settings, display preference, and the current
week snapshot are stored per user. The timeline link is available from the
top-bar menu; configuration is at `/timeline/config`.

## Configuration

A user can create multiple named groups. A group is shown as its own timeline
row and can contain multiple project filters. Each project row has:

- **Search columns**: semicolon-separated columns to search; blank searches all columns.
- **Ignore columns**: semicolon-separated columns to skip; blank ignores nothing.
- **Categories**: semicolon-separated category names; blank has no category restriction.
- **Tags**: semicolon-separated tag names; blank has no tag restriction.

Projects, columns, categories, and tags use a project-aware selector rather
than free-form project input. A task matches a project row when its project,
column inclusion/exclusion, category, and tag requirements all match. Category
and tag requirements are **any** matches within their respective lists. The
same task may appear in more than one group when it matches each group's
filters.

Global settings include daily capacity, minimum hours per task, and whether
the page opens in week view by default. The **Refresh timeline / start new
week** button forces a new snapshot and signals that a new week begins.

## Timeline lifecycle and refresh

The Monday–Friday schedule is fixed for the current week. On ordinary views,
lifecycle changes do not move tasks or rebalance neighboring days. Instead,
the stored snapshot is checked on render:

- closed tasks remain visible as disabled;
- tasks reassigned to another user remain visible as disabled;
- tasks moved into an ignored column remain visible as disabled;
- deleted tasks remain visible as removed;
- tasks that no longer match their group filters remain visible as disabled.

Only a refresh removes those entries and reschedules the remaining tasks.
Refresh happens automatically on the first access to a new week and when the
timeline is accessed on Saturday or Sunday. A timeline already open in the
browser also polls once per minute and reloads if the week changes or the day
crosses into the weekend. Manual refresh is available from the configuration
page.

Snapshots are keyed by user, timeline group, week, and task, so a task can be
stored independently in the current and next week's plans.

New tasks are intentionally not inserted into the current week automatically;
they enter the schedule on the next refresh/week cycle.

## Task balance logic

The scheduler runs three passes:

1. **Per-group distribution** — group tasks into priority buckets and spread
   each group evenly across Monday through Friday.
2. **Merged global placement** — merge the group plans using oldest creation
   date first, higher numeric Kanboard priority when dates are equal, then
   lower task ID. Choose days with lower total load, avoid putting high
   priority tasks from different groups together, and balance group counts
   across the week.
3. **Threshold fine-tuning** — enforce `daily capacity =
   hours_per_day / min_time_per_task`. Move tasks to neighboring days when
   possible; otherwise skip them and display the skipped-task warning.

Only open tasks assigned to the current user are eligible. The balancing
rules are also recorded in `BALANCING_RULES.txt`.

## Display

The view defaults to today and supports a Monday–Friday week view. Each cell
shows daily capacity per task, task links, project/column context, and any
disabled/removed reason. Disabled items are visually muted and struck through
until the next refresh.
