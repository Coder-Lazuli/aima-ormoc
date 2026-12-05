<?php

namespace App\Support\Help;

use RuntimeException;

/**
 * The donor help content: the FAQ and the donation guide (its requirements and its steps), in one file, so the guest
 * pages, the donor panel's Help page and the donor API say the same thing.
 *
 * The file is `resources/content/donor-help.json`. The guest pages read the same file (through `landingData.ts` and
 * `donation-guide.tsx`), so editing it changes all three at once. The wording is general information, not medical
 * advice: staff decide eligibility at screening, and a statement that no confirmed requirement covers is listed in
 * `docs/agent-generated/help-content-review.md` until the people who own it have reviewed it.
 *
 * @phpstan-type Faq array{id: string, category: string, question: string, answer: string}
 * @phpstan-type Requirement array{title: string, description: string, icon: string}
 * @phpstan-type Step array{step: string, phase: string, title: string, description: string, icon: string}
 */
final class DonorHelpContent
{
    /** @var array<string, mixed>|null */
    private static ?array $content = null;

    /** The line shown with the help: it is general information, and staff decide at screening. */
    public function notice(): string
    {
        return (string) $this->content()['notice'];
    }

    /** @return list<string> */
    public function faqCategories(): array
    {
        return array_values($this->content()['faqCategories']);
    }

    /** @return list<Faq> */
    public function faqs(): array
    {
        return array_values($this->content()['faqs']);
    }

    /** @return list<Requirement> */
    public function requirements(): array
    {
        return array_values($this->content()['requirements']);
    }

    /** @return list<Step> */
    public function steps(): array
    {
        return array_values($this->content()['steps']);
    }

    /**
     * The donor panel's "About eligibility" help: how the return date is worked out, what a deferral is, and what to do
     * before a visit. General information; staff screening decides.
     *
     * @return list<array{title: string, text: string}>
     */
    public function eligibilityHelp(): array
    {
        return array_values($this->content()['eligibilityHelp']);
    }

    /**
     * The visit phases in the order the steps first mention them.
     *
     * @return list<string>
     */
    public function phases(): array
    {
        return array_values(array_unique(array_column($this->steps(), 'phase')));
    }

    /** @return array<string, mixed> */
    private function content(): array
    {
        if (self::$content !== null) {
            return self::$content;
        }

        $path = resource_path('content/donor-help.json');
        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded)) {
            throw new RuntimeException("The donor help content at {$path} is not valid JSON.");
        }

        return self::$content = $decoded;
    }
}
