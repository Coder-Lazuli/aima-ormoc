{{--
    R8.4: a single-page create form keeps its draft by itself. The first time after 15 seconds, then every 30, only if the form has
    changed since it was last kept (or since it opened), the page's keepDraft() is called; it does not validate and does not draw the page again.
    The state compared is the whole form, so the call is made when anything changes, and the server keeps only what the form lists.
    Nothing is shown: a draft is not something to watch.
--}}
<div
    x-data="{
        last: null,
        first: null,
        timer: null,
        state() {
            return JSON.stringify($wire.$get('data') ?? {});
        },
        start() {
            this.last = this.state();
            // The first look comes soon, so a form left right after being started is not lost; then it is every 30 seconds.
            this.first = setTimeout(() => {
                this.keep();
                this.timer = setInterval(() => this.keep(), 30000);
            }, 15000);
        },
        async keep() {
            const now = this.state();

            if (now === this.last) {
                return;
            }

            try {
                await $wire.keepDraft();
                this.last = now;
            } catch (error) {
                // Tried again at the next tick; a draft not kept is not an error to show.
            }
        },
        destroy() {
            clearTimeout(this.first);
            clearInterval(this.timer);
        },
    }"
    x-init="start()"
></div>