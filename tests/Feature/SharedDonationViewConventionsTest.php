<?php

it('keeps shared donation views free of embedded CSS', function (string $view): void {
    $source = file_get_contents(resource_path('views/filament/forms/'.$view.'.blade.php'));

    expect($source)->not->toMatch('/<style\b|\sstyle\s*=/i');
})->with(['option-cards', 'request-picker', 'target-change-review']);
