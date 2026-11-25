document.addEventListener('DOMContentLoaded', function () {
    function localWeekStart(date) {
        var mondayIndex = (date.getDay() + 6) % 7;
        var monday = new Date(date.getFullYear(), date.getMonth(), date.getDate() - mondayIndex);
        var year = monday.getFullYear();
        var month = String(monday.getMonth() + 1).padStart(2, '0');
        var day = String(monday.getDate()).padStart(2, '0');
        return year + '-' + month + '-' + day;
    }
    function watchTimeline() {
        var timeline = document.querySelector('.weekly-timeline[data-week-key][data-initial-weekday]');
        if (! timeline) return;
        var initialWeekday = Number(timeline.dataset.initialWeekday);
        var initialWeekend = timeline.dataset.initialWeekend === '1';
        setInterval(function () {
            var now = new Date();
            var weekday = now.getDay();
            var weekend = weekday === 0 || weekday === 6;
            if (localWeekStart(now) !== timeline.dataset.weekKey ||
                (weekend && !initialWeekend && initialWeekday !== 0 && initialWeekday !== 6)) {
                window.location.reload();
            }
        }, 60000);
    }

    watchTimeline();

    function addRow(group) {
        var table = group.querySelector('.timeline-filter-rows');
        if (! table || ! group.dataset.group) return;
        var index = 0;
        table.querySelectorAll('.timeline-filter').forEach(function (row) {
            var value = parseInt(row.dataset.filterIndex, 10);
            if (! isNaN(value) && value >= index) index = value + 1;
        });
        var template = document.getElementById('timeline-row-template');
        if (! template) return;
        var html = template.innerHTML
            .replace(/__GROUP__/g, String(group.dataset.group))
            .replace(/__FILTER__/g, String(index));
        var holder = document.createElement('tbody');
        holder.innerHTML = html;
        var row = holder.querySelector('.timeline-filter');
        if (! row) return;
        row.dataset.filterIndex = String(index);
        row.style.display = '';
        table.appendChild(row);
    }
    function addGroup() {
        var groups = Array.prototype.slice.call(document.querySelectorAll('.timeline-group'));
        var used = {};
        groups.forEach(function (group) { used[group.dataset.group] = true; });
        var index = 0;
        while (used[String(index)]) index += 1;
        var html = document.getElementById('timeline-group-template').innerHTML.replace(/__GROUP__/g, index);
        var anchor = groups[groups.length - 1] || document.querySelector('.timeline-group-actions');
        if (! anchor) return;
        anchor.insertAdjacentHTML('afterend', html);
        addRow(document.querySelector('.timeline-group[data-group="' + index + '"]'));
    }
    window.wtAddGroup = addGroup;
    document.addEventListener('click', function (event) {
        if (event.target.closest('.js-add-timeline-group')) {
            addGroup();
            return;
        }
        var add = event.target.closest('.js-add-timeline-row');
        if (add) {
            addRow(add.closest('.timeline-group'));
            return;
        }
        var remove = event.target.closest('.js-remove-timeline-row');
        if (remove) {
            var row = remove.closest('.timeline-filter');
            var group = remove.closest('.timeline-group');
            if (group.querySelectorAll('.timeline-filter').length > 1) row.remove();
            else row.querySelectorAll('input, select').forEach(function (field) { field.value = ''; });
        }
    });
});
