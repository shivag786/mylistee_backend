<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** The wheel turns while a shop is open, so a test must not depend on the hour it runs at. */
    protected function atNoon(): void
    {
        $this->travelTo(now((string) config('app.business_timezone'))->setTime(12, 0));
    }
}
