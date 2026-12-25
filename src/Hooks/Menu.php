<?php

declare(strict_types=1);

namespace BadRush\Proxy\Hooks;

use BadRush\Proxy\ProxyServiceProvider;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;

final class Menu implements MenuEntryHook
{
    public function authorize(?Authenticatable $user = null): bool
    {
        if ($user instanceof Authorizable) {
            return $user->can('global-read') || $user->can('plugin.admin');
        }

        return true;
    }

    /**
     * LibreNMS renders MenuEntryHook via:
     * `@foreach($menu_hooks as [$view, $data]) <li>@include($view, $data)</li> @endforeach`
     *
     * @param  array<string, mixed>  $settings
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function handle(string $pluginName = ProxyServiceProvider::PLUGIN_NAME, array $settings = []): array
    {
        return [
            "{$pluginName}::menu",
            [
                'title' => 'Edge Proxies',
                'url' => route('librenms-proxy.dashboard'),
                'settings' => $settings,
            ],
        ];
    }
}
