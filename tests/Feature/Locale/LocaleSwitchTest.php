<?php

use App\Models\User;
use App\Tools\ListTransactions;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;

it('defaults the panel to pt-BR', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/admin')->assertOk()->assertSee('lang="pt-BR"', false);
});

it('switches to English and back, keeping the choice in the session', function () {
    $this->actingAs(User::factory()->create());

    $this->from('/admin/transactions')->get('/locale/en')
        ->assertRedirect('/admin/transactions')
        ->assertSessionHas('locale', 'en');
    $this->get('/admin')->assertOk()->assertSee('lang="en"', false);

    $this->get('/locale/pt_BR')->assertSessionHas('locale', 'pt_BR');
    $this->get('/admin')->assertSee('lang="pt-BR"', false);
});

it('refuses a locale it does not ship', function () {
    $this->get('/locale/fr')->assertNotFound();
    $this->get('/locale/..%2F..%2Fetc')->assertNotFound();
});

it('offers the other language in the user menu', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/admin')->assertSee('English')->assertSee(url('/locale/en'), false);
    $this->withSession(['locale' => 'en'])->get('/admin')->assertSee('Português')->assertSee(url('/locale/pt_BR'), false);
});

it('ignores a tampered locale in the session', function () {
    $this->actingAs(User::factory()->create());

    $this->withSession(['locale' => 'xx'])->get('/admin')->assertOk()->assertSee('lang="pt-BR"', false);
});

it('validates forms in pt-BR by default and in English when chosen', function () {
    expect(Validator::make([], ['nome' => 'required'])->errors()->first())->toBe('O campo nome é obrigatório.');

    App::setLocale('en');
    expect(Validator::make([], ['name' => 'required'])->errors()->first())->toBe('The name field is required.');
});

it('keeps the tool errors the LLM reads in English whatever the locale', function () {
    App::setLocale('pt_BR');

    $result = (new ListTransactions)->handle(['limit' => 999]);

    expect($result['error'])->toBe('The limit field must not be greater than 50.')
        ->and(App::getLocale())->toBe('pt_BR');
});

it('never redirects to another site after switching', function () {
    $this->withHeader('Referer', 'https://evil.example/phish')->get('/locale/en')->assertRedirect('/admin');
    $this->withHeader('Referer', '//evil.example/phish')->get('/locale/en')->assertRedirect('/admin');
});

it('opens in the browser language when nothing was picked', function (?string $header, string $lang) {
    $this->actingAs(User::factory()->create());

    $request = $header === null ? $this : $this->withHeader('Accept-Language', $header);

    $request->get('/admin')->assertOk()->assertSee("lang=\"$lang\"", false);
})->with([
    'English browser' => ['en-US,en;q=0.9', 'en'],
    'Brazilian browser' => ['pt-BR,pt;q=0.9,en;q=0.8', 'pt-BR'],
    'Portugal browser' => ['pt-PT,pt;q=0.9', 'pt-BR'],
    'French first, English second' => ['fr-FR,fr;q=0.9,en;q=0.5', 'en'],
    'only an unknown language' => ['fr-FR', 'pt-BR'],
    'no header' => [null, 'pt-BR'],
    'garbage' => ['../../etc;q=x', 'pt-BR'],
]);

it('keeps the language picked in the menu over the browser one', function () {
    $this->actingAs(User::factory()->create());

    $this->withHeader('Accept-Language', 'en-US')->withSession(['locale' => 'pt_BR'])
        ->get('/admin')->assertSee('lang="pt-BR"', false);
    $this->withHeader('Accept-Language', 'pt-BR')->withSession(['locale' => 'en'])
        ->get('/admin')->assertSee('lang="en"', false);
});
