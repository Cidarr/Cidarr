<?php

use App\Support\CrfSearch;

test('finds a CRF that scores within one point of the target, without testing a scene more than four times', function (Closure $scoreFor, float $lowest, float $highest) {
    $search = new CrfSearch(95.0);
    $tested = collect();

    while (($crf = $search->next()) !== null) {
        $tested->push($crf);
        $search->record($crf, $scoreFor($crf));
    }

    expect($search->best()['crf'])->toBeGreaterThanOrEqual($lowest)->toBeLessThanOrEqual($highest)
        ->and($tested->count())->toBeLessThanOrEqual(4)
        ->and($tested->duplicates())->toBeEmpty()
        ->and($tested->min())->toBeGreaterThanOrEqual(CrfSearch::MIN_CRF)
        ->and($tested->max())->toBeLessThanOrEqual(CrfSearch::MAX_CRF);
})->with([
    'typical scene' => [fn (float $crf): float => 113.0 - $crf, 17.0, 19.0],
    'score drops slowly' => [fn (float $crf): float => 102.5 - $crf * 0.3, 21.75, 28.25],
    'score drops faster at a higher CRF' => [fn (float $crf): float => 100.0 - $crf ** 2 / 50, 14.25, 17.25],
    'easy scene that never drops below the target' => [fn (float $crf): float => 99.0 - $crf / 100, 33.0, 35.0],
]);

test('keeps the result closest to the target when no CRF comes within one point of it', function () {
    $search = new CrfSearch(95.0);

    while (($crf = $search->next()) !== null) {
        $search->record($crf, 90.0 - $crf);
    }

    expect($search->best())->toBe(['crf' => 7.0, 'score' => 83.0]);
});
