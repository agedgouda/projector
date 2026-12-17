<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('tells crawlers not to index or follow the login page', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
});

it('adds no robots meta tag to other pages', function (string $routeName) {
    $this->get(route($routeName))
        ->assertOk()
        ->assertDontSee('name="robots"', false);
})->with([
    'register' => 'register',
    'forgot password' => 'password.request',
]);
