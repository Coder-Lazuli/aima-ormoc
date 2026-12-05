/**
 * R1.1 — a name suffix is a generational one only, in one spelling: a Roman
 * numeral from I to C. Mirrors App\Support\NameSuffix, which stays
 * authoritative on the server: Sr./Senior/1st → I, Jr./Junior/2nd → II, and any
 * other number up to 100 as a numeral, ordinal or Roman numeral (ordinal words
 * up to tenth). Dots, commas, spaces and case are ignored. Input that is not a
 * generational suffix is left as typed so the server's error can name it.
 */
(() => {
    const MAX = 100;
    const WORDS = { first: 1, second: 2, third: 3, fourth: 4, fifth: 5, sixth: 6, seventh: 7, eighth: 8, ninth: 9, tenth: 10 };
    const SYMBOLS = [['C', 100], ['XC', 90], ['L', 50], ['XL', 40], ['X', 10], ['IX', 9], ['V', 5], ['IV', 4], ['I', 1]];
    const VALUES = { C: 100, L: 50, X: 10, V: 5, I: 1 };

    const toRoman = (number) => {
        let roman = '';

        SYMBOLS.forEach(([symbol, value]) => {
            while (number >= value) {
                roman += symbol;
                number -= value;
            }
        });

        return roman;
    };

    const fromRoman = (roman) => {
        if (!/^C?(XC|XL|L?X{0,3})(IX|IV|V?I{0,3})$/.test(roman)) {
            return null;
        }

        return [...roman].reduce((total, char, i) => {
            const next = VALUES[roman[i + 1]] ?? 0;

            return total + (VALUES[char] < next ? -VALUES[char] : VALUES[char]);
        }, 0);
    };

    const parse = (raw) => {
        const key = (raw ?? '').trim().toLowerCase().replace(/[\s.,]+/g, '');

        if (key === '') {
            return null;
        }

        let number = null;

        if (key === 'sr' || key === 'senior') {
            number = 1;
        } else if (key === 'jr' || key === 'junior') {
            number = 2;
        } else if (WORDS[key] !== undefined) {
            number = WORDS[key];
        } else if (/^\d{1,3}(st|nd|rd|th)?$/.test(key)) {
            number = parseInt(key, 10);
        } else {
            number = fromRoman(key.toUpperCase());
        }

        return number !== null && number >= 1 && number <= MAX ? toRoman(number) : null;
    };

    window.AimaNameSuffix = {
        parse,

        // The canonical form, or the input unchanged when it is not a generational suffix.
        normalize(raw) {
            const value = (raw ?? '').trim();

            return value === '' ? '' : (parse(value) ?? value);
        },
    };
})();
