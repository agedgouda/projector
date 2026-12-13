<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('redirects guests to the marketing site on any host other than the local Herd domain', function () {
    $response = $this->get('https://app.project-console.com/');

    $response->assertRedirect('https://project-console.com/');
});

it('redirects guests straight to the login form on the local Herd domain, which has no marketing site of its own', function () {
    $response = $this->get('http://projector.test/');

    $response->assertRedirect('http://projector.test/login');
});

it('redirects authenticated users to the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get('/');

    $response->assertRedirect(route('dashboard'));
});
