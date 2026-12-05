{{--
    A warning, said in the browser as the choice is made, with no request: the time the
    donation attempt began falls outside the hours of the blood drive it is linked to. It also
    sets the time to now whenever "already began" is chosen. It is
    advice and not a gate (the server records it and does not refuse), so staff who were too
    busy to record in real time are not stopped.

    Variables:
      $windows  the drives on the list, by id: start and end as "Y-m-d H:i", and a label
--}}
<div
    x-data="{
        windows: @js($windows),
        warning: '',
        learn(detail) {
            this.windows[detail.id] = { start: detail.start, end: detail.end, label: detail.label };
            this.check();
        },
        parse(value) {
            return new Date(String(value).replace(' ', 'T'));
        },
        check() {
            this.warning = '';

            const id = $wire.$get('data.from_blood_drive_id');

            if ($wire.$get('data.source') !== 'drive' || ! id || ! this.windows[id]) {
                return;
            }

            const mode = $wire.$get('data.start_mode');
            const stated = $wire.$get('data.started_at');
            const when = mode === 'earlier' ? (stated ? this.parse(stated) : null) : new Date();

            if (! when || isNaN(when)) {
                return;
            }

            const window = this.windows[id];

            if (when < this.parse(window.start) || when > this.parse(window.end)) {
                this.warning = 'This time is outside the hours of the drive (' + window.label + '). You can still record it; it is kept on the attempt as outside the drive.';
            }
        },
        // The moment now, in the picker's own format (local time, to the minute).
        stamp() {
            const now = new Date();
            const two = (value) => String(value).padStart(2, '0');

            return now.getFullYear() + '-' + two(now.getMonth() + 1) + '-' + two(now.getDate())
                + ' ' + two(now.getHours()) + ':' + two(now.getMinutes());
        },
        init() {
            this.check();

            // Choosing already began starts the time at now, every time it is chosen; staff
            // then move it back to when the attempt really began.
            $wire.$watch('data.start_mode', (mode) => {
                if (mode === 'earlier') {
                    $wire.$set('data.started_at', this.stamp(), false);
                }
            });

            ['source', 'from_blood_drive_id', 'start_mode', 'started_at'].forEach((key) => {
                $wire.$watch('data.' + key, () => this.check());
            });
        },
    }"
    x-on:drive-chosen.window="learn($event.detail)"
>
    <template x-if="warning !== ''">
        <div role="alert" class="text-sm text-warning-700 dark:text-warning-400">
            <p class="m-0" x-text="warning"></p>
        </div>
    </template>
</div>