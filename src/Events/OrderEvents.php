<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Events;

use Oak\Contracts\Container\ContainerInterface;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Exception;
use Oak\Dispatcher\Facade\Dispatcher;
use Throwable;
use Tnt\Ecommerce\Cart\CartRelease;
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Facade\Container;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderLog;

/**
 * The one sender every order event of the package goes through. Sending
 * runs the package's own reactions first — on {@see Paid}, redeem the
 * order's coupon and release its cart ({@see CartRelease}) — then dispatches
 * the event object, so a listener on a parent class hears it too. Receiving
 * one writes its line in the {@see OrderLog} at once. Inside
 * the outermost {@see \Tnt\Ecommerce\Order\OrderLock::run()} events wait for
 * its commit and are dropped on rollback; anywhere else they go out at once.
 * A container singleton: the lock and every writer must share the queue.
 * See docs/events.md.
 */
class OrderEvents
{
    private ?DispatcherInterface $dispatcher;

    private ?ContainerInterface $app;

    /**
     * Events waiting for the lock's commit, or null while none is open.
     *
     * @var list<OrderEvent>|null
     */
    private ?array $queue = null;

    /**
     * @param DispatcherInterface|null $dispatcher Where the events go; oak's
     *        Dispatcher facade when none is given.
     * @param ContainerInterface|null $app What the package's reactions
     *        resolve their services from. Without it the sender only
     *        dispatches.
     */
    public function __construct(
        ?DispatcherInterface $dispatcher = null,
        ?ContainerInterface $app = null
    ) {
        $this->dispatcher = $dispatcher;
        $this->app = $app;
    }

    /**
     * The sender for a ledger or a cart built by hand: the app's own when
     * the package is booted and $dispatcher is none or the app's own
     * dispatcher, so the reactions run and the events wait for the lock's
     * commit as everywhere else. Otherwise one that only dispatches, at
     * once, to $dispatcher: a dispatcher of its own keeps a ledger apart
     * from the app's listeners and reactions.
     *
     * @param DispatcherInterface|null $dispatcher Where the events go; oak's
     *        Dispatcher facade when none is given.
     * @return self
     */
    public static function shared(?DispatcherInterface $dispatcher = null): self
    {
        try {
            $app = Container::instance();
        } catch (Exception) {
            // No container behind the facades: the package is not booted.
            return new self($dispatcher);
        }

        if (!$app->has(self::class)) {
            return new self($dispatcher);
        }

        // A dispatcher that is not the app's own: send there alone.
        if (
            $dispatcher !== null &&
            (!$app->has(DispatcherInterface::class) ||
                $app->get(DispatcherInterface::class) !== $dispatcher)
        ) {
            return new self($dispatcher);
        }

        /** @var self $events */
        $events = $app->get(self::class);

        return $events;
    }

    /**
     * Write the event's line in the order log, then send the event, or keep
     * it for the commit while a lock is open: the line commits or rolls back
     * with the change. See docs/order-log.md.
     *
     * @param OrderEvent $event
     * @return void
     */
    public function dispatch(OrderEvent $event): void
    {
        if ($this->app !== null && $this->app->has(OrderLog::class)) {
            /** @var OrderLog $log */
            $log = $this->app->get(OrderLog::class);
            $log->record($event);
        }

        if ($this->queue !== null) {
            $this->queue[] = $event;

            return;
        }

        $this->send($event);
    }

    /**
     * Keep every event from now on, until {@see flush()} or {@see drop()}.
     * Called by OrderLock once its transaction is open.
     *
     * @internal
     *
     * @return void
     */
    public function open(): void
    {
        $this->queue = [];
    }

    /**
     * Send what was kept, in order, and stop keeping. The queue is emptied
     * first, so an event a listener dispatches goes out at once. A listener
     * that throws does not stop the events after it: every event goes out,
     * then the first throwable is rethrown. Called by OrderLock after its
     * commit.
     *
     * @internal
     *
     * @return void
     *
     * @throws Throwable The first one a reaction or listener threw.
     */
    public function flush(): void
    {
        $queue = $this->queue ?? [];
        $this->queue = null;
        $error = null;

        foreach ($queue as $event) {
            try {
                $this->send($event);
            } catch (Throwable $thrown) {
                $error ??= $thrown;
            }
        }

        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * Forget what was kept, and stop keeping. Called by OrderLock after its
     * rollback: nothing the events announce was written.
     *
     * @internal
     *
     * @return void
     */
    public function drop(): void
    {
        $this->queue = null;
    }

    /**
     * The package's reactions, then every listener.
     *
     * @param OrderEvent $event
     * @return void
     */
    private function send(OrderEvent $event): void
    {
        $this->react($event);

        if ($this->dispatcher !== null) {
            $this->dispatcher->dispatch($event);

            return;
        }

        Dispatcher::dispatch($event);
    }

    /**
     * On {@see Paid}, redeem the order's coupon and soft-delete the cart
     * behind it. `payment_status` is not a reaction's to write: the ledger
     * derives it. Orders that are not this package's {@see Order} are left
     * alone. See docs/payment.md#paid-releases-the-cart.
     *
     * @param OrderEvent $event
     * @return void
     */
    private function react(OrderEvent $event): void
    {
        if ($this->app === null || !($event instanceof Paid)) {
            return;
        }

        $order = $event->getOrder();

        if (!($order instanceof Order)) {
            return;
        }

        $coupon = $order->discount?->coupon;

        if ($coupon !== null && $coupon->isRedeemable($order)) {
            $coupon->redeem($order);
        }

        // Resolved at send time: the default queries ecommerce_cart, and a
        // test binds its own.
        /** @var CartRelease $release */
        $release = $this->app->get(CartRelease::class);
        $release->release($order);
    }
}
