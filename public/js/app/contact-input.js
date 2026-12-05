/**
 * R1.16 — the Add User contact input accepts an email or a Philippine mobile
 * number. After the person leaves the field it is validated, and a valid value
 * is rewritten in its display form (emails lower-cased, mobile numbers as
 * `+63 912 345 6789`). Mirrors App\Support\ContactNormalizer, which stays
 * authoritative on the server.
 */
(() => {
    const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    const parse = (raw) => {
        const input = (raw ?? '').trim();

        if (input === '') {
            return null;
        }

        if (input.includes('@')) {
            return EMAIL.test(input) ? { kind: 'EMAIL', display: input.toLowerCase() } : null;
        }

        let digits = input.replace(/[\s\-().]/g, '');

        if (digits.startsWith('+63')) {
            digits = digits.slice(3);
        } else if (digits.startsWith('63')) {
            digits = digits.slice(2);
        } else if (digits.startsWith('0')) {
            digits = digits.slice(1);
        }

        if (!/^9\d{9}$/.test(digits)) {
            return null;
        }

        return {
            kind: 'PHONE_NUMBER',
            display: `+63 ${digits.slice(0, 3)} ${digits.slice(3, 6)} ${digits.slice(6)}`,
        };
    };

    document.addEventListener('alpine:init', () => {
        window.Alpine.data('contactInput', (config) => ({
            state: config.state,
            error: '',

            check() {
                const value = (this.state ?? '').trim();

                if (value === '') {
                    this.error = '';

                    return;
                }

                const parsed = parse(value);

                if (parsed === null) {
                    this.error = 'Enter a valid email address or Philippine mobile number (e.g. +63 912 345 6789).';

                    return;
                }

                this.error = '';
                this.state = parsed.display;
            },
        }));
    });
})();
