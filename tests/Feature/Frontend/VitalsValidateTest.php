<?php

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/*
| R4.1: the examination's measurement boxes tell staff a value is outside its limit as they leave
| the box, in the browser. The check is run here with node over the very file the page loads. The
| cases are in tests/js/vitals-validate.test.mjs.
*/

it('checks a measurement against its limits in the browser as staff leave the box (R4.1)', function (): void {
    $node = (new ExecutableFinder)->find('node');

    if ($node === null) {
        $this->markTestSkipped('node is not available on this machine.');
    }

    $process = new Process([$node, base_path('tests/js/vitals-validate.test.mjs')], base_path());
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput())
        ->and($process->getOutput())->toContain('vitals-validate: ok');
});
