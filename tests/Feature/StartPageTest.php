<?php

namespace Tests\Feature;

use Tests\TestCase;

class StartPageTest extends TestCase
{
    public function test_start_page_redirects_to_the_zitadel_console(): void
    {
        config(['ident.issuer' => 'https://login-test.example/']);

        $this->get('/')
            ->assertRedirect('https://login-test.example/ui/console');
    }

    public function test_start_page_shows_no_framework_page(): void
    {
        $this->get('/')->assertDontSee('Laravel');
    }
}
