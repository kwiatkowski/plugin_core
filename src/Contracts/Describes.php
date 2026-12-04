<?php

namespace MKCore\Contracts;

/**
 * A module that says what it is – its name and what it does – on the settings page (an add-on's tab, the overview).
 * It may also draw something of its own at the top of its tab: `public function renderTab(): void`.
 */
interface Describes extends Module
{
    /** e.g. "Logowanie" */
    public function name(): string;

    /** @return string[] what it does, a sentence each */
    public function about(): array;

    /** a short state for the overview, e.g. "działa" or "wyłączony – brak adresu"; [state, label], state: on, idle, off */
    public function state(): array;
}
