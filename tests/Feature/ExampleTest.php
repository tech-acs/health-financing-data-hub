<?php

use App\Models\User;

it('the public landing page presents the Data Hub', function () {
    $response = $this->get('/');

    $response->assertSuccessful()
        ->assertSee('Turn health financing data into evidence you can trust.')
        ->assertSee('timely, granular, comparable SHA 2011 evidence')
        ->assertSee('disaggregation needed to direct resources')
        ->assertSee('an auditable path from source transactions')
        ->assertSee('Data Ingestion')
        ->assertSee('Health Accounts Engine')
        ->assertSee('Analytics &amp; Publication', false)
        ->assertSee('Simulator')
        ->assertSee('Sign in to the Data Hub')
        ->assertDontSee('hover:bg-primary-soft hover:underline', false)
        ->assertDontSee('Register');
});

it('authenticated visitors can open the workspace from the landing page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/')
        ->assertSuccessful()
        ->assertSee('Open the workspace')
        ->assertDontSee('Sign in to the Data Hub');
});
