<?php

namespace Core\Contracts;

/**
 * A feature of _Core or of an add-on. Register it on the `core/register` action:
 *
 *     add_action('core/register', function (\Core\Plugin $core) {
 *         $core->register(new \MyAddon\SomeModule());
 *     });
 */
interface Module
{
    /** Unique id, e.g. "dashboard" or "my-addon/forms" – used by the `core/modules` filter. */
    public function id(): string;

    /** Hook into WordPress. Called once, on `plugins_loaded`. */
    public function boot(): void;
}
