<?php

namespace App\Filament\Concerns;

/**
 * Steps of a wizard that are skipped in the browser, with no request to the server, while a condition holds.
 *
 * Filament draws the list of steps on the server, and its Next and Back walk that list. A step that depends on a choice made on
 * an earlier step would need that choice sent to the server first (`live()`), which also redraws the wizard. This keeps the
 * list as the server drew it, so the step numbers the server counts by stay right, and has Next and Back pass over the steps
 * that do not apply, the header leaving them out and numbering the others again.
 */
trait SkipsWizardSteps
{
    /**
     * Alpine attributes for the wizard.
     *
     * @param  string  $skipJs  an expression that is true while the steps are skipped, reading the form as `$wire.data.destination`
     * @param  string  $stepPattern  a regular expression the keys of the steps to skip match (the steps are given those keys)
     * @return array<string, string>
     */
    protected function skipStepsWhen(string $skipJs, string $stepPattern): array
    {
        $init = <<<'JS'
            const wire = $wire;
            const pattern = /__PATTERN__/;
            const skipped = (key) => (__SKIP__) && pattern.test(String(key));
            $data.goToNextStep = function () {
                const all = this.getSteps();
                let index = this.getStepIndex(this.step) + 1;
                while (index < all.length && skipped(all[index])) index++;
                if (index >= all.length) return;
                this.step = all[index];
                this.scroll();
            };
            $data.goToPreviousStep = function () {
                const all = this.getSteps();
                let index = this.getStepIndex(this.step) - 1;
                while (index >= 0 && skipped(all[index])) index--;
                if (index < 0) return;
                this.step = all[index];
                this.scroll();
            };
            JS;

        // The header leaves the skipped steps out and numbers the others again. The condition is read at once, so the effect
        // runs again when it changes; the header is drawn by then.
        $effect = <<<'JS'
            const skipping = (__SKIP__);
            $nextTick(() => {
                if (! $refs.header || ! $refs.stepsData) return;
                const all = JSON.parse($refs.stepsData.value);
                let number = 0;
                Array.from($refs.header.children).forEach((item, index) => {
                    const gone = skipping && /__PATTERN__/.test(String(all[index]));
                    item.style.display = gone ? 'none' : '';
                    if (gone) return;
                    number++;
                    const label = item.querySelector('.fi-sc-wizard-header-step-number');
                    if (label) label.textContent = String(number).padStart(2, '0');
                });
            });
            JS;

        // The Livewire component is read as `wire` inside the functions, which run after the init, and as `$wire` in the effect.
        $replace = fn (string $js, string $skip): string => preg_replace('/\s*\n\s*/', ' ', str_replace(['__SKIP__', '__PATTERN__'], [$skip, $stepPattern], $js));

        return [
            'x-init' => $replace($init, str_replace('$wire', 'wire', $skipJs)),
            'x-effect' => $replace($effect, $skipJs),
        ];
    }
}
