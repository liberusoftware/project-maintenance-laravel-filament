<?php

use Illuminate\Filesystem\Filesystem;
use Liberu\Foundation\Theme\Cache\ThemeCache;
use Liberu\Foundation\Theme\Discovery\ThemeDiscovery;
use Liberu\Foundation\Theme\Exceptions\InvalidTheme;
use Liberu\Foundation\Theme\Manifests\ThemeManifest;
use Liberu\Foundation\Theme\Services\ThemeManager;

it('writes, loads, validates, and clears ThemeCache files', function () {
    $files = new Filesystem();
    $dir = sys_get_temp_dir().'/liberu-theme-cache-'.uniqid('', true);
    $files->makeDirectory($dir, 0755, true);

    try {
        $cachePath = $dir.'/themes.cache';
        $manifest = ThemeManifest::fromFile(base_path('themes/default/theme.json'));
        $cache = new ThemeCache($files);

        $cache->write(['default' => $manifest], $cachePath);
        $loaded = $cache->load($cachePath);

        expect($loaded)->toHaveKey('default')
            ->and($loaded['default'])->toBeInstanceOf(ThemeManifest::class)
            ->and($loaded['default']->name())->toBe('default');

        $files->put($cachePath, serialize('not-an-array'));
        expect(fn () => $cache->load($cachePath))->toThrow(InvalidTheme::class);

        $files->put($cachePath, serialize(['bad' => new stdClass()]));
        expect(fn () => $cache->load($cachePath))->toThrow(InvalidTheme::class);

        $files->put($cachePath, serialize(['nested' => [new stdClass()]]));
        expect(fn () => $cache->load($cachePath))->toThrow(InvalidTheme::class);

        $cache->clear($cachePath);
        expect($files->isFile($cachePath))->toBeFalse();

        // Clearing a missing path is a safe no-op.
        $cache->clear($cachePath);
    } finally {
        $files->deleteDirectory($dir);
    }
});

it('reads valid ThemeManifest attributes and rejects malformed manifests', function () {
    $manifest = ThemeManifest::fromFile(base_path('themes/default/theme.json'));

    expect($manifest->name())->toBe('default')
        ->and($manifest->displayName())->toBe('Liberu Default')
        ->and($manifest->version())->toBeString()->not->toBeEmpty()
        ->and($manifest->provider())->toBeString()->not->toBeEmpty()
        ->and($manifest->type())->toBe('public')
        ->and($manifest->parent())->toBe('base')
        ->and($manifest->assets('css'))->toContain('resources/css/app.css')
        ->and($manifest->assets('js'))->toContain('resources/js/app.js')
        ->and($manifest->requiredCapabilities())->toBeArray()
        ->and($manifest->optionalCapabilities())->toBeArray()
        ->and($manifest->toArray())->toHaveKeys(['name', 'label', 'path']);

    $files = new Filesystem();
    $dir = sys_get_temp_dir().'/liberu-theme-manifest-'.uniqid('', true);
    $files->makeDirectory($dir, 0755, true);

    try {
        $validBase = [
            'name' => 'sample-theme',
            'display_name' => 'Sample Theme',
            'version' => '1.0.0',
            'provider' => stdClass::class,
            'type' => 'public',
            'parent' => '',
            'optimized_for' => [],
            'tested_with' => [],
            'required_capabilities' => [],
            'optional_capabilities' => [],
            'supports' => [],
            'assets' => ['css' => [], 'js' => []],
        ];

        $missingKey = $validBase;
        unset($missingKey['version']);
        $files->put($dir.'/theme.json', json_encode($missingKey, JSON_THROW_ON_ERROR));
        expect(fn () => ThemeManifest::fromFile($dir.'/theme.json'))->toThrow(InvalidTheme::class, 'missing [version]');

        $badName = array_merge($validBase, ['name' => 'Bad Name!']);
        $files->put($dir.'/theme.json', json_encode($badName, JSON_THROW_ON_ERROR));
        expect(fn () => ThemeManifest::fromFile($dir.'/theme.json'))->toThrow(InvalidTheme::class, 'name is invalid');

        $badType = array_merge($validBase, ['type' => 'unknown']);
        $files->put($dir.'/theme.json', json_encode($badType, JSON_THROW_ON_ERROR));
        expect(fn () => ThemeManifest::fromFile($dir.'/theme.json'))->toThrow(InvalidTheme::class, 'invalid type');

        $badAsset = array_merge($validBase, ['assets' => ['css' => ['../escape.css'], 'js' => []]]);
        $files->put($dir.'/theme.json', json_encode($badAsset, JSON_THROW_ON_ERROR));
        expect(fn () => ThemeManifest::fromFile($dir.'/theme.json'))->toThrow(InvalidTheme::class, 'invalid css asset');
    } finally {
        $files->deleteDirectory($dir);
    }
});

