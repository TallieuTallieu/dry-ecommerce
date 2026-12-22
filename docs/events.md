# Events

What the package tells a shop about its orders: which events there are, when
they go out, in what order, and what a listener that throws does.

## The order events

Every one extends `Tnt\Ecommerce\Events\Order\OrderEvent`, and
`getOrder()` hands back the order it is about.

| Event                      | Goes out when                                                                                                                                                                                                                                                     |
| -------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Created`                  | The order was [placed](orders.md#the-place-step), before `pay()`; again on [re-placement](orders.md#re-placement), when `isRePlaced()` answers true.                                                                                                              |
| `MoneyReceived`            | The ledger wrote a capture; `getEntry()` is it. Also on a paid order (a supplement) and on a canceled one.                                                                                                                                                        |
| `Credited`                 | [`credit()`](payment.md#credits), [`creditAsCoupon()`](payment.md#as-a-voucher) or `creditVoucher()` wrote a credit; `getEntry()` is it.                                                                                                                          |
| `BalanceChanged`           | The ledger wrote a [balance](payment.md#the-balance) other than the one the order held; `getBefore()` and `getAfter()`, in cents. Not at placing: `Created` stands for that balance.                                                                              |
| `Paid`                     | The derived payment status became `paid`. Never for a canceled order.                                                                                                                                                                                             |
| `PaymentFailed`            | The status became `failed`.                                                                                                                                                                                                                                       |
| `PaymentCanceled`          | The status became `canceled`: the payment, not the order.                                                                                                                                                                                                         |
| `PaymentExpired`           | The status became `expired`.                                                                                                                                                                                                                                      |
| `PaymentRefunded`          | The status became `refunded`.                                                                                                                                                                                                                                     |
| `PaymentPartiallyRefunded` | The status became `partially_refunded`.                                                                                                                                                                                                                           |
| `Canceled`                 | The shop [canceled](orders.md#canceling-an-order) the order. Once. `getReason()`, `getBy()` and `getCanceledAt()` say why, who and when.                                                                                                                          |
| `Edited`                   | The ledger [counted an edited order's money again](orders.md#editing-a-placed-order) (`retotal()`), every time, after `BalanceChanged`; `getBefore()` and `getAfter()`: the total, in cents. The customer's [basket](orders.md#the-customers-basket) is released. |

The payment events go out once per change of the status; see
[deriving the status](payment.md#deriving-the-status). The money events go
out once per entry written: a replayed report writes nothing and sends
nothing, and neither does a balance that did not move.

`BalanceChanged`'s `getBefore()` is the balance on the order the caller
holds: the copy handed to the ledger, not the row read again. It is exact
only inside [`OrderLock::run()`](orders.md#locking-an-order), on the copy
read under the lock, as the payment webhook and the admin's
[Cancel order](admin.md#cancel-order) run. Outside the lock a stale copy,
one another request changed since it was read, can report a wrong `before`,
or a move that request already reported. The stock events
(`Events\Stock\Incremented`, `Decremented`) are not order events: they go out
at once, wherever they happen. See [Stock](stock.md).

## Listening

Add a listener to oak's dispatcher, on the event's class or on a parent of it:

```php
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCameToNothing;

$dispatcher->addListener(Paid::class, function (Paid $event): void {
    // send the confirmation mail
});

// PaymentFailed, PaymentCanceled and PaymentExpired: no money arrived.
$dispatcher->addListener(PaymentCameToNothing::class, $offerTheCartAgain);

