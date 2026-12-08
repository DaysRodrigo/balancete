<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language picked in the user menu wins; without one, the first language of the browser
 * that the app ships (any Portuguese is pt_BR); otherwise APP_LOCALE. Anything else is ignored.
 */
class SetLocale
{
    public const LOCALES = ['pt_BR' => 'Português', 'en' => 'English'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('locale');

        if (is_string($locale) && array_key_exists($locale, self::LOCALES)) {
            App::setLocale($locale);
        } elseif ($browser = $this->browserLocale($request)) {
            App::setLocale($browser);
        }

        return $next($request);
    }

    /** Accept-Language comes from the browser: only its language codes are compared, never used as given. */
    private function browserLocale(Request $request): ?string
    {
        foreach ($request->getLanguages() as $language) {
            $locale = match (strtolower(strtok($language, '_-'))) {
                'pt' => 'pt_BR',
                'en' => 'en',
                default => null,
            };
            if ($locale !== null) {
                return $locale;
            }
        }

        return null;
    }
}
