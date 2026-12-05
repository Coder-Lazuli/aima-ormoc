// R8.3 (B168): the header search of the facility panel. Plain Alpine, no Livewire: "/" focuses the box from any page where no field
// has the focus, typing asks the server (after a pause: the browser cannot know what the facility holds), and a result opens its page.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('universalSearch', (config) => ({
        url: config.url,
        minimum: config.minimum ?? 3,
        q: '',
        // The panel's pages and actions, matched here at once; the server's answer adds the rest below them.
        catalog: config.catalog ?? [],
        local: [],
        server: [],
        groups: [],
        current: '',
        active: -1,
        // Whether the marked result is only the first one, marked by itself, and not one the person chose.
        auto: true,
        open: false,
        busy: false,
        message: '',
        latest: 0,
        asked: '',
        answered: '',
        waiting: false,

        // "/" from a page where no field, window or editable text has the focus; a modifier key leaves it to the browser. It is
        // matched by the character, so it works where "/" is Shift+7, and stopping the key stops Firefox's Quick Find.
        shortcut(event) {
            if (event.key !== '/' || event.ctrlKey || event.altKey || event.metaKey || event.isComposing) return;

            const target = event.target;

            if (target && typeof target.closest === 'function' && target.closest('input, textarea, select, [contenteditable]:not([contenteditable=false]), .fi-modal')) return;

            event.preventDefault();
            this.$refs.box?.focus();
            this.$refs.box?.select();
        },

        // A blood type (A+, AB-) is the one search shorter than the minimum; the server decides what it finds.
        usable(term) {
            return term.length >= this.minimum || /^(AB|A|B|O)\s*[+-]$/i.test(term);
        },

        // Add, create, record, register and new are one word to someone looking for where to make something.
        verbs: ['add', 'create', 'record', 'register', 'new'],

        canonical(word) {
            if (this.verbs.includes(word)) return '+';

            return word.length > 3 && word.endsWith('s') ? word.slice(0, -1) : word;
        },

        vocabulary(text) {
            return text.toLowerCase().split(/[^a-z0-9]+/).filter(Boolean).map((word) => this.canonical(word));
        },

        // The actions and pages whose words (the title, and for a page the group it sits in) each begin with a word typed; those with every word in
        // the title first. A blood type finds neither.
        match(term) {
            const typed = /^(AB|A|B|O)\s*[+-]$/i.test(term) ? [] : this.vocabulary(term);

            if (typed.length === 0) return [];

            const has = (text) => {
                const words = this.vocabulary(text);

                return typed.every((word) => words.some((candidate) => candidate.startsWith(word)));
            };

            return [['actions', 'Actions'], ['pages', 'Pages']].map(([key, label]) => {
                // A page is also found by the sidebar group it sits in; an action only by its own title (its group only says where it is).
                const found = this.catalog.filter((entry) => entry.group === key && has(key === 'pages' ? `${entry.title} ${entry.subtitle}` : entry.title));
                const ordered = [...found.filter((entry) => has(entry.title)), ...found.filter((entry) => !has(entry.title))];

                return { key, label, see_all: null, results: ordered.slice(0, 6).map(({ title, subtitle, url, icon }) => ({ title, subtitle, url, icon })) };
            }).filter((group) => group.results.length > 0);
        },

        // What each key press shows at once: the matches of the browser's own, with the server's answer to an earlier search still below.
        typed() {
            const term = this.q.trim();

            if (!this.usable(term)) {
                this.reset();

                return;
            }

            this.local = this.match(term);
            this.rebuild();

            if (this.groups.length > 0) {
                this.message = '';
                this.open = true;
            }
        },

        // The panel's groups: the browser's, then the server's (not while Enter waits for them). A result the person marked with the arrow
        // keys or the pointer is kept by what it is; otherwise the first result is marked, so Enter or an arrow key works at once while
        // the focus stays in the box.
        rebuild() {
            const marked = !this.auto && this.active >= 0 ? this.navigable()[this.active] : null;

            this.groups = this.arrange([...this.local, ...(this.waiting ? [] : this.server)]);

            const results = this.navigable();
            const kept = marked ? results.findIndex((result) => result.url === marked.url && result.title === marked.title) : -1;

            if (kept >= 0) {
                this.active = kept;
            } else {
                this.active = results.length > 0 ? 0 : -1;
                this.auto = true;
                this.$nextTick(() => this.reveal());
            }

            if (!this.groups.some((group) => group.key === this.current)) this.current = this.groups[0]?.key ?? '';
        },

        // Shows the results again (the box regained the focus, or Enter with nothing marked), the first marked.
        present() {
            this.open = true;

            if (this.active < 0 && this.navigable().length > 0) {
                this.active = 0;
                this.auto = true;
                this.$nextTick(() => this.reveal());
            }
        },

        // A result marked by the person (the pointer), which a later answer does not replace with the first.
        mark(index) {
            this.active = index;
            this.auto = false;
        },

        reset() {
            this.latest++;
            this.asked = '';
            this.answered = '';
            this.local = [];
            this.server = [];
            this.groups = [];
            this.message = '';
            this.open = false;
            this.busy = false;
            this.waiting = false;
            this.active = -1;
            this.auto = true;
        },

        async ask() {
            const term = this.q.trim();

            if (!this.usable(term)) {
                this.reset();

                return;
            }

            // What is already asked for, or answered, is not asked again (Enter may come before the pause after typing ends).
            if (term === this.asked) return;

            const ticket = ++this.latest;

            this.asked = term;
            this.busy = true;

            try {
                const response = await fetch(this.url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ q: term }),
                });

                if (!response.ok) throw new Error('search failed');

                const result = await response.json();

                // A slower answer to an earlier search is not shown over the newer one.
                if (ticket !== this.latest) return;

                this.answered = term;
                this.waiting = false;
                this.server = result.groups ?? [];
                this.local = this.match(term);
                this.rebuild();
                this.message = this.groups.length === 0 ? 'Nothing found.' : '';
                this.open = true;
            } catch {
                if (ticket !== this.latest) return;

                // A failed search may be asked again.
                this.asked = '';
                this.answered = '';
                this.waiting = false;
                this.server = [];
                this.rebuild();
                this.message = 'The search could not be run. Try again.';
                this.open = true;
            } finally {
                if (ticket === this.latest) {
                    this.busy = false;
                    this.waiting = false;
                }
            }
        },

        // The answer's groups, each result numbered across all of them, in the order the arrow keys walk.
        arrange(groups) {
            let index = 0;

            return groups.map((group) => ({ ...group, results: group.results.map((result) => ({ ...result, index: index++ })) }));
        },

        navigable() {
            return this.groups.flatMap((group) => group.results);
        },

        // The sidebar icon of a group, copied from the page's own markup (the answer never carries markup).
        icon(key) {
            return [...(this.$refs.icons?.children ?? [])].find((element) => element.dataset.icon === key)?.innerHTML ?? '';
        },

        // The rail's click: the group's heading scrolls to the top of the results.
        jump(key) {
            const scroller = this.$refs.scroller;
            const section = scroller ? [...scroller.querySelectorAll('[data-group]')].find((element) => element.dataset.group === key) : null;

            if (!section) return;

            this.current = key;
            scroller.scrollTo({ top: scroller.scrollTop + section.getBoundingClientRect().top - scroller.getBoundingClientRect().top - 8, behavior: 'smooth' });
        },

        // The rail follows the results as they scroll: the last group whose heading has reached the top, or the last group at the end.
        spy() {
            const scroller = this.$refs.scroller;

            if (!scroller || this.groups.length === 0) return;

            if (scroller.scrollTop + scroller.clientHeight >= scroller.scrollHeight - 2) {
                this.current = this.groups[this.groups.length - 1].key;

                return;
            }

            const edge = scroller.getBoundingClientRect().top + 24;
            let current = this.groups[0].key;

            for (const section of scroller.querySelectorAll('[data-group]')) {
                if (section.getBoundingClientRect().top <= edge) current = section.dataset.group;
            }

            this.current = current;
        },

        // The result the arrow keys reached stays in view.
        reveal() {
            const scroller = this.$refs.scroller;
            const card = scroller ? [...scroller.querySelectorAll('[data-index]')].find((element) => Number(element.dataset.index) === this.active) : null;

            if (!card) return;

            const view = scroller.getBoundingClientRect();
            const box = card.getBoundingClientRect();

            if (box.top < view.top) scroller.scrollTop -= view.top - box.top + 8;
            else if (box.bottom > view.bottom) scroller.scrollTop += box.bottom - view.bottom + 8;
        },

        move(step) {
            const count = this.navigable().length;

            if (count === 0) return;

            this.open = true;
            this.active = this.active < 0 ? (step > 0 ? 0 : count - 1) : (this.active + step + count) % count;
            this.auto = false;
            this.$nextTick(() => this.reveal());
        },

        // Enter opens the marked result (the first, unless the arrow keys marked another). With none marked it shows the results, asking now
        // rather than after the pause, and the panel holds placeholders until the answer for what is typed arrives.
        enter() {
            const chosen = this.active >= 0 ? this.navigable()[this.active] : null;

            if (chosen) {
                this.go(chosen.url);

                return;
            }

            const term = this.q.trim();

            if (!this.usable(term)) return;

            this.present();

            if (term !== this.answered) {
                this.waiting = true;
                this.rebuild();
                this.ask();
            }
        },

        // A chosen result is opened, and the box is emptied: what was searched for is done with.
        go(url) {
            this.q = '';
            this.reset();

            if (window.Livewire?.navigate) window.Livewire.navigate(url);
            else window.location.assign(url);
        },

        close() {
            this.open = false;
            this.active = -1;
            this.auto = true;
        },

        // Escape closes the dropdown and takes the focus out of the box (and, being stopped here, does not clear what was typed).
        leave() {
            this.close();
            this.$refs.box?.blur();
        },
    }));
});
