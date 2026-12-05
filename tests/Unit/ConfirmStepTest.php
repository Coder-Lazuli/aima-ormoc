<?php

use App\Filament\Forms\ConfirmStep;

it('renders escaped review facts with their labels and emphasized values', function (): void {
    $html = ConfirmStep::lines([
        '<Contact>' => '**person@example.com** <script>alert(1)</script>',
        'Count' => '2',
    ])->toHtml();

    expect($html)
        ->toContain('<div class="mt-1 text-[0.875rem]"><span class="font-semibold">&lt;Contact&gt;:</span>')
        ->toContain('<strong>person@example.com</strong> &lt;script&gt;alert(1)&lt;/script&gt;')
        ->toContain('<span class="font-semibold">Count:</span> 2</div>')
        ->not->toContain('<script>', 'style=');
});
