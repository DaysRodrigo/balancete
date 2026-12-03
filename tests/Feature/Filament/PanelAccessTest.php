<?php

use App\Models\User;

it('redirects a guest to the login page', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->get('/admin/transactions')->assertRedirect('/admin/login');
});

it('serves the login page in Portuguese', function () {
    $this->get('/admin/login')->assertOk()->assertSee('lang="pt-BR"', false)->assertSee('Senha');
});

it('lets an authenticated user into the panel', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/admin')->assertOk();
    $this->get('/admin/imports')->assertOk()->assertSee('Importações');
    $this->get('/admin/transactions')->assertOk()->assertSee('Transações');
});
