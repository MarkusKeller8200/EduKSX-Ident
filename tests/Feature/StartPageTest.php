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

    public function test_tiles_are_listed_and_invalid_entries_are_skipped(): void
    {
        config(['ident.home.tiles' => 'glossary|Glossary (Test)|https://glossary-test.example;'
            .'registry|Registry (Test)|https://registry-test.example;'
            .'unbekannt|X|https://x.example;registry|Ohne TLS|http://y.example;kaputt']);

        $this->get('/')
            ->assertOk()
            ->assertSeeInOrder(['Glossary (Test)', 'Registry (Test)'])
            ->assertSee('href="https://glossary-test.example"', false)
            ->assertDontSee('https://x.example', false)
            ->assertDontSee('http://y.example', false);
    }

    public function test_without_tiles_there_is_no_list(): void
    {
        config(['ident.home.tiles' => '']);

        $this->get('/')->assertOk()->assertDontSee('aria-label="Anwendungen"', false);
    }
}
