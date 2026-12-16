<?php

namespace Tnt\Ecommerce\Cart;

use Oak\Session\Session;
use Psr\Clock\ClockInterface;
use Tnt\Ecommerce\Model\Cart as CartModel;
use Tnt\Ecommerce\Repository\CartRepository;

/**
 * The shipped default cart storage: the session says which cart row is the
 * visitor's, and the row plus its lines hold the rest ({@see
 * DatabaseCartStorage}). The cookie-backed alternative outlives the session —
 * see {@see CookieCartStorage} and docs/cart.md.
 */
class SessionCartStorage extends DatabaseCartStorage
{
    /**
     * The session key holding the current cart's id. Read through `static::`,
     * so a subclass keeps a second cart beside this one under its own key.
     */
    public const SESSION_KEY = 'cart';

    private Session $session;

    /**
     * Repositories are built per query, not injected: a dry-dbi repository
     * accumulates criteria, so one instance cannot serve two questions.
     *
     * @param Session $session
     * @param ClockInterface|null $clock What now is for the row's timestamps.
     */
    public function __construct(Session $session, ?ClockInterface $clock = null)
    {
        $this->session = $session;
        $this->clock = $clock;
    }

    /**
     * @return CartModel|null
     */
    protected function findCart(): ?CartModel
    {
        $id = $this->session->get(static::SESSION_KEY);

        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            return null;
        }

        return CartRepository::create()
            ->byId((int) $id)
            ->notDeleted()
            ->firstOrNull();
    }

    /**
     * @param CartModel $cart
     * @return void
     */
    protected function remember(CartModel $cart): void
    {
        $this->session->set(static::SESSION_KEY, $cart->id);
        $this->session->save();
    }

    /**
     * @return void
     */
    protected function forget(): void
    {
        $this->session->set(static::SESSION_KEY, null);
        $this->session->save();
    }
}
