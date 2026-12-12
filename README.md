# Weekly Timeline

Configurable Monday-to-Friday timeline for tasks assigned to the current
Kanboard user. The plugin stores a per-user weekly snapshot so an open week
does not reshuffle while the user is working through it.

## Setup

Copy this directory to `kanboard/plugins/WeeklyTimeline` and open
**My dashboard → Weekly timeline**. The plugin creates its own tables on
first load. Groups, capacity settings, and the current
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

Global settings include daily capacity and minimum hours per task. The
timeline always shows the full Monday–Friday week; there is no single-day
view. The **Refresh timeline / start new week** button forces a new snapshot
and signals that a new week begins.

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

Priority also shapes the week. When the planned tasks do not all share the same
priority, the highest-priority work may take an earlier day even if that day
already carries one more task than the lightest day, so urgent work gathers at
the start of the week while the per-day counts still stay within one task of
each other. When every task has the same priority this bias is not applied and
the week is spread evenly.

### Subtasks

When an eligible task owns a subtask list, the task itself is no longer
planned as a single item. Each open subtask (status **Todo** or **In
progress**) is planned like a task of its own, so it takes its own slot in the
balancing passes and counts against the daily capacity. The weekly timeline
shows those entries as `<task name>:<subtask name>` and they link to the parent
task.

A task whose subtasks are all **Done** has no open subtask left, so it keeps a
single task entry. Doing a subtask disables its entry in an already open snapshot
until the next refresh; the refresh drops it and reschedules the remaining
subtasks. The same applies when a subtask is deleted.

Subtasks are sequential: subtask *n* may only be started after subtask *n-1* is
done, so the scheduler never places subtask *n* on an earlier day than subtask
*n-1*. To keep the workload even, all items are spread across Monday–Friday
first and a task's subtasks then reuse those already-assigned days in order
(earliest day to the first subtask, and so on). The daily counts are unchanged,
so a long chain is spread over the whole week instead of piling its tail onto
Friday.

## Display

The view defaults to a Monday–Friday week view. Each cell shows daily capacity
per task, task links, project/column context, and any disabled/removed reason.
Disabled items are visually muted and struck through until the next refresh.

Every task and subtask shows its priority through the colour of the entry's left
border, using Kanboard's four-level priority scale: **P0** (lowest, grey),
**P1** (blue), **P2** (yellow) and **P3** (highest, red). Hovering an entry shows
the level name, and a subtask uses the priority of its parent task. A small
legend next to the timeline summary repeats the colours so the levels can be read
at a glance.

Inside a cell the entries are ordered highest priority first (**P3** down to
**P0**), then older tasks before newer ones when the priority is equal, with
tasks whose id is lower first; a task's subtasks keep their work order.
