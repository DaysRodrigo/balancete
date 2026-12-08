<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach Ollama (or anything else): Prism uses Laravel's Http client.
        Http::preventStrayRequests();

        // Symfony fakes "Accept-Language: en-us" on every test request; a test that cares about
        // the browser language sends its own header.
        $this->withServerVariables(['HTTP_ACCEPT_LANGUAGE' => '']);
    }
}
