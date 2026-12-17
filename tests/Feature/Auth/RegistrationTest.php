<?php

use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
});

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk()
        ->assertSee('logo-dark.png', false)
        ->assertSee(route('affiliate.register'), false)
        ->assertSee('data-icon="user-circle"', false)
        ->assertDontSee('cdn.hugeicons.com', false);
});

test('new customers can register', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'phone_number' => '91234567',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('customer.dashboard', absolute: false));

    $this->assertAuthenticated('customer');
});

test('production registration accepts eight characters with a letter and a digit', function (): void {
    $this->app->instance('env', 'production');
    $this->withSession(['_token' => 'production-password-test-token'])
        ->withHeader('X-CSRF-TOKEN', 'production-password-test-token');

    $this->post(route('register.store'), [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'phone_number' => '91234567',
        'password' => 'a1234567',
        'password_confirmation' => 'a1234567',
    ])->assertSessionHasNoErrors()
        ->assertRedirect(route('customer.dashboard', absolute: false));

    $this->assertAuthenticated('customer');
});

test('production registration rejects passwords that fail the shared rules', function (string $password): void {
    $this->app->instance('env', 'production');
    $this->withSession(['_token' => 'production-password-test-token'])
        ->withHeader('X-CSRF-TOKEN', 'production-password-test-token');

    $this->post(route('register.store'), [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'phone_number' => '91234567',
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertSessionHasErrors('password');

    $this->assertGuest('customer');
})->with([
    'seven characters' => 'abc1234',
    'no letters' => '12345678',
    'no digits' => 'password',
    'fraction instead of a digit' => 'abcdefg½',
]);
