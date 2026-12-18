<?php

use App\Models\Vehicle;

test('every public page declares a responsive viewport', function (string $routeName) {
    $this->get(route($routeName))
        ->assertOk()
        ->assertSee('name="viewport" content="width=device-width, initial-scale=1.0"', escape: false);
})->with(['home', 'vehicles.index', 'how-it-works', 'about', 'contact', 'faq', 'terms']);

test('the auth and error shells declare a responsive viewport too', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('name="viewport" content="width=device-width, initial-scale=1.0"', escape: false);

    $this->view('errors.404')
        ->assertSee('name="viewport" content="width=device-width, initial-scale=1.0"', escape: false);
});

test('the vehicle page pins a booking bar for phones', function () {
    $vehicle = Vehicle::factory()->create();

    $this->get(route('vehicles.show', $vehicle))
        ->assertOk()
        // Fixed to the viewport foot, hidden once the sticky desktop panel is available.
        ->assertSee('fixed inset-x-0 bottom-0', escape: false)
        ->assertSee('lg:hidden', escape: false)
        // Jumps to the full booking panel further down the page.
        ->assertSee('href="#book"', escape: false)
        ->assertSee('id="book"', escape: false);
});

test('only pages with a mobile action bar raise the floating assistant', function () {
    // The assistant is positioned from --fab-offset, which this class overrides below lg.
    $vehicle = Vehicle::factory()->create();

    $this->get(route('vehicles.show', $vehicle))
        ->assertOk()
        ->assertSee('has-mobile-actionbar', escape: false);

    $this->get(route('home'))
        ->assertOk()
        ->assertDontSee('has-mobile-actionbar', escape: false);
});

test('the browse filters collapse behind a toggle on small screens', function () {
    $this->get(route('vehicles.index'))
        ->assertOk()
        ->assertSee('aria-controls="vehicle-filters"', escape: false)
        ->assertSee('lg:hidden', escape: false);
});

test('the marketing nav ships a mobile menu toggle', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee('aria-controls="mobile-nav"', escape: false)
        ->assertSee('Toggle navigation');
});

test('a vehicle typed with one very long word wraps instead of widening the page', function () {
    $word = str_repeat('abcdefghijklmnopq', 6);
    $vehicle = Vehicle::factory()->create([
        'model' => 'Vios'.$word,
        'location' => 'Pagadian'.$word,
        'description' => $word,
        'features' => ['Feature'.$word],
    ]);

    $this->get(route('vehicles.show', $vehicle))
        ->assertOk()
        // The main column may shrink below its longest word, and the title, location
        // and feature rows (flex items) break that word.
        ->assertSee('lg:grid-cols-[minmax(0,1fr)_22rem]', escape: false)
        ->assertSee('<h1 class="text-3xl font-bold tracking-tight text-zinc-900 [overflow-wrap:anywhere] sm:text-4xl">', escape: false)
        ->assertSee('<span class="flex min-w-0 items-center gap-1.5 [overflow-wrap:anywhere]">', escape: false)
        ->assertSee('<li class="flex min-w-0 items-center gap-2.5 text-sm text-zinc-700 [overflow-wrap:anywhere]">', escape: false)
        ->assertSee($word);
});

test('the stylesheet breaks long words and keeps template-less grid columns inside the screen', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    expect($css)
        ->toContain("body {\n        overflow-wrap: break-word;\n    }")
        ->toContain('grid-auto-columns: minmax(0, auto);')
        ->toContain("[data-flux-callout] [data-slot='content']");
});
