<?php

namespace MKCore\Contracts;

/**
 * A feature of MK Core or of an add-on. Register it on the `mk_core/register` action:
 *
 *     add_action('mk_core/register', function (\MKCore\Plugin $core) {
 *         $core->register(new \MyAddon\SomeModule());
 *     });
 */
interface Module
{
    /** Unique id, e.g. "dashboard" or "my-addon/forms" – used by the `mk_core/modules` filter. */
    public function id(): string;

    /** Hook into WordPress. Called once, on `plugins_loaded`. */
    public function boot(): void;
}
