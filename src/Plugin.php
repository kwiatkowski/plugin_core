<?php

namespace MKCore;

use MKCore\Contracts\Module;

/**
 * Plugin kernel – keeps the registry of modules and boots them.
 *
 * Hooks:
 *  - action `mk_core/register` (Plugin $core)  – register modules (core and add-ons)
 *  - filter `mk_core/modules` (Module[] $modules) – remove or replace modules before they boot
 *  - action `mk_core/booted` (Plugin $core)    – everything is booted
 */
final class Plugin
{
    private static ?Plugin $instance = null;

    /** @var array<string, Module> */
    private array $modules = [];

    private bool $booted = false;

    /** @var array<string, Module> core modules switched off in the panel – registered, not booted */
    private array $off = [];

    public static function instance(): Plugin
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    public function register(Module $module): void
    {
        $this->modules[$module->id()] = $module;
    }

    public function module(string $id): ?Module
    {
        return $this->modules[$id] ?? null;
    }

    /** @return array<string, Module> */
    public function modules(): array
    {
        return $this->modules;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        // core modules
        $this->register(new Modules\Dashboard\DashboardWidget());
        $this->register(new Modules\Report\Hardening());
        $this->register(new Modules\Report\SiteReport());
        $this->register(new Modules\Update\SiteUpdate());
        $this->register(new Modules\Forms\ContactFormSlack());
        $this->register(new Modules\Forms\ContactFormMail());
        $this->register(new Modules\Site\SiteStructure());
        $this->register(new Modules\Environment\EnvSwitcher());
        $this->register(new Modules\Front\ScrollTop());
        $this->register(new Modules\General\GeneralSettings());
        $this->register(new Modules\Settings\SettingsPage());

        // the add-ons switched on (addons/*) – their addon.php hooks into mk_core/register below
        Support\Addons::load();

        do_action('mk_core/register', $this);

        $this->modules = apply_filters('mk_core/modules', $this->modules);

        // switched off on Przegląd → Moduły: kept aside – the panel still lists them, nothing of theirs runs
        // … and the parts switched in Ustawienia ogólne – all of them while that module is off
        $off = Support\Addons::off();
        $off = array_merge($off, in_array('general', $off, true) ? Modules\General\GeneralSettings::PARTS : Modules\General\GeneralSettings::partsOff());

        // … and those switched in Użytkownicy
        $accounts = Support\Settings::stored('accounts');

        foreach (\MKCore\Addons\Accounts\Accounts::PARTS as $id => $key) {
            if (array_key_exists($key, $accounts) && !$accounts[$key]) {
                $off[] = $id;
            }
        }

        foreach (array_unique($off) as $id) {
            if (isset($this->modules[$id])) {
                $this->off[$id] = $this->modules[$id];
                unset($this->modules[$id]);
            }
        }

        foreach ($this->modules as $module) {
            $module->boot();
        }

        do_action('mk_core/booted', $this);
    }

    /** @return array<string, Module> the core modules switched off */
    public function switchedOff(): array
    {
        return $this->off;
    }

    public function version(): string
    {
        return CORE_VERSION;
    }

    public function url(string $path = ''): string
    {
        return CORE_URL . '/' . ltrim($path, '/');
    }

    /** ?ver= for an asset – MK Core's version plus the file's time, so a changed CSS/JS isn't served from the cache */
    public function assetVersion(string $path): string
    {
        $time = @filemtime($this->path($path));

        return CORE_VERSION . ($time ? '-' . $time : '');
    }

    public function path(string $path = ''): string
    {
        return CORE_DIR . '/' . ltrim($path, '/');
    }
}
