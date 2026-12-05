/**
 * R1.16 — cascading province / city-municipality / barangay picker on the
 * admin "Add User" wizard.
 *
 * The page ships the province names and the default province's data. When a
 * province is picked, its cities and barangays arrive in a single request and
 * are kept in `cache`, so returning to a province, and every city or barangay
 * change, is answered in the browser with no server call. The picked values
 * live in the entangled Livewire state and are validated again server-side on
 * submit; nothing here is trusted.
 *
 * Next (or the form's submit) is disabled via the `location` store while a fetch is
 * pending or has failed, so a half-loaded address can never be submitted. While one is
 * pending, the city and barangay lists show only "Loading...".
 */
(() => {
    const registerStore = () => {
        if (!window.Alpine.store('location')) {
            window.Alpine.store('location', { loading: false });
        }
    };

    document.addEventListener('alpine:init', () => {
        registerStore();

        window.Alpine.data('addressCascade', (config) => ({
            state: config.state,
            provinces: config.provinces,
            url: config.url,
            cache: { ...config.seed },
            pending: 0,
            failed: false,
            target: null,

            get loading() {
                return this.pending > 0;
            },

            get cities() {
                return this.cache[this.state?.province]?.cities ?? [];
            },

            get barangays() {
                return this.cache[this.state?.province]?.barangays?.[this.state?.city] ?? [];
            },

            init() {
                registerStore();
                this.publish();

                // Server-driven changes (form reset, defaults) still need their data.
                this.$watch('state.province', (province) => province && this.load(province));

                if (this.state?.province) {
                    this.load(this.state.province);
                }
            },

            publish() {
                window.Alpine.store('location').loading = this.pending > 0 || this.failed;
            },

            /**
             * One request, retried with exponential backoff + jitter (~1s, ~2s,
             * ~4s; AGENTS.md §6.2) when the failure is transient: a network
             * error, a 429 or a 5xx. Anything else (401/403/404) will not heal
             * by waiting, so it fails straight away.
             */
            async fetchProvince(province) {
                const delays = [1000, 2000, 4000];

                for (let attempt = 0; ; attempt++) {
                    let transient = true;

                    try {
                        const response = await fetch(`${this.url}?province=${encodeURIComponent(province)}`, {
                            headers: { Accept: 'application/json' },
                            credentials: 'same-origin',
                        });

                        if (response.ok) {
                            return await response.json();
                        }

                        transient = response.status === 429 || response.status >= 500;
                    } catch (error) {
                        // network failure: transient
                    }

                    if (!transient || attempt >= delays.length) {
                        throw new Error('address list unavailable');
                    }

                    const jitter = delays[attempt] * 0.25 * (Math.random() * 2 - 1);

                    await new Promise((resolve) => setTimeout(resolve, delays[attempt] + jitter));
                }
            },

            async load(province) {
                if (this.cache[province]) {
                    return true;
                }

                this.pending++;
                this.failed = false;
                this.publish();

                try {
                    this.cache[province] = await this.fetchProvince(province);

                    return true;
                } catch (error) {
                    this.failed = true;

                    return false;
                } finally {
                    this.pending--;
                    this.publish();
                }
            },

            async pickProvince(province, element) {
                this.target = province;

                const loaded = await this.load(province);

                // A newer pick superseded this one while it was loading.
                if (this.target !== province) {
                    return;
                }

                if (!loaded) {
                    element.value = this.state.province;

                    return;
                }

                const cities = this.cache[province].cities;
                const city = cities[0] ?? null;

                this.state = {
                    province,
                    city,
                    barangay: city ? (this.cache[province].barangays[city][0] ?? null) : null,
                };
            },

            pickCity(city) {
                this.state = {
                    ...this.state,
                    city,
                    barangay: this.cache[this.state.province].barangays[city][0] ?? null,
                };
            },

            pickBarangay(barangay) {
                this.state = { ...this.state, barangay };
            },
        }));
    });
})();
