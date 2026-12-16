<?php

declare(strict_types=1);

use Liberu\Foundation\Theme\Services\ThemeManager;
use Liberu\Foundation\ThemeSupportLivewire\Livewire\ThemeSwitcher;
use Liberu\Foundation\ThemeSupportLivewire\ThemeSupportLivewireServiceProvider;
use Livewire\Livewire;

it('covers ThemeSupportLivewireServiceProvider and ThemeSwitcher mount, render, validation, persistence, and referer boundary', function (): void {
    $provider = $this->app->register(ThemeSupportLivewireServiceProvider::class, force: true);
    $provider->boot();

    $manager = app(ThemeManager::class);
    $themes = $manager->getThemes();
    $activeTheme = $manager->getActiveTheme();
    $targetTheme = array_key_first(array_diff_key($themes, [$activeTheme => true])) ?? $activeTheme;

    // Invalid theme returns early
    Livewire::test(ThemeSwitcher::class)
        ->assertSet('currentTheme', $activeTheme)
        ->assertSet('availableThemes', $themes)
        ->call('switchTheme', 'missing')
        ->assertNoRedirect();

    // Valid theme with unsafe Referer redirects to '/'
    Livewire::withHeaders(['Referer' => 'https://attacker.example/steal'])
        ->test(ThemeSwitcher::class)
        ->call('switchTheme', $targetTheme)
        ->assertSet('currentTheme', $targetTheme)
        ->assertDispatched('theme-changed', theme: $targetTheme)
        ->assertRedirect('/');

    // Valid theme with safe same-origin Referer redirects back to Referer
    $safeUrl = url('/dashboard?view=compact');
    $component = Livewire::test(ThemeSwitcher::class);
    $this->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => json_encode($component->snapshot, JSON_THROW_ON_ERROR),
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'switchTheme', 'params' => [$targetTheme]]],
        ]],
    ], ['X-Livewire' => 'true', 'Referer' => $safeUrl])
        ->assertSuccessful()
        ->assertJsonPath('components.0.effects.redirect', $safeUrl);
});
