<?php

declare(strict_types=1);

use Hwkdo\MsGraphLaravel\Support\OnenoteGraphPacer;
use Hwkdo\MsGraphLaravel\Support\OnenotePageMapper;

it('begrenzt graph-batches auf 20 und pausiert dazwischen', function () {
    $slept = [];
    $pacer = new OnenoteGraphPacer(
        batchSize: 50,
        batchPauseMicroseconds: 10_000_000,
        pagePauseMicroseconds: 1_000_000,
        sleeper: function (int $microseconds) use (&$slept): void {
            $slept[] = $microseconds;
        },
    );

    expect($pacer->batchSize())->toBe(20);

    $pacer->pauseBetweenBatches();
    $pacer->pauseBetweenPages();

    expect($slept)->toBe([10_000_000, 1_000_000])
        ->and($pacer->isRateLimitMessage('ApplicationThrottled'))->toBeTrue()
        ->and($pacer->isRateLimitMessage('Abschnitt nicht gefunden'))->toBeFalse();
});

it('schneidet bruchteile von onenote-zeitstempeln ab', function () {
    expect(OnenotePageMapper::modifiedAt('2026-10-20T08:00:00.9000000Z'))
        ->toBe('2026-10-20T08:00:00Z');
});
