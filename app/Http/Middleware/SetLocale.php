<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/** Applies the language picked in the user menu; anything else in the session is ignored. */
class SetLocale
{
    public const LOCALES = ['pt_BR' => 'Português', 'en' => 'English'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('locale');

        if (is_string($locale) && array_key_exists($locale, self::LOCALES)) {
            App::setLocale($locale);
        }

        return $next($request);
    }
}
