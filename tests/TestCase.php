<?php

namespace Tests;

use dry\http\Response;
use Oak\Container\Container;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Oak\Dispatcher\Dispatcher;
use Oak\Facade;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // dry's default is nl; the package's words are asserted in English
        // unless a test picks another language.
        Response::$language = 'en';

        // The facades' container is static: without this, a test's ledger
        // or cart built by hand would take the sender a previous test booted
        // (OrderEvents::shared()). An app with a dispatcher and no package;
        // a test that boots one sets its own.
        $app = new Container();
        $app->singleton(DispatcherInterface::class, Dispatcher::class);
        Facade::setContainer($app);
    }
}
