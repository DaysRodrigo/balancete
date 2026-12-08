<?php

use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/locale/{locale}', function (string $locale) {
    session(['locale' => $locale]);

    // Back to the page the user was on, but only inside the app: the Referer comes from the browser.
    $previous = url()->previous();
    $local = str_starts_with($previous, url('/').'/');

    return redirect($local ? $previous : '/admin');
})->whereIn('locale', array_keys(SetLocale::LOCALES))->name('locale');
