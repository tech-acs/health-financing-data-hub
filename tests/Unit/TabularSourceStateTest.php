<?php

use App\Services\Processing\TabularValueConverter;

test('scalar interpretation preserves distinct missing source states', function (mixed $source, bool $present, string $state) {
    $result = (new TabularValueConverter)->convert($source, $present, ['type' => 'text', 'missing_tokens' => ['NA']]);
    expect($result['value'])->toBeNull()->and($result['state'])->toBe($state);
})->with([
    [null, false, 'absent'],
    [null, true, 'null'],
    ['', true, 'empty'],
    ['NA', true, 'missing_token'],
]);
