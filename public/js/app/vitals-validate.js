/*
 * Tells staff a donor's measurement is outside its limit as they leave the box (R4.1).
 *
 * Runs in the browser with no request. A box opts in with data attributes the form sets:
 *   data-vital                 marks it
 *   data-vital-min / -max      the limits
 *   data-vital-integer         whole numbers only
 *   data-vital-below           the name of a box this one must stay below (diastolic under systolic)
 *   data-vital-at-most / -at-least   the name of a box this one must not exceed / fall under
 *   data-vital-order-message   the words to show for that
 *   data-vital-advisory        the limits are a guide: outside them shows a warning (data-vital-warning-message,
 *                              which may use {min} and {max}), not an error, and does not stop the form
 *   data-vital-by-component    limits per component, as COMPONENT:min:max,COMPONENT:min:max (no quotes,
 *                              which would end the attribute), read with the value of
 *                              the select named in data-vital-component-field; the message may use {min} and {max}
 *   data-vital-message         the words to show
 * The error shows under the box when it is left, goes as soon as the value is right, and the box
 * is marked invalid. A blank box says nothing: the form's own "required" speaks for it when sent.
 * The server and Filament check again when the form is sent; this is only to tell staff sooner.
 *
 * `check()` is a plain function so node can run it in the tests.
 */
