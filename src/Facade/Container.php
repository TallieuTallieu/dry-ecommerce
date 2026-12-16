<?php

namespace Tnt\Ecommerce\Facade;

use Oak\Contracts\Container\ContainerInterface;
use Oak\Facade;

/**
 * The container itself, for the package's static entry points that must
 * build rather than fetch, as {@see \Tnt\Ecommerce\Cart\Cart::inMemory()}
 * does. Oak keeps a facade's container private; the service provider binds
 * the container under its own contract so this can reach it.
 *
 * @internal
 *
 * @extends Facade<ContainerInterface>
 */
class Container extends Facade
{
    /**
     * @return ContainerInterface
     */
    public static function instance(): ContainerInterface
    {
        return static::getInstance();
    }

    /**
     * @return class-string<ContainerInterface>
     */
    protected static function getContract(): string
    {
        return ContainerInterface::class;
    }
}
