{{--
    The schedule rules, said in the browser as the date or time changes, with no request. The
    server still decides on submit (BloodDriveSchedule), so these are advice, not a gate. The
    numbers and wording are BloodDriveSchedule's and BloodDriveSchedulePickers's.

    Variables:
      $prefix        the state path the start and end live under ("data", or the modal's)
      $floorNextHour true for a new drive: it may not start before the next full hour
--}}
<div
    x-data="{
        messages: [],
        prefix: @js($prefix),
        floorNextHour: @js($floorNextHour),
        check() {
            const parse = (value) => new Date(String(value).replace(' ', 'T'));
            const startValue = $wire.$get(this.prefix + '.start');
            const endValue = $wire.$get(this.prefix + '.end');
            const start = startValue ? parse(startValue) : null;
            const end = endValue ? parse(endValue) : null;
            const out = [];
            const now = new Date();
            now.setSeconds(0, 0);

            if (start && ! isNaN(start)) {
                if (start < now) {
                    out.push('Start: a blood drive cannot start in the past.');
                } else if (this.floorNextHour) {
                    const nextHour = new Date(now);
                    nextHour.setMinutes(0);
                    nextHour.setHours(nextHour.getHours() + 1);
                    if (start < nextHour) out.push('Start: a new drive cannot start before the next full hour.');
                }
                if (![0, 30].includes(start.getMinutes())) out.push('Start: pick a time on the hour or the half hour (:00 or :30).');
            }

            if (end && ! isNaN(end)) {
                if (![0, 30].includes(end.getMinutes())) out.push('End: pick a time on the hour or the half hour (:00 or :30).');

                if (start && ! isNaN(start)) {
                    const minutes = (end - start) / 60000;
                    if (minutes <= 0) out.push('End: the end must be after the start.');
                    else if (minutes < 60) out.push('End: a blood drive must last at least 1 hour.');
                    else if (minutes > 1440) out.push('End: a blood drive can last at most 24 hours.');
                }
            }

            this.messages = out;
        },
        init() {
            this.check();
            $wire.$watch(this.prefix + '.start', () => this.check());
            $wire.$watch(this.prefix + '.end', () => this.check());
        },
    }"
    class="-mt-2"
>
    <template x-if="messages.length > 0">
        <div role="alert" class="text-sm text-danger-600 dark:text-danger-400">
            <template x-for="message in messages" :key="message">
                <p class="m-0" x-text="message"></p>
            </template>
        </div>
    </template>
</div>
