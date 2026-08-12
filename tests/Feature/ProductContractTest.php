<?php

test('the health boundary is available', function () {
    $this->get('/up')->assertSuccessful();
});

test('the product contract identifies the Ethiopia instance and reserved seams', function () {
    $response = $this->getJson('/api/v1/product-contract?country=ETH');

    $response->assertSuccessful()
        ->assertJsonPath('contract_version', '1.0')
        ->assertJsonPath('instance.id', 'ethiopia')
        ->assertJsonPath('instance.country_code', 'ETH')
        ->assertJsonPath('instance.country_name', 'Ethiopia')
        ->assertJsonMissingPath('instances')
        ->assertJsonPath('health.endpoint', '/up')
        ->assertJsonPath('seams.identity.status', 'reserved')
        ->assertJsonPath('seams.ingestion.status', 'reserved')
        ->assertJsonPath('seams.canonical_sha_data.status', 'reserved')
        ->assertJsonPath('seams.analytics.status', 'reserved')
        ->assertJsonPath('seams.scenario_storage.status', 'reserved');
});

test('the product contract rejects an unspecified country scope', function () {
    $this->getJson('/api/v1/product-contract')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('country');
});

test('the product contract rejects a different country scope', function () {
    $this->getJson('/api/v1/product-contract?country=UGA')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('country');
});
