<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A test that forgets Http::fake() fails at once instead of waiting on the network.
        Http::preventStrayRequests();

        // Some controllers call set_time_limit(300); in the test process that limit would
        // otherwise outlive the test and kill the whole run 300 seconds later.
        set_time_limit(0);
    }
}
