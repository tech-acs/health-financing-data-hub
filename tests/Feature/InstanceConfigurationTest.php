<?php

test('the country instance uses environment configuration with Ethiopia defaults', function () {
    expect(config('health_financing.instance'))->toBe([
        'id' => env('HEALTH_FINANCING_INSTANCE_ID', 'ethiopia'),
        'country_code' => env('HEALTH_FINANCING_COUNTRY_CODE', 'ETH'),
        'country_name' => env('HEALTH_FINANCING_COUNTRY_NAME', 'Ethiopia'),
    ]);
});
