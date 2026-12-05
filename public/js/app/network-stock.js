document.addEventListener('alpine:init', () => {
    window.Alpine.data('networkStock', (config) => ({
        ...config,
        current: null,

        // Opened from the header search: the facility's details window is open when the page is.
        init() {
            if (this.openFacility !== null && this.openFacility !== undefined) this.$nextTick(() => this.open(this.openFacility));
        },

        open(id) {
            this.current = this.facilities[id];
            this.$dispatch('open-modal', { id: 'network-stock-details' });
        },

        total(byType, component) {
            if (this.type !== '') return byType[this.type]?.[component] ?? 0;

            return Object.values(byType).reduce((sum, row) => sum + (row[component] ?? 0), 0);
        },

        marked(byType, component) {
            return this.highlight.includes(component) && this.total(byType, component) > 0;
        },

        anyMarked(byType) {
            return this.highlight.some((component) => this.marked(byType, component));
        },

        totalClasses(byType, component) {
            if (this.marked(byType, component)) {
                return 'w-fit rounded-md bg-primary-500/15 px-1.5 font-bold text-primary-700 dark:text-primary-300';
            }

            return this.total(byType, component) === 0 ? 'font-normal text-gray-400 dark:text-gray-500' : 'font-semibold';
        },

        // In a facility's details: the count of a highlighted component for the blood type being filtered on.
        cellMarked(combined, component) {
            return this.type === combined && this.highlight.includes(component) && (this.current?.byType[combined]?.[component] ?? 0) > 0;
        },
    }));
});
