<?php

namespace Tests\Feature;

use Tests\TestCase;

class StartPageTest extends TestCase
{
    public function test_start_page_links_to_the_configured_address(): void
    {
        config(['ident.home.url' => 'https://test.example/', 'ident.home.label' => 'Zur Testumgebung']);

        $this->get('/')
            ->assertOk()
            ->assertSee('EduKSX Ident')
            ->assertSee('href="https://test.example/"', false)
            ->assertSee('Zur Testumgebung');
    }

    public function test_start_page_sets_no_cookies_and_loads_nothing_external(): void
    {
        $response = $this->get('/');

        $this->assertSame([], $response->headers->getCookies());
        $response->assertDontSee('<script', false)
            ->assertDontSee('Laravel');
    }

    public function test_link_is_escaped(): void
    {
        config(['ident.home.label' => '<b>x</b>']);

        $this->get('/')->assertDontSee('<b>x</b>', false);
    }
}
