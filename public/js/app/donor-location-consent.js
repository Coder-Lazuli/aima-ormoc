window.donorLocationConsent = ({ wire }) => ({
    message: '',
    requestVersion: 0,

    cancel() {
        this.requestVersion++;
        this.message = '';
    },

    destroy() {
        this.cancel();
    },

    async request(consentId) {
        const version = ++this.requestVersion;
        this.message = 'Getting your location…';

        if (!window.isSecureContext) {
            this.message = 'Location access needs a secure connection. Open this site over HTTPS and try again.';
            return;
        }

        if (!navigator.geolocation) {
            this.message = 'This browser does not support location access. You can still donate without sharing a location.';
            return;
        }

        try {
            const position = await new Promise((resolve, reject) => {
                navigator.geolocation.getCurrentPosition(resolve, reject, {
                    enableHighAccuracy: false,
                    maximumAge: 0,
                    timeout: 15000,
                });
            });

            if (version !== this.requestVersion) {
                return;
            }

            const stored = await wire.reportLocation(consentId, {
                latitude: position.coords.latitude,
                longitude: position.coords.longitude,
            });

            if (version === this.requestVersion) {
                this.message = stored === true ? '' : stored === false
                    ? 'Your consent changed. No location was saved. Reload the page to check your consent.'
                    : 'Your location was not saved. Review the error message and try again.';
            }
        } catch (error) {
            if (version !== this.requestVersion) {
                return;
            }

            this.message = ({
                1: 'Location permission was denied. Consent is still on; allow location access in your browser and select Update location, or withdraw consent.',
                2: 'Your location is unavailable. No new location was saved. Select Update location to try again.',
                3: 'Getting your location timed out. No new location was saved. Select Update location to try again.',
            })[error.code] ?? 'Your location was not saved. Select Update location to try again.';
        }
    },
});
