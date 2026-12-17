<?php

namespace Tests;

use dry\http\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // dry's default is nl; the package's words are asserted in English
        // unless a test picks another language.
        Response::$language = 'en';
    }
}