(function (root) {
    'use strict';

    function number(text) {
        const trimmed = String(text == null ? '' : text).trim().replace(',', '.');

        return trimmed === '' ? null : Number(trimmed);
    }

    /**
     * Is the value acceptable? null for a blank one (not this check's business).
     * @param {{value: string, min: number, max: number, integer?: boolean, other?: string|null}} rules
     */
    function check(rules) {
        const value = number(rules.value);

        if (value === null) { return null; }
        if (Number.isNaN(value)) { return false; }
        if (rules.integer && ! Number.isInteger(value)) { return false; }
        if (value < rules.min || value > rules.max) { return false; }

        if (rules.other !== undefined && rules.other !== null) {
            const other = number(rules.other);

            // Only compared once the other box holds a number.
            if (other !== null && ! Number.isNaN(other) && value >= other) { return false; }
        }

        if (rules.atMost !== undefined && rules.atMost !== null) {
            const limit = number(rules.atMost);

            if (limit !== null && ! Number.isNaN(limit) && value > limit) { return false; }
        }

        if (rules.atLeast !== undefined && rules.atLeast !== null) {
            const limit = number(rules.atLeast);

            if (limit !== null && ! Number.isNaN(limit) && value < limit) { return false; }
        }

        return true;
    }

    /**
     * The lowest and highest a minimum / maximum pair's box may take right now: its own limits, narrowed
     * by the other box so the minimum can never be set above the maximum (the minimum's highest follows
     * the maximum down, the maximum's lowest follows the minimum up). The other box is ignored while it
     * is blank or not a number.
     * @param {{min: number, max: number, partner: string, kind: 'atMost'|'atLeast'}} rules
     * @returns {{min: number, max: number}}
     */
    function bounds(rules) {
        const other = number(rules.partner);
        const usable = other !== null && ! Number.isNaN(other);

        if (rules.kind === 'atMost') {
            return { min: rules.min, max: usable ? Math.min(rules.max, Math.max(rules.min, other)) : rules.max };
        }

        return { min: usable ? Math.max(rules.min, Math.min(rules.max, other)) : rules.min, max: rules.max };
    }

    /** "WHOLE_BLOOD:1:6,PLATELETS:20:24" as { WHOLE_BLOOD: [1, 6], PLATELETS: [20, 24] }. */
    function parseRanges(text) {
        const ranges = {};

        String(text || '').split(',').forEach(function (part) {
            const [name, min, max] = part.split(':');

            if (name && min !== undefined && max !== undefined) { ranges[name.trim()] = [Number(min), Number(max)]; }
        });

        return ranges;
    }

    const api = { check, bounds, parseRanges };

    if (typeof module !== 'undefined' && module.exports) { module.exports = api; }

    root.aimaVitals = api;

    if (typeof document === 'undefined') { return; }

    function boxNamed(input, name) {
        if (! name) { return null; }

        const scope = input.closest('form, [role="dialog"], .fi-modal') || document;

        return scope.querySelector('input[id$=".' + name + '"], input[id="' + name + '"]');
    }

    function otherBox(input) { return boxNamed(input, input.dataset.vitalBelow); }

    // The box a minimum and a maximum are held against each other through.
    function partnerBox(input) { return boxNamed(input, input.dataset.vitalAtMost || input.dataset.vitalAtLeast); }

    // The limits for this box: fixed, or the ones of the component chosen in the form. null = none to check.
    function limits(input) {
        if (! input.dataset.vitalByComponent) {
            return { min: Number(input.dataset.vitalMin), max: Number(input.dataset.vitalMax) };
        }

        const scope = input.closest('form, [role="dialog"], .fi-modal') || document;
        const name = input.dataset.vitalComponentField;
        const select = scope.querySelector('select[id$=".' + name + '"], select[id="' + name + '"]');
        const range = select ? parseRanges(input.dataset.vitalByComponent)[select.value] : null;

        return range ? { min: range[0], max: range[1] } : null;
    }

    // A warning under the box: amber, no invalid marking, never stops the form.
    function warn(input, message) {
        const field = input.closest('.fi-fo-field') || input.parentElement;
        let note = field.querySelector('[data-vital-warning]');

        if (message === null) {
            if (note) { note.remove(); }

            return;
        }

        if (! note) {
            note = document.createElement('p');
            note.setAttribute('data-vital-warning', '');
            note.setAttribute('role', 'status');
            note.className = 'text-sm';
            note.style.color = 'rgb(180 83 9)';
            field.appendChild(note);
        }

        note.textContent = message;
    }

    function show(input, message) {
        const field = input.closest('.fi-fo-field') || input.parentElement;
        let error = field.querySelector('[data-vital-error]');

        if (message === null) {
            if (error) { error.remove(); }
            input.removeAttribute('aria-invalid');
            (input.closest('.fi-input-wrp') || input).classList.remove('fi-invalid');

            return;
        }

        if (! error) {
            error = document.createElement('p');
            error.setAttribute('data-vital-error', '');
            error.setAttribute('role', 'alert');
            error.className = 'fi-fo-field-wrp-error-message text-sm';
            error.style.color = 'rgb(220 38 38)';
            field.appendChild(error);
        }

        error.textContent = message;
        input.setAttribute('aria-invalid', 'true');
        (input.closest('.fi-input-wrp') || input).classList.add('fi-invalid');
    }

    function validate(input) {
        const other = otherBox(input);
        const range = limits(input);
        const advisory = input.dataset.vitalAdvisory === '1';

        if (range === null && ! advisory) { show(input, null); return; }

        // An advisory box is held to whole numbers and to the other box, not to the range.
        const rules = {
            value: input.value,
            min: advisory ? -Infinity : range.min,
            max: advisory ? Infinity : range.max,
            integer: input.dataset.vitalInteger === '1',
            other: other ? other.value : null,
        };

        if (check(rules) === false) {
            warn(input, null);
            show(input, (input.dataset.vitalMessage || '').replace('{min}', range ? range.min : '').replace('{max}', range ? range.max : ''));

            return;
        }

        const partner = partnerBox(input);
        const ordered = check({
            ...rules,
            atMost: input.dataset.vitalAtMost && partner ? partner.value : null,
            atLeast: input.dataset.vitalAtLeast && partner ? partner.value : null,
        });

        show(input, ordered === false ? input.dataset.vitalOrderMessage : null);

        if (advisory) {
            const number_ = number(input.value);
            const outside = ordered !== false && range !== null && number_ !== null
                && (number_ < range.min || number_ > range.max);

            warn(input, outside ? (input.dataset.vitalWarningMessage || '').replace('{min}', range.min).replace('{max}', range.max) : null);
        }
    }

    // A box that another must stay below (systolic) changes what is right for that one (diastolic).
    function revalidateDependents(input) {
        const scope = input.closest('form, [role="dialog"], .fi-modal') || document;

        scope.querySelectorAll('input[data-vital-below]').forEach(function (dependent) {
            if (otherBox(dependent) === input && dependent.value.trim() !== '') { validate(dependent); }
        });
    }

    // Keeps the minimum's highest and the maximum's lowest (the box's own min/max attributes, which
    // the stepper arrows and the browser's own check use) following the other box.
    function syncBounds(scope) {
        scope.querySelectorAll('input[data-vital-at-most], input[data-vital-at-least]').forEach(function (input) {
            const advisory = input.dataset.vitalAdvisory === '1';
            const range = advisory ? { min: -1e6, max: 1e6 } : limits(input);
            const partner = partnerBox(input);

            if (range === null) { return; }

            const kind = input.dataset.vitalAtMost ? 'atMost' : 'atLeast';
            const allowed = bounds({ ...range, partner: partner ? partner.value : '', kind });

            // Only the other box limits an advisory one: a bound that is still the stand-in is no bound.
            ['min', 'max'].forEach(function (side) {
                if (advisory && Math.abs(allowed[side]) === 1e6) { input.removeAttribute(side); } else { input.setAttribute(side, allowed[side]); }
            });
        });
    }

    function scopeOf(element) { return element.closest('form, [role="dialog"], .fi-modal') || document; }

    document.addEventListener('focusin', function (event) {
        if (event.target.matches && event.target.matches('input[data-vital]')) { syncBounds(scopeOf(event.target)); }
    });

    document.addEventListener('input', function (event) {
        if (event.target.matches && event.target.matches('input[data-vital]')) { syncBounds(scopeOf(event.target)); }
    });

    // Delegated, so a box in a modal that was opened later is covered too.
    document.addEventListener('focusout', function (event) {
        if (event.target.matches && event.target.matches('input[data-vital]')) {
            validate(event.target);
            revalidateDependents(event.target);

            const partner = partnerBox(event.target);

            if (partner && partner.value.trim() !== '') { validate(partner); }
        }
    });

    // Choosing another component changes the limits: check again what is already typed, once the form has
    // finished setting the new starting values.
    document.addEventListener('change', function (event) {
        const select = event.target;

        if (! select.matches || ! select.matches('select')) { return; }

        setTimeout(function () {
            syncBounds(scopeOf(select));

            scopeOf(select)
                .querySelectorAll('input[data-vital-by-component]')
                .forEach(function (input) { if (input.value.trim() !== '') { validate(input); } });
        }, 150);
    });

    // Once an error is showing, it goes as soon as the value is right; it never appears while typing.
    document.addEventListener('input', function (event) {
        const input = event.target;

        if (input.matches && input.matches('input[data-vital]') && (input.getAttribute('aria-invalid') === 'true' || (input.closest('.fi-fo-field') || input.parentElement).querySelector('[data-vital-warning]'))) {
            validate(input);
        }
    });
})(typeof window !== 'undefined' ? window : globalThis);
