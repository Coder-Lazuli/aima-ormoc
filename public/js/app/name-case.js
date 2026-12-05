/**
 * R1.1, R3.8, R5.1 - a person's name is typed in any case and kept in capitals, with stray spaces tidied. Mirrors
 * App\Support\PersonName, which stays authoritative on the server: this only shows the staff member the name as it will be
 * saved once the field is left.
 */
(() => {
    window.AimaNameCase = {
        upper(value) {
            return (value ?? '').replace(/\s+/g, ' ').trim().toUpperCase();
        },
    };
})();
