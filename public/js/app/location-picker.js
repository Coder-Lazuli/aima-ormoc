// R3.6 — Leaflet/OpenStreetMap pin picker (staff panels only).
//
// Leaflet is vendored under public/vendor/leaflet and loaded lazily, the first
// time a picker mounts, so pages without a picker never fetch it. Address search
// and reverse lookup go through the server (LocationPicker::search/reverse), never
// straight to Nominatim from the browser, so the app's User-Agent, caching and
// rate limits apply. Search runs only on Enter/the Search button (no autocomplete)
// and reverse lookup only when a pin is dropped, not while it is dragged, and only
// when it could change the address (never over an address staff typed themselves).
(function () {
    let leafletPromise = null;

    function loadLeaflet(jsUrl, cssUrl) {
        if (window.L) {
            return Promise.resolve(window.L);
        }

        if (!leafletPromise) {
            leafletPromise = new Promise((resolve, reject) => {
                const link = document.createElement('link');
                link.rel = 'stylesheet';
                link.href = cssUrl;
                document.head.appendChild(link);

                const script = document.createElement('script');
                script.src = jsUrl;
                script.onload = () => resolve(window.L);
                script.onerror = () => reject(new Error('The map library failed to load.'));
                document.head.appendChild(script);
            });
        }

        return leafletPromise;
    }

    const round6 = (n) => Math.round(n * 1e6) / 1e6;

    document.addEventListener('alpine:init', () => {
        window.Alpine.data('locationPicker', (config) => ({
            query: '',
            results: [],
            searching: false,
            locating: false,
            notice: '',
            lat: null,
            lng: null,
            map: null,
            marker: null,
            lastPrefill: null,
            lastNamePrefill: null,
            askUpdate: false,
            pendingLabel: null,
            lookupQueued: false,
            lookupForce: false,

            // Either request in flight: the Search button shows it.
            get busy() {
                return this.searching || this.locating;
            },

            async init() {
                this.lat = this.read(config.latPath);
                this.lng = this.read(config.lngPath);

                try {
                    const L = await loadLeaflet(config.leafletJs, config.leafletCss);
                    L.Icon.Default.imagePath = config.imagePath;
                    this.mount(L);
                } catch (error) {
                    this.notice = error.message + ' Reload the page to try again.';
                }
            },

            destroy() {
                if (this.map) {
                    this.map.remove();
                    this.map = null;
                }
            },

            read(path) {
                const value = parseFloat(config.wire.$get(path));

                return Number.isFinite(value) ? value : null;
            },

            mount(L) {
                const hasPin = this.lat !== null && this.lng !== null;
                const centre = hasPin ? [this.lat, this.lng] : config.center;

                this.map = L.map(this.$refs.map).setView(centre, hasPin ? 17 : 14);

                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors',
                }).addTo(this.map);

                if (hasPin) {
                    this.placeMarker(L, this.lat, this.lng);
                }

                if (!config.disabled) {
                    this.map.on('click', (event) => this.dropPin(L, event.latlng.lat, event.latlng.lng, true));
                }

                // Sections and tabs can mount the map while hidden.
                setTimeout(() => this.map && this.map.invalidateSize(), 250);
            },

            placeMarker(L, lat, lng) {
                if (this.marker) {
                    this.marker.setLatLng([lat, lng]);

                    return;
                }

                this.marker = L.marker([lat, lng], { draggable: !config.disabled }).addTo(this.map);
                this.marker.on('dragend', () => {
                    const position = this.marker.getLatLng();
                    this.dropPin(L, position.lat, position.lng, true);
                });
            },

            async dropPin(L, lat, lng, byHand) {
                this.lat = round6(lat);
                this.lng = round6(lng);
                this.placeMarker(L, this.lat, this.lng);
                config.wire.$set(config.latPath, this.lat, false);
                config.wire.$set(config.lngPath, this.lng, false);

                if (!byHand) {
                    return;
                }

                // Placing the pin by hand supersedes any search in progress.
                this.results = [];
                this.query = '';
                this.notice = '';
                this.pendingLabel = null;

                // The coordinates above are saved without the server. The lookup
                // only ever fills the address, so when the address is staff's own
                // it asks instead of overwriting (or fetching for nothing).
                if (this.canPrefillAddress()) {
                    this.askUpdate = false;
                    this.requestLookup();
                } else {
                    this.askUpdate = true;
                }
            },

            canPrefillAddress() {
                const current = (config.wire.$get(config.addrPath) || '').trim();

                return current === '' || current === this.lastPrefill;
            },

            // One lookup at a time. Clicks that arrive while one is running are
            // collapsed into a single follow-up for the latest pin, so spamming the
            // map never queues a lookup per click or applies a stale answer.
            // `force` is true only after staff confirm the update prompt; otherwise an
            // answer never replaces an address staff have written in the meantime.
            async requestLookup(force = false) {
                this.lookupForce = force;

                if (this.locating) {
                    this.lookupQueued = true;

                    return;
                }

                this.locating = true;

                try {
                    do {
                        this.lookupQueued = false;
                        const response = await config.wire.callSchemaComponentMethod(config.key, 'reverse', {
                            lat: this.lat,
                            lng: this.lng,
                        });

                        if (this.lookupQueued) {
                            continue; // the pin moved again: this answer is stale
                        }

                        if (response && response.error) {
                            this.notice = response.error;
                        } else if (response && response.label) {
                            this.notice = '';
                            if (this.lookupForce || this.canPrefillAddress()) {
                                this.setAddress(response.label);
                            }
                        }
                    } while (this.lookupQueued);
                } catch (error) {
                    this.notice = 'The address lookup failed. Type the address by hand.';
                } finally {
                    this.locating = false;
                    this.lookupQueued = false;
                }
            },

            setAddress(label) {
                this.lastPrefill = label.slice(0, 255);
                config.wire.$set(config.addrPath, this.lastPrefill, false);
                this.setName(label);
            },

            // A picker given a name field (a drive's venue name) fills it with what the address begins with, up to the first
            // comma ("Ormoc City Hall, Rizal Street, …" gives "Ormoc City Hall"). Only an empty name, or one this filled, is
            // replaced: a name staff typed is never overwritten.
            setName(label) {
                if (!config.namePath) {
                    return;
                }

                const current = (config.wire.$get(config.namePath) || '').trim();

                if (current !== '' && current !== this.lastNamePrefill) {
                    return;
                }

                const prefix = label.split(',')[0].trim().slice(0, 255);

                if (prefix === '') {
                    return;
                }

                this.lastNamePrefill = prefix;
                config.wire.$set(config.namePath, prefix, false);
            },

            // The "Update the address for the new pin?" prompt.
            confirmUpdate() {
                this.askUpdate = false;

                if (this.pendingLabel !== null) {
                    this.setAddress(this.pendingLabel);
                    this.pendingLabel = null;

                    return;
                }

                this.requestLookup(true);
            },

            keepAddress() {
                this.askUpdate = false;
                this.pendingLabel = null;
            },
            async search() {
                if (this.searching) {
                    return;
                }

                const query = this.query.trim();

                if (query.length < 3) {
                    this.notice = 'Type at least 3 characters to search.';

                    return;
                }

                this.searching = true;
                this.notice = '';
                this.results = [];

                try {
                    const response = await config.wire.callSchemaComponentMethod(config.key, 'search', { query });

                    if (response && response.error) {
                        this.notice = response.error;
                    } else if (!response || !response.results || response.results.length === 0) {
                        this.notice = 'No matches. Place the pin on the map and type the address by hand.';
                    } else {
                        this.results = response.results;
                    }
                } catch (error) {
                    this.notice = 'The address search failed. You can still place the pin by hand.';
                } finally {
                    this.searching = false;
                }
            },

            choose(result) {
                this.results = [];
                this.query = '';
                this.map.setView([result.lat, result.lng], 17);
                this.dropPin(window.L, result.lat, result.lng, false);

                if (this.canPrefillAddress()) {
                    this.askUpdate = false;
                    this.setAddress(result.label);
                } else {
                    // Staff's own address: offer the result's, never impose it.
                    this.pendingLabel = result.label;
                    this.askUpdate = true;
                }
            },
        }));
    });
})();
