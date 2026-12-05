<?php

use App\Support\BloodDropIcon;
use Illuminate\Support\ViewErrorBag;

it('labels its options and disables unavailable choices', function (): void {
    $view = $this->view('filament.forms.option-cards', [
        'getStatePath' => fn (): string => 'data.target',
        'getLabel' => fn (): string => 'Donation goes to',
        'centered' => false,
        'square' => false,
        'errors' => new ViewErrorBag,
        'cards' => [
            'inventory' => [
                'label' => 'This blood bank',
                'description' => 'Kept in stock here',
                'icon' => BloodDropIcon::outline(),
            ],
            'request' => [
                'label' => 'A blood request',
                'icon' => 'heroicon-o-clipboard-document-list',
                'disabled' => true,
                'note' => 'Not available yet',
            ],
        ],
    ]);

    $view->assertSee('role="radiogroup"', false)
        ->assertSee('aria-label="Donation goes to"', false)
        ->assertSee('type="radio"', false)
        ->assertSee('name="data.target"', false)
        ->assertSeeText('This blood bank')
        ->assertSeeText('Kept in stock here')
        ->assertSeeText('Not available yet');

    $document = new DOMDocument;
    @$document->loadHTML((string) $view);
    $xpath = new DOMXPath($document);
    $available = $xpath->query('//input[@type="radio" and @value="inventory"]')->item(0);
    $unavailable = $xpath->query('//input[@type="radio" and @value="request"]')->item(0);

    expect($available)->not->toBeNull();
    expect($available->hasAttribute('disabled'))->toBeFalse();
    expect($unavailable)->not->toBeNull();
    expect($unavailable->hasAttribute('disabled'))->toBeTrue();
});