// Every order event.
$dispatcher->addListener(OrderEvent::class, $auditEveryEvent);
```

An order's history needs no listener: the [order log](order-log.md) keeps a
line per order event, in the change's own transaction.

The package dispatches the event object itself (oak 4.2), so a listener on a
parent class or an interface hears it too. `PaymentCameToNothing` is the
parent of the three statuses
[`cameToNothing()`](payment.md#where-the-money-stands) answers true
for. The order's `Canceled` is not one of them: the shop ended the order, and
a canceled order can still hold money that is to give back.

## When they go out

**Outside a lock, at once.** Each of the package's writes is saved on its
own, and its event goes out right after it. So `Created` goes out before
`pay()` is called, and a listener on it sees an order that is placed and not
paid. Inside a transaction of your own the events also go out at once,
before your commit: a listener can act on rows that are then rolled back.

**The ledger's, at the end of its call.** One call of `PaymentLedger`
(`start()`, `apply()`, `receive()`, `credit()`, `cancel()`, `retotal()`, …) keeps the
events it dispatches and sends them once its last write is done: the entries,
the balance and `payment_status` are all written before any listener runs. A
call made inside another, `start()` recomputing, sends with the outermost.
`restart()` is two calls: it sends the abandoned attempt's events before it
calls the gateway's `pay()`, then the new attempt's with `start()`.
When a write throws partway, the events of what was already written still go
out, then that throwable leaves the call.

**Inside [`OrderLock::run()`](orders.md#locking-an-order), after the
commit.** The outermost `run()` keeps every order event dispatched inside
it, and sends them in the order they were dispatched once it has committed
and let go of the lock. A rollback drops them: nothing they announce was
written. A nested `run()` waits for the outermost. On dry 6 a `run()` inside
a transaction of your own commits only its savepoint, so its events go out
before your commit, and the lock is still held.

The [payment webhook](payment.md#what-the-project-wires) applies its report
inside the lock, so its events go out after its commit.

Receiving an event, before keeping or sending it, the sender writes its
line in the [order log](order-log.md) when that is on: inside a lock the
line commits or rolls back with the change.

All of this goes through one sender, `Tnt\Ecommerce\Events\OrderEvents`, a
container singleton the lock, the ledger, the cart and the webhook take from
the container. A `PaymentLedger` or `Cart` built by hand with `new` and no
`events:` takes the same one from the booted app (`OrderEvents::shared()`), so
it keeps the package's reactions below and waits for the lock like the rest.
For a ledger that holds only when its `$dispatcher` is the app's own
`DispatcherInterface`. A ledger given a dispatcher of its own
(`new PaymentLedger(new Dispatcher())`), or one built where no app has booted
the package, gets a sender of its own that dispatches at once, to that
dispatcher alone, without the reactions: the app's listeners hear nothing and
no coupon is redeemed. A seeder or a test uses that to keep its writes apart.

## In what order

Sending one event runs, in this order:

1. **The package's own reactions.** On `Paid`: redeem the order's coupon
   ([Discounts](discounts.md#redemption)), then soft-delete the cart behind
   it ([Payment](payment.md#paid-releases-the-cart)). They are not listeners:
   the sender runs them before any listener, whatever order the service
   providers were registered in.
2. **The listeners on the event's class**, in the order they were added.
3. **The listeners on its parent classes**, nearest first, then those on the
   interfaces it implements.

Within one call of the ledger the events are dispatched in this order:
`MoneyReceived` and `Credited`, one per entry written, then
`BalanceChanged`, then the status event (`Paid`, `PaymentFailed`, …,
`Canceled`, or `Edited`). A listener on `BalanceChanged` finds the money's entries
written; one on the status event finds the balance written.

A NullPayment checkout dispatches `Created`, then `MoneyReceived`,
`BalanceChanged` and `Paid`; a listener on `Paid` finds the coupon already
redeemed.

## A listener that throws

**Outside a lock** it takes the event down: the listeners after it do not
run, and the throwable leaves the call that wrote: `place()`, the ledger's
method, the webhook's `handle()`. What was written before stays written.
Within one ledger call it stops neither the ledger's writes, done by then,
nor its other events: a listener on `MoneyReceived` that throws still leaves
the order paid, and `Paid` still goes out, with its reactions; then the first
throwable leaves the call.

**After a lock's commit** the change is committed already, and nothing is
rolled back. The remaining events still go out, each with its reactions;
then the first throwable leaves `run()`. A listener that must not fail the
request is added isolated, `addListener($event, $listener, isolated: true)`:
oak hands its throwable to the dispatcher's exception handler instead.

A listener may take the lock again: the lock has let go by then, so that
`run()` opens a transaction of its own, and the events it causes go out after
its commit.

## See also

- [Orders](orders.md#locking-an-order): the lock
- [Payment](payment.md#deriving-the-status): when the payment events go out
- [ADR 0002](adr/0002-events-after-commit-the-packages-reactions-first.md)
- [Order log](order-log.md): a line per event, written at dispatch