it('discovers tracked themes and rejects invalid theme directories', function () {
    $discovered = (new ThemeDiscovery([]))->discover(base_path('themes'));
    expect($discovered)->toHaveKey('default')
        ->and($discovered['default'])->toBeInstanceOf(ThemeManifest::class);

    $files = new Filesystem();
    $dir = sys_get_temp_dir().'/liberu-theme-discovery-'.uniqid('', true);
    $files->makeDirectory($dir, 0755, true);

    try {
        expect(fn () => (new ThemeDiscovery([]))->discover($dir))
            ->toThrow(InvalidTheme::class, 'No themes are installed.');

        $validManifest = [
            'name' => 'sample',
            'display_name' => 'Sample',
            'version' => '1.0.0',
            'provider' => stdClass::class,
            'type' => 'public',
            'parent' => '',
            'optimized_for' => [],
            'tested_with' => [],
            'required_capabilities' => [],
            'optional_capabilities' => [],
            'supports' => [],
            'assets' => ['css' => [], 'js' => []],
        ];

        // Directory name mismatch.
        $files->makeDirectory($dir.'/wrong-name', 0755, true);
        $files->put($dir.'/wrong-name/theme.json', json_encode($validManifest, JSON_THROW_ON_ERROR));
        expect(fn () => (new ThemeDiscovery([]))->discover($dir))
            ->toThrow(InvalidTheme::class, 'collision');
        $files->deleteDirectory($dir.'/wrong-name');

        // Missing composer.json.
        $files->makeDirectory($dir.'/sample', 0755, true);
        $files->put($dir.'/sample/theme.json', json_encode($validManifest, JSON_THROW_ON_ERROR));
        expect(fn () => (new ThemeDiscovery([]))->discover($dir))
            ->toThrow(InvalidTheme::class, 'no composer.json');

        // Inconsistent composer.json.
        $files->put($dir.'/sample/composer.json', json_encode(['type' => 'library'], JSON_THROW_ON_ERROR));
        expect(fn () => (new ThemeDiscovery([]))->discover($dir))
            ->toThrow(InvalidTheme::class, 'inconsistent');

        // Non-autoloadable provider.
        $files->put($dir.'/sample/composer.json', json_encode([
            'type' => 'liberu-theme',
            'extra' => ['liberu' => ['name' => 'sample']],
        ], JSON_THROW_ON_ERROR));
        $files->put($dir.'/sample/theme.json', json_encode(
            array_merge($validManifest, ['provider' => 'NonExistent\\MissingThemeProvider']),
            JSON_THROW_ON_ERROR,
        ));
        expect(fn () => (new ThemeDiscovery([]))->discover($dir))
            ->toThrow(InvalidTheme::class, 'not autoloadable');
    } finally {
        $files->deleteDirectory($dir);
    }
});

it('exposes global theme helper functions', function () {
    expect(theme())->toBeInstanceOf(ThemeManager::class)
        ->and(active_theme())->toBeString()->not->toBeEmpty()
        ->and(theme_asset('app.css'))->toBeString()->not->toBeEmpty()
        ->and(theme_path())->toBeString()->not->toBeEmpty()
        ->and(theme_views_path())->toBeString()->not->toBeEmpty()
        ->and(theme_layout('app'))->toBeString()->not->toBeEmpty();
});
