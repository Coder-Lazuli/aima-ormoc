<?php

use Symfony\Component\Process\Process;

it('switches request groups, selects eligible requests, searches and loads more', function (): void {
    $view = $this->view('filament.forms.request-picker', [
        'getStatePath' => fn (): string => 'data.request_id',
        'signature' => 'O|POSITIVE|WHOLE_BLOOD',
        'groups' => [
            'ours' => ['cards' => [['id' => 'own-request', 'title' => 'Own patient']], 'total' => 2],
            'network' => ['cards' => [['id' => 'network-request', 'title' => 'Peer facility', 'current' => true]], 'total' => 1],
        ],
        'note' => null,
    ]);
    $document = new DOMDocument;
    @$document->loadHTML((string) $view);
    $xpath = new DOMXPath($document);
    $root = $xpath->query('//*[@x-data]')->item(0);
    $tabs = $xpath->query('//*[@role="tab"]');
    $handlers = [];
    foreach ($tabs as $tab) {
        $handlers[] = $tab->getAttribute('x-on:click');
    }
    $card = $xpath->query('//button[@*[name()=":aria-pressed"]]')->item(0);
    $more = $xpath->query('//button[contains(normalize-space(.), "View more")]')->item(0);

    $process = new Process(['node', base_path('tests/js/request-picker.helper.cjs')], base_path());
    $process->setInput(json_encode([
        'data' => $root->getAttribute('x-data'),
        'tabs' => $handlers,
        'choose' => $card->getAttribute('x-on:click'),
        'disabled' => $card->getAttribute(':disabled'),
        'pressed' => $card->getAttribute(':aria-pressed'),
        'more' => $more->getAttribute('x-on:click'),
        'hasMore' => $more->parentNode->getAttribute('x-show'),
    ], JSON_THROW_ON_ERROR));
    $process->mustRun();

    expect($process->getExitCode())->toBe(0);
});

it('escapes the picker note', function (): void {
    $note = '<script>alert("picker-note")</script>';
    $this->view('filament.forms.request-picker', [
        'getStatePath' => fn (): string => 'data.request_id',
        'signature' => '',
        'groups' => ['ours' => ['cards' => [], 'total' => 0], 'network' => ['cards' => [], 'total' => 0]],
        'note' => $note,
    ])->assertSee($note)->assertDontSee($note, false);
});
