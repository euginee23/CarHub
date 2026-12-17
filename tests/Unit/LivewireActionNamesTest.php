<?php

use Symfony\Component\Finder\Finder;

/**
 * The names Livewire's $wire object answers itself, read from the installed
 * livewire.js so the list follows Livewire upgrades. A component action with one
 * of these names is unreachable from wire:click or wire:submit in the browser.
 *
 * @return array<int, string>
 */
function reservedWireNames(): array
{
    $script = file_get_contents(__DIR__.'/../../vendor/livewire/livewire/dist/livewire.js');

    preg_match('/var aliases = \{(.*?)\};/s', $script, $table);
    preg_match_all('/"(\w+)":\s*"\$\w+"/', $table[1] ?? '', $names);

    return $names[1];
}

test('the alias table is found in the installed Livewire', function () {
    expect(reservedWireNames())->toContain('upload', 'set', 'call', 'commit', 'watch');
});

test('no Livewire action is named after a reserved $wire name', function () {
    $reserved = reservedWireNames();
    $clashes = [];

    $components = Finder::create()
        ->files()
        ->in([__DIR__.'/../../resources/views', __DIR__.'/../../app/Livewire'])
        ->name(['*.blade.php', '*.php']);

    foreach ($components as $component) {
        preg_match_all('/public\s+function\s+(\w+)\s*\(/', $component->getContents(), $methods);

        foreach (array_intersect($methods[1], $reserved) as $method) {
            $clashes[] = $component->getRelativePathname().': '.$method.'()';
        }
    }

    expect($clashes)->toBe([]);
});

test('no Livewire action shares its name with a property of the same component', function () {
    $clashes = [];

    $components = Finder::create()
        ->files()
        ->in([__DIR__.'/../../resources/views', __DIR__.'/../../app/Livewire'])
        ->name(['*.blade.php', '*.php']);

    foreach ($components as $component) {
        $source = $component->getContents();

        preg_match_all('/public\s+function\s+(\w+)\s*\(/', $source, $methods);
        preg_match_all('/public\s+(?:readonly\s+)?\??[\w\\\\|]+\s+\$(\w+)/', $source, $properties);

        foreach (array_intersect($methods[1], $properties[1]) as $name) {
            $clashes[] = $component->getRelativePathname().': $'.$name.' and '.$name.'()';
        }
    }

    // $wire answers a name with the property first, so wire:click or wire:submit
    // on such an action reads the property and the action is never called.
    expect($clashes)->toBe([]);
});
