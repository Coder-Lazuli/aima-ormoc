<?php

it('renders the target change and its optional warning', function (string $reason, ?string $warning, array $details): void {
    $view = $this->view('filament.forms.target-change-review', [
        'from' => 'This blood bank',
        'to' => 'Another facility',
        'details' => $details,
        'reason' => $reason,
        'warning' => $warning,
    ]);

    $view->assertSeeText('Change')
        ->assertSeeText('From')
        ->assertSeeText('This blood bank')
        ->assertSeeText('To')
        ->assertSeeText('Another facility')
        ->assertSeeText('Reason')
        ->assertSeeText($reason !== '' ? $reason : '—');

    foreach ($details as $label => $value) {
        $view->assertSeeText($label)->assertSeeText($value);
    }

    if ($warning !== null) {
        $view->assertSeeText($warning);
    } else {
        $view->assertDontSeeText('The original request slots will be cancelled.');
    }
})->with([
    'complete review' => ['Patient transferred.', 'The original request slots will be cancelled.', ['Facility' => 'Outreach Station']],
    'empty optional values' => ['', null, []],
]);

it('escapes target names, details, reason and warning in the review', function (): void {
    $values = array_combine(
        ['from', 'to', 'label', 'value', 'reason', 'warning'],
        array_map(fn (string $field): string => '<script>alert("'.$field.'")</script>', ['from', 'to', 'label', 'value', 'reason', 'warning']),
    );
    $view = $this->view('filament.forms.target-change-review', [
        'from' => $values['from'],
        'to' => $values['to'],
        'details' => [$values['label'] => $values['value']],
        'reason' => $values['reason'],
        'warning' => $values['warning'],
    ]);

    foreach ($values as $value) {
        $view->assertSee($value)->assertDontSee($value, false);
    }
});
