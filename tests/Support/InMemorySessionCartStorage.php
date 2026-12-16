<?php

declare(strict_types=1);

namespace Tests\Support;

use Oak\Session\Session;
use Psr\Clock\ClockInterface;
use Tnt\Ecommerce\Cart\SessionCartStorage;
use Tnt\Ecommerce\Model\Cart as CartModel;

/**
 * The real {@see SessionCartStorage}, its new rows an {@see InMemoryCart} in
 * a {@see CartTable}, and its order claim answered from that table. Looking a
 * remembered row up is still a query: a test reads the cart the instance
 * created, or one that has no row yet.
 */
class InMemorySessionCartStorage extends SessionCartStorage
{
    use ClaimsInCartTable;

    public function __construct(
        Session $session,
        private readonly CartTable $table,
        ?ClockInterface $clock = null
    ) {
        parent::__construct($session, $clock);
    }

    /**
     * @return CartModel
     */
    protected function newCartRow(): CartModel
    {
        return new InMemoryCart($this->table);
    }
}
