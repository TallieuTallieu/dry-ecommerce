# Orders

What placing an order writes, what it freezes, and what it deliberately does
not.

An order is a statement about the past. Most of the design below follows from
that one sentence: an invoice may not change because somebody edited their
address book, renamed their company, or switched the shop's pricing convention.

## Draft, placed or canceled: the order state

`ecommerce_order.state` says where an order stands in its own lifecycle:

```php
use Tnt\Ecommerce\Order\OrderState;

$order->getState(); // OrderState::Draft | Placed | Canceled
```

A **draft** is a checkout form in progress, persisted as a row so it survives
the visitor leaving: the project writes identity and address columns onto it
as the form advances, and nothing else exists yet — no lines, no reference, no
events. Every column placement writes is nullable, and NULL is what "not
filled in yet" looks like — a draft's row is honest about its gaps, and the
partial insert is legal under MySQL's strict mode. The readers cast: an
unfilled name reads `''`, unfrozen money reads `0`. A **placed** order has
been frozen from the cart by the [place-step](#the-place-step). A
**canceled** order was placed, then the shop ended it
([canceling an order](#canceling-an-order)). There is deliberately no state
between draft and placed: an
overview/review page renders **live** from the cart, so prices are always
current, and anything a frozen middle state held would need re-validating at
accept anyway. "Fixed" — placed and paid — is a query
(`placed()` + `withPaymentStatus(PaymentStatus::Paid)`), not a state.

Two readings worth knowing:

- **Empty is draft, an unknown word is placed.** The column defaults to
  `draft`, and `getState()` reads an empty state (`''` or `NULL`) as `Draft`.
  A word the package does not know — a project's own, such as `shipped` —
  reads as `Placed`. SQL reads them the same: placed is "neither `''` nor
  `draft`", so such an order is listed, counted, never reaped and never
  re-placed as a draft. A project upgrading from rows that hold `''` for real
  orders sets them to `placed` first; see [From 1.x](from-1x.md).
- **Lists must scope.** `OrderRepository::placed()` keeps drafts out; every
  admin list and customer order history should go through it. It keeps
  canceled orders in: they were placed, and a customer's history still shows
  them. `drafts()` is the reaper's scope, and nothing a list should show.
  It matches `draft` alone: a row with an empty state is never reaped, so a
  real order a project has not fixed yet is never deleted.

### The reaper

Abandoned drafts are deleted by a console command:

```sh
php oak ecommerce:reap-drafts
```

It deletes orders `WHERE state = 'draft' AND updated < now − lifetime`, lines
first, and reports the count. The lifetime is `ecommerce.cart_lifetime` (days
— the same knob the [cookie cart](cart.md#the-cookie-cart) lives by), and the
command **refuses to run when it is unset**: any figure it invented would
silently delete drafts whose carts the shop considers alive. The clock is the
draft's own `updated` — touched on every progressive save; a draft need not
have a cart link yet. But a stale draft is **spared while its basket is in
use**: a living cart pointing at the draft, itself touched after the cutoff,
keeps it — adding a line touches the cart, not the draft, and a visitor who
kept shopping must not lose their half-filled form. Placed orders are never
candidates, nor are canceled ones. Run it on a schedule.

## Canceling an order

A shop that will not deliver an order cancels it. A canceled order **owes
nothing**: its balance is 0 − net, so whatever money it kept reads as to give
back until it has gone back.

```php
$ledger = \Tnt\Ecommerce\Facade\Shop::ledger(); // the container's PaymentLedger

$ledger->cancel($order, 'Out of stock', 'Jan (admin)'); // true: this call canceled it
if ($order->getToGiveBack() > 0) {
    $ledger->creditAsCoupon($order, $order->getToGiveBack(), 'Order canceled'); // a voucher for it
}

$order->getCanceledAt(); // when, in unix time
```

`PaymentLedger::cancel(Order $order, ?string $reason = null, ?string $by = null): bool`
writes the state `canceled`, `canceled_at` and the balance, and dispatches
`Canceled`. It answers `true` only for the call that canceled the order:

- **Only a placed order.** A draft throws `Tnt\Ecommerce\NotPlaced`: it owes
  nothing and has nothing to cancel; so does an empty state, which reads as
  a draft. A state word of the project's own reads as placed and cancels.
- **One write.** The state, the balance and `canceled_at` (now, from the
  ledger's clock) land in one
  `UPDATE … SET state, balance, canceled_at, updated … WHERE state NOT IN ('', 'draft', 'canceled')`,
  never through `save()`: a canceled order never still owes its total, and a
  webhook's newer status is never put back. Do not `save()` a copy of the
  order loaded before the cancel either: it would put `placed` back.
- **`Canceled` once.** Only the call whose write canceled the order
  dispatches it, after `BalanceChanged` when the balance moved, and answers
  `true`. Canceling again — the same request, another one at the same
  moment, a double click — rewrites the balance alone, dispatches nothing and
  answers `false`; `canceled_at` keeps the first time. Inside
  [`OrderLock::run()`](#locking-an-order) the events go out after the
  commit, as every order event does; see [Events](events.md).
- **Why and who, on the event.** `$reason` and `$by` are free text, kept on
  `Canceled` (`getReason()`, `getBy()`) and not on the order: the
  [order log](order-log.md), once on, keeps them on its `canceled` line. `getCanceledAt()`
  on the event is the `canceled_at` written.
- **`canceled_at`.** `Order::getCanceledAt()` reads it, `null` while the
  order stands. An order canceled before the column existed reads `null`
  too: nothing backfills it.
- **No status, no money.** The payment status stays what the payment did
  (`paid`, `pending`, …) and no ledger entry is written, with one
  exception: an order nobody paid for gets a
  [voucher's take](payment.md#vouchers) given back by the call that
  canceled it.

The money going back is a second call, the project's: a refund through the
gateway (it lands with its report, once final),
[`creditAsCoupon()`](payment.md#as-a-voucher) for a new voucher worth the
money kept, [`credit()`](payment.md#credits) for a discount code of your
own, or [`creditVoucher()`](payment.md#a-canceled-order-with-a-voucher) for
a voucher's take, back on the same voucher.
Either brings net, and so the balance, to 0. Until then the order is in
[`toGiveBack()`](#finding-orders). See
[Payment](payment.md#a-canceled-order) for the balance and position.

A canceled order is never [re-placed](#re-placement): `place()` throws
`Tnt\Ecommerce\AlreadyCanceled`, paid or not — not `AlreadyPaid`, which a
checkout catches to show a paid order's confirmation. A new basket is a new
order. It keeps its
reference, its lines and its frozen total: it is still a statement of what
was ordered.

## Locking an order

Two requests that change the same order at the same moment — two staff
edits, an edit and a cancel — overwrite each other unless they take turns.
`OrderLock` makes them take turns: it locks the order's row, runs your
change, and commits.

```php
$lock = $app->get(\Tnt\Ecommerce\Order\OrderLock::class);

$lock->run($order, function (Order $order) use ($ledger): void {
    $ledger->cancel($order); // the order as read under the lock
});
```

`OrderLock::run(Order|int $order, callable $fn): mixed`:

- **Its own transaction.** It starts a transaction at read committed —
  on dry 6 with `start_transaction('READ COMMITTED')`, before dry 6 with
  `SET TRANSACTION ISOLATION LEVEL` and a start — locks the row with
  `OrderRepository::lock()`, calls `$fn` with the order and commits. Read
  committed so every read inside `$fn` sees what the request it waited for
  committed, not a snapshot from before the wait.
- **A fresh copy.** `$fn` gets the order read under the lock, not the one you
  passed in, and of its class: a project's subclass of `Order` stays one;
  change that copy. An id works too, read as the
  [configured order class](#a-projects-own-models). No such row throws
  `Tnt\Ecommerce\UnknownOrder`.
- **All or nothing.** Anything `$fn` throws rolls the transaction back and is
  rethrown. What `$fn` returns, `run()` returns.
- **Events after the commit.** The order events dispatched inside `$fn` wait
  for the commit and go out once the lock is let go, in order; a rollback
  drops them. A listener that throws then leaves `run()` with the change
  committed. See [Events](events.md#when-they-go-out).
- **Nests.** A `run()` inside another `run()` locks and calls, inside the
  outer transaction; only the outermost commits or rolls back, and sends
  the events. Take it from
  the container: it is a singleton, and a second instance would not know it
  is nested.
- **Inside your own transaction, on dry 6.** dry 6 nests transactions, so
  `run()` becomes a savepoint in yours: its commit only releases the
  savepoint, its rollback undoes only its part, and the row stays locked
  until your transaction ends. The level is your transaction's, not read
  committed: at dry's default, repeatable read, a plain read in `$fn` sees
  your snapshot (the locked order itself is read fresh). Start yours with
  `start_transaction('READ COMMITTED')` to keep the guarantee above. The
  events go out once `run()` is done, before your commit.
- **Never inside your own transaction, before dry 6.** MySQL refuses to
  change the isolation level inside one, so `run()` throws before it starts
  a transaction (else dry's `START TRANSACTION` would commit yours). There,
  lock the row yourself with
  `OrderRepository::create()->lock($id)` — read as the configured order
  class — or `lock($id, YourOrder::class)` for another subclass: it sends
  `SELECT … FOR UPDATE` and
  starts nothing, so the lock lasts until your transaction ends — outside a
  transaction it ends with the statement. It answers `null` when there is no
  row.

The [payment webhook](payment.md#what-the-project-wires) takes the lock too:
it asks the gateway for its report first, then applies it to the order read
under the lock. A webhook waits for your `run()`, and yours for its. Outside
the lock, write money through `PaymentLedger` all the same: its
single-column writes do not put back what a webhook changed.

## What placing writes

In this order, in `Cart::place()` — and `Cart::checkout()`, which is one call
into it with a fresh order:

1. `Customer::linkTo($userId)` — the account link, **before** the order is
   written, because the order points at the customer row and that row has to
   be finished by then. Skipped entirely for a guest (null customer).
2. On re-placement: the order's existing lines are deleted, so the copy in
   step 10 replaces rather than stacks.
3. The money: `total`, `subtotal`, `reduction`, `fulfillment_cost`, `tax`,
   and `fulfillment_reduction` — the part of `reduction` that came off
   delivery, which only a coupon that [reaches
   delivery](discounts.md#what-a-coupon-reaches) puts there; `0` otherwise,
   `NULL` on an order placed before the column existed.
   `Order::getFulfillmentReduction()` reads it as cents, as
   `getFulfillmentCost()` reads `fulfillment_cost`.
   Beside the money, the two rates an edit needs:
   `delivery_vat_percentage`, the [delivery rate](tax.md#delivery) it was
   taxed at, and `discount_percentage`, what the shipped percentage coupon
   took off (`7.5`) — `NULL` for a fixed coupon, a shop's own coupon, or
   none. `getDeliveryVatPercentage()` and `getDiscountPercentage()` read
   them as numbers.
4. `prices` — the [price convention](tax.md) the order was placed under.
5. `fulfillment_method` — the id, as a string — and `fulfillment_attributes`,
   the order's **own copy** of the method's required attributes, as JSON, or
   null. See below.
6. `state` — `placed`.
7. `payment_id` cleared — no attempt is current until `pay()` starts one —
   and `payment_status` derived from the [ledger](payment.md#the-ledger):
   `pending`, or whatever money earlier attempts left on it.
8. `discount` — the code that was in force, or null. The coupon behind it is
   redeemed on `Paid`, honouring the frozen `reduction` — see
   [Discounts](discounts.md#redemption), and
   [The discount it was placed with](#the-discount-it-was-placed-with) for
   reading it back.
9. **If a customer was given:** `customer` — the foreign key — and
   `freezeCustomer($customer)`, the order's **own copy** of who placed it.
   With no customer, both stay exactly as they were: a guest draft already
   carries its identity, and placing must not blank it.
10. Save the columns of steps 3 to 9 and `balance` — nothing else, see
    [Writing an order](payment.md#writing-an-order); a new order is inserted
    whole. Then generate `order_id` and save it, **if there is none yet** —
    a re-placed order keeps the reference the customer was quoted.
11. Every cart line, through `Order::copyLines()` — the frozen line total,
    **the line's options** and its title, as the order's own copy, and its
    share of the reduction. See [Order lines](#order-lines).
12. The cart→order link: the cart row's `order` column, through
    `CartStorageInterface::setOrderId()`. See
    [Cart](cart.md#the-cart-order-link).
13. `Created` is dispatched (it goes out at once, or after the commit
    inside a lock: see [Events](events.md#when-they-go-out)); then
    `PaymentInterface::pay()`, whose answer
    `PaymentLedger::start()` records — the attempt, `payment_id`, the status.
    Only a `PaymentRedirect` sends the visitor away, through
    `RedirectorInterface`; after a settled or refused payment `place()`
    returns the order and the project's controller sends the visitor on. See
    [Payment](payment.md#what-pay-answers), and
    [placing without a redirect](#placing-without-a-redirect).

## The discount it was placed with

`discount` points at a code row, and a code row can be deleted after the
order was placed — reading `$order->discount` then throws dry's
`FetchException`. The order answers what a shop needs without it:

| Method                      | Answers                                                             |
| --------------------------- | ------------------------------------------------------------------- |
| `getDiscountCode()`         | The code as stored (`SUMMER10`), or null: none, or its row is gone. |
| `discountReachedDelivery()` | Whether the discount came off delivery too.                         |
| `getDiscountPercentage()`   | The shipped percentage coupon's percentage (`7.5`), else null.      |

`discountReachedDelivery()` asks the coupon's `Reach::reachesDelivery()` while
the code and the coupon exist, else what the order froze:
`getFulfillmentReduction() > 0`. It is what a VAT breakdown of the order hands
`Reach::fromAmounts(...)->split()` — see
[Discounts](discounts.md#what-a-coupon-reaches).

## The place-step

`checkout()` is the one-shot flow: a fresh order, filled and placed in one
call. The place-step is the same body over an order that already exists:

```php
// The project created a draft as the form advanced:
$draft = Order::newDraft(); // state draft, created/updated now, the rest NULL
$draft->first_name = $form->get('first_name'); // progressively, per save
$draft->save();

// ...and when the customer accepts:
$order = $cart->place($draft); // guest — identity stays as written
$order = $cart->place($draft, $customer); // account — identity frozen anew
```

`place()` freezes the draft from the cart exactly as `checkout()` would a
fresh order — same money, same lines, same events, same `pay()` — and hands
back the **same row**, never a sibling. A draft gets no events before this
moment: `Created` means placement, not draft birth.

### Placing without a redirect

The shipped redirector sends the header and exits, so nothing after
`place()` runs once a payment redirects — not a commit, not a lock release.
`placeWithoutRedirect()` places exactly as `place()` does and hands back a
`Tnt\Ecommerce\Order\Placement` instead of redirecting:

```php
$placement = $cart->placeWithoutRedirect($draft, $customer);

$db->commit();

$placement->order; // the placed order — the same row
$placement->outcome; // what pay() answered: PaymentRedirect, PaymentSettled or PaymentRefused
$url = $placement->redirectUrl(); // the provider's checkout, or null

if ($url !== null) {
    Response::redirect($url, 302);
}
```

`place()` is that call plus the redirect through `RedirectorInterface`. It
lives on `Cart`, not on `CartInterface`.

### Re-placement

Placing an order that is already placed (not canceled) but **not paid** — nothing captured
on any attempt, or every captured cent returned — is legal and re-freezes the
same order: its old lines
are deleted, the cart's current lines copied fresh, the money re-frozen, the
reference kept, and `Created` re-fired, its `isRePlaced()` answering
true. This is the asynchronous-gateway
shape: place → payment fails → the basket is still there → the customer edits
it and accepts again, and no sibling order is ever born.

The order can say itself whether this is legal:

```php
$order->isRePlaceable(); // placed, not canceled, and nobody has paid for it
$order->isPaidFor(); // the money test alone: a capture kept, €0 included
```

That is the rule a "try again" button re-derived in every project — state
placed, not canceled, **and** (no capture in the ledger, **or** money captured and all of it
returned) — spelled once, on the order and read from the
[ledger](payment.md#the-ledger), not from `payment_status`. A €0 capture
counts: a free order is paid. The money half is `isPaidFor()`, which the
ledger's [status rule](payment.md#deriving-the-status) reads too.
`place()`'s own guard reads through it, so the button and the guard cannot
drift. A draft answers `false`: it is _placeable_ but not _RE-placeable_ —
it has no placement to repeat. A canceled order answers `false` too: the
shop ended it.

Two consequences:

- **`Created` listeners must be idempotent per order.** A confirmation mail
  keyed on "Created fired" would go out twice for a re-placed order; key on
  the order id, or send from `Paid`.
- **A paid order refuses loudly.** `place()` throws
  `Tnt\Ecommerce\AlreadyPaid` — re-freezing would rewrite what the money
  already arrived for. A **partially** refunded order refuses for the same
  reason: most of the money is still here, so it is still an order somebody
  paid for. A paid order is not re-placed; the shop
  [edits](#editing-a-placed-order) it instead.
- **A fully refunded order does not refuse.** All of the money went back, so
  nobody has paid for it any more and asking again is exactly what
  re-placement is for. Its earlier attempts keep their entries — money on
  any attempt counts toward the figures — but the status follows the new
  attempt: `pending` until it pays, then `paid` once net covers the total.
  See [deriving the status](payment.md#deriving-the-status). This matters most where it is least visible: a gateway
  that maps _any_ refund to `refunded` would otherwise end an order's life
  over a goodwill gesture. See
  [the two kinds of refund](payment.md#the-two-kinds-of-refund).
- **A voucher's take does not refuse while the payment is under way.**
  `isRePlaceable()` and `isPaidFor()` leave it out then. Re-placing abandons
  that payment first, which gives the voucher back, then freezes the order
  again and takes from the basket's voucher anew; the cart shows that take
  as the voucher's own until then. An order a voucher paid alone
  (`isPaidByVoucher()`) refuses, a supplement under way or not. See
  [Vouchers](payment.md#vouchers).
- **An edited order is not re-placed from its basket.** An
  [edit](#editing-a-placed-order) releases the customer's basket, so a
  checkout starts from a fresh cart. See
  [the customer's basket](#the-customers-basket).

## The two records of the customer

Not redundant, and the difference matters:

|                                    | Reads                                                      | Use for                          |
| ---------------------------------- | ---------------------------------------------------------- | -------------------------------- |
| `$order->getCustomer()`            | the live `ecommerce_customer` row, or **null for a guest** | "whose account is this order on" |
| `$order->getCustomerId()`          | the `customer` column, without loading the row             | an ownership check, no query     |
| `$order->getBillingAddress()` etc. | the order's own frozen columns                             | anything printed                 |

`ecommerce_order.customer` is nullable: a guest order has **no** customer row
at all, and everything an invoice prints was frozen onto the order itself. The
row is what it is for — account continuity. See
[Customer](customer.md#a-guest-is-a-null-customer).

`freezeCustomer()` copies the first name, last name, email, company, VAT number
and **both addresses** onto the order's own columns. Each frozen address is five
columns — street, number, postal code, city, country — and carries no name of
its own: the _who_ is the identity pair above, frozen once.
`getBillingAddress()` and `getShippingAddress()` hand back a `FrozenAddress`
built from those columns — never the live `Address` row.

So this is safe, and is the point of the whole arrangement:

```php
foreach ($customer->getAddresses() as $address) {
    $address->street = 'Elsewhere';
    $address->save();
}

Order::load($id)->getBillingAddress()->getStreet(); // unchanged
```

A customer with no address of a kind freezes an **empty** snapshot — every
field `''` — rather than borrowing the other kind. Nothing is substituted for a
missing address; see [Addresses](addresses.md#nothing-is-substituted-for-a-missing-address).

## The frozen fulfillment attributes

The same reasoning, applied to the answers a fulfillment method collected — a
delivery date, a timeslot, a pickup point. They live on the cart row while the
cart is being filled ([Cart](cart.md#fulfillment-attributes-live-on-the-cart)),
and the cart dies long before whoever fulfills the order goes looking for
them. So placing freezes the method's **required** attributes onto the order's
own `fulfillment_attributes` column, as a JSON object:

```json
{ "date": "2026-08-28", "timeslot": 4 }
```

Read them back off the order, never through the method:

```php
$order->getFulfillmentAttribute('date'); // '2026-08-28'
$order->getFulfillmentAttribute('absent'); // null
$order->getFulfillmentAttributes(); // ['date' => ..., 'timeslot' => ...]
```

Only the _required_ attributes are frozen — they are the answers the method
declared it cannot be fulfilled without. An optional attribute a shop wants on
the order is a required one it has mislabelled. The column stays `NULL` when no
method was chosen or the method requires nothing, and an order from before the
column existed reads back empty.

Two things worth knowing:

- **A missing required attribute stops the checkout.** Freezing reads through
  `getAttribute()`, which throws `MissingAttribute` for a required attribute
  nobody set — an order frozen without the answer its method requires is that
  absence made permanent. Ask `validateAttributes()` before checking out,
  exactly as before.
- **The JSON shape is queryable.** A shop counting pickups per `(date, slot)`
  can query the column directly; the key names are the method's own
  `requireAttributes()` names.

## Remark, telephone and channel

Three nullable columns most shops keep on an order, written by the project
(`$order->remark = …`) like the draft's identity columns:

| Column      | Type           | Reads                                                  |
| ----------- | -------------- | ------------------------------------------------------ |
| `remark`    | `text`         | `getRemark()`: the customer's remark                   |
| `telephone` | `varchar(255)` | `getTelephone()`: the number the order was placed with |
| `channel`   | `varchar(64)`  | `getChannel()`: where it came in, free text (`pos`, …) |

Each reads `''` while unset. The package writes none of them.

The revision adds only the columns the table lacks. A shop that already has
its own `remark` or `telephone` keeps it, data and all, as long as the type
matches. To move its own column onto one of these names, rename it in a
revision of its own that runs first (a pin before the package's version,
see oak's file-based revisions): the package then leaves it as it is.

## Fulfilled

`fulfilled_at` is when the order went out, in unix time; `getFulfilledAt()`
reads it, `null` while it has not.

```php
$order->markFulfilled(); // true: this call marked it, now
$order->markFulfilled(); // false: it already was
```

`Order::markFulfilled(?int $at = null): bool` sets it to `$at`, or `time()`:

- **Once.** One `UPDATE … SET fulfilled_at … WHERE id = ? AND fulfilled_at IS NULL`,
  never through `save()`. Of two requests marking the same order, one gets
  `true`; marking again keeps the first time. Do not `save()` a copy of the
  order loaded before the mark: it would put `NULL` back.
- **Only a placed order.** A draft or a canceled order answers `false` and
  writes nothing. An empty state reads as a draft, so it is refused too.
- **No undo, no event.** Nothing clears it, and nothing is dispatched: the
  caller that got `true` does what follows.

## Payment status

```php
use Tnt\Ecommerce\Payment\PaymentStatus;

$order->getPaymentStatus(); // PaymentStatus::Pending | Paid | Failed | ...
```

The seven words are `pending`, `paid`, `failed`, `canceled`, `expired`,
`partially_refunded` and `refunded`. Derived from the payment ledger and
written only by `PaymentLedger` — there is no setter. An order from before the
lifecycle existed — or one carrying a word this package does not know — reads
as `Pending`, the one status that claims nothing. This is the payment's state,
not a fulfillment status. See [Payment](payment.md#deriving-the-status).

## Money received

The order's money figures answer from its [ledger](payment.md#the-ledger)
entries, across every payment attempt, in cents:

```php
$order->getPaid(); // Σ captured
$order->getReturned(); // Σ refunded − Σ refund_reversed + Σ chargeback − Σ chargeback_reversed
$order->getCredited(); // Σ credited: given back other than by a refund
$order->getNet(); // paid − returned − credited
$order->getBalance(); // total − net, stored: > 0 owed, < 0 to give back
$order->getOutstanding(); // max(0, balance)
$order->getPaymentPosition(); // canceled, or status + balance, for staff
$order->getBalanceDue(); // balance while the position is Balance due, else 0
$order->getToGiveBack(); // −balance while To give back or canceled, else 0
$order->getPaymentEntries(); // the history itself, oldest first
$order->getFirstCapture(); // the oldest captured entry, or null
$order->getPaidAt(); // its created timestamp, or null
$order->hasLiveAttempt(); // a current attempt, still pending
$order->hasPaymentUnderWay(); // a current attempt that can still pay, a supplement too
$order->getPaymentMethod(); // how the latest capture was paid; 'free' for €0
$order->getPaymentCardLabel(); // the card's brand, when there is one
```

`getTotal()` is what the order costs, frozen at placement; these are what
actually happened to the money. The balance is the one a list filters on, so
it is stored; see [Payment](payment.md#the-balance). The payment position
puts the status and the balance in one word for staff; see
[Payment](payment.md#where-the-money-stands). `getBalanceDue()` and
`getToGiveBack()` are its amounts, positive cents read through it, so a
figure never disagrees with the label; a canceled order's money counts as to
give back.

The order reads its entries once and remembers them, so these figures cost
one query together. `forgetPaymentEntries()` drops the memo; `PaymentLedger`
calls it at every entry point. The memo is the instance's own: a second
instance of the same row in one request does not see the first one's
writes.

## The order reference

`Order.order_id` is the reference a customer quotes, on every mail, document
and payment. By default it is the row id, a dash, then ten characters:

```
12-K4M7QX9RTB
```

Find one with `OrderRepository::byOrderId()`. The row id keeps it unique without
a lookup; the random part is drawn with `random_int()` so a shop's orders cannot
be walked one after another.

### Yearly numbers

`YearlyOrderReference` numbers orders per year: the year's last two digits,
then a five-digit counter that starts at 1 every January. Opt in under
`ecommerce.order_reference` ([installation](installation.md#configuration)):

```
2600001, 2600002, …   in 2026
2700001, 2700002, …   in 2027
```

- **The year is the placement's**, in the shop's timezone
  (`ecommerce.timezone`, else PHP's default — see
  [installation](installation.md#configuration)), not `Order.created`: a
  draft started on 31 December and placed on 1 January is a `27` order, and
  so is one placed at 23:30 UTC on 31 December by a shop in Brussels.
- **One statement claims a number.** The counter lives in
  `ecommerce_order_sequence`, one row per year; an upsert with
  `LAST_INSERT_ID(expr)` increments it and hands the value back to that
  connection only, so two checkouts at the same moment never share a number.
- **Gaps happen, repeats do not.** A placement that fails after its number was
  claimed leaves that number unused. An order number is not an invoice number;
  a shop whose invoices must run without gaps numbers those separately.
- **Past 99999 the counter widens** — `26100000` — rather than stop a
  checkout.

### A shop's own numbering

Any other scheme is a class implementing `OrderReferenceInterface`, named under
the same key:

```php
final class BranchOrderNumber implements OrderReferenceInterface
{
    public function reference(Order $order): string
    {
        // The order has its id: the row is already written.
        return 'GENT-' . $order->id;
    }
}
```

`place()` asks the reference **once per order**, at the first placement and
after the first save, so the order has its id; a re-placed order keeps what it
answered. What it answers must be unique — nothing else checks.

A sequential reference is guessable, so a URL must not name the order by it —
that is what [the uuid](#the-uuid) is for. A link already sent out with the
old reference keeps working for as long as the page still looks it up with
`byOrderId()`; a page that moves to `byUuid()` should accept both for a while.

> ### It is a reference, not a credential
>
> Knowing an order reference must **not** be enough to see the order. It is
> unguessable to stop enumeration, not to stand in for signing in. A page that
> shows an order still has to establish who is asking, exactly as it would if
> the reference were `1`, `2`, `3` — otherwise every email quoting it becomes a
> key to the order it names.
>
> For a "track your order" link with nothing behind it, add a separate secret
> token. That is yours to add.

The alphabet leaves out `I`, `L`, `O` and `U`: a reference gets read down a
telephone and copied off a printed invoice, so a `0` that might be an `O` costs
somebody a support call, and dropping `U` keeps a random string from
occasionally spelling something a customer would rather not read out.

## Order lines

`Order::add()` writes an `OrderItem` per cart line, and `Order::copyLines()`
calls it for each line of the cart:

```php
$item->quantity = $cartItem->getQuantity();
$item->price = $cartItem->getPrice(); // the LINE total, in cents
$item->item_id = (int) $buyable->getId();
$item->item_class = get_class($buyable);
$item->options = LineOptions::canonical($cartItem->getOptions()); // or NULL
$item->title = $buyable->getTitle(); // cut to 255 characters
```

and `copyLines()` writes the line's `reduction`: its share of the order's
reduction, in cents, from the same split the cart taxed the line with
([the coupon reduces what is taxed](tax.md#the-coupon-reduces-what-is-taxed)).
A line that takes no discount has a share of `0`, and so does every line of
an order without a coupon. The shares add up to `reduction` less
`fulfillment_reduction`, to the cent.

`price` is the line total — quantity times unit price — not the unit price.
`options` is the order's **own copy** of the line's selection, in the same
canonical form the cart line was keyed on; `NULL` when the line had none. Same
reasoning as `freezeCustomer()`: the cart row dies with the checkout, and only
the order's own copy can say what was ordered next year.

Read a line back through the contract — no downcast to the concrete model:

```php
foreach ($order->getItems() as $line) {
    $line->getQuantity(); // int
    $line->getPrice(); // the frozen line total, in cents
    $line->getOptions(); // the frozen selection, or [] — incl. pre-options lines
    $line->getTitle(); // the frozen title, or null before it was frozen
    $line->getReduction(); // the frozen share of the reduction, or null before
    $line->getParent(); // the line this one hangs off, or null
    $line->getBuyable(); // the LIVE model — see below
}
```

`getParent()` is the cart's parent/child link, frozen along with everything
else — a deposit under its crate, a returnable container under what it
contains. See [lines that hang off other
lines](cart.md#lines-that-hang-off-other-lines). `OrderItem::getParentId()`
reads the `parent` column without loading the row.

It is written in a **second pass**, after every line has a row: the cart hands
its lines over in whatever order it holds them, and nothing says a parent
comes first. `Order::add()` therefore answers with the line it wrote, and
`copyLines()` walks the list again to join them up. A link whose parent is not
among the lines it was handed is dropped rather than half-written.

### Lines placed before the figures were frozen

An order placed before its revisions has `NULL` for each line's share and
title, and for its delivery rate and `discount_percentage`, until a console
command fills them in:

```sh
php oak migration migrate
php oak ecommerce:fill-order-line-figures
# Froze the figures of 3120 lines on 1284 orders, and the delivery rate of 1284 orders.
```

It splits the order's reduction less `fulfillment_reduction` over its lines,
in the order they were written, weighted by what each takes **today**
(`Reach::takesDiscount()` for the order's coupon; a line whose product is
gone takes a share), takes the titles from the products as they are now (a
gone product leaves the title `NULL`), and gives every placed order the
delivery rate configured now. It does not fill `discount_percentage`: an
older order reads as placed with no percentage. An order whose reduction its
lines cannot take today — every line opted out since, say — is skipped and
named, its lines left `NULL`. It reaches only rows still `NULL`, so it is
safe to run again.

### What a line does _not_ freeze

The money, the options and the title are frozen. The description and
everything else are read back **live**, and so is the title through the
buyable:

```php
public function getBuyable(): BuyableInterface
{
    return $this->buyable ??= $this->item_class::load($this->item_id);
}
```

Two consequences that surprise people, and neither is guarded against:

- **Renaming a product rewrites old invoices** that print the buyable's
  title. Print `getTitle()` to show the name the line was sold under.
- **Deleting a product breaks its orders.** `load()` on a missing row throws, so
  the line cannot be rendered at all — and neither can the order it is on.

A shop that needs invoices to stay put should soft-delete rather than delete,
and should think twice before letting editors rename sold products. The
selection itself is safe — it is frozen on the line's own `options` column —
but a shop still pricing options through a configuration model (see
[Options](options.md#the-configuration-model-workaround-is-obsolete--mostly))
has the buyable-load consequences above on that model too.

## Editing a placed order

The shop can add lines to a placed order and set a line's quantity, then
count its money again as placing counted it. Taking a line off is not
covered yet. Run the whole edit inside [`OrderLock::run()`](#locking-an-order):

```php
$lock->run($order, function (Order $order) use ($ledger, $product): void {
    $basket = \Tnt\Ecommerce\Cart\Cart::inMemory();
    $basket->add($product, 2);
    $order->addLines($basket->items());

    foreach ($order->getItems() as $line) {
        if ($line->id === $lineId) {
            $line->setQuantity(3);
        }
    }

    $ledger->retotal($order);
});
```

- **`Order::addLines($cartItems)`** copies cart lines onto the order as
  placing does ([Order lines](#order-lines)), parent links included, and
  works out each new line's share (below).
- **`OrderItem::setQuantity($quantity)`** scales the line's frozen total with
  the quantity, rounded half away from zero. A quantity below 1 throws
  `InvalidArgumentException`.
- **`PaymentLedger::retotal($order)`** counts the money again from the lines:
  the subtotal, the reduction (the lines' shares plus
  `fulfillment_reduction`), the tax at each line's frozen rate and at the
  frozen [delivery rate](tax.md#delivery), and the total under the order's
  own [price convention](#the-price-convention-travels-with-the-order); then
  the balance. One `UPDATE … SET subtotal, reduction, tax, total, balance, updated`
  writes them, while the row is placed. Delivery stays as it was frozen: its
  cost and its share of the reduction. An order retotaled without an edit
  keeps every figure placing wrote.

Each line's share of the reduction follows the coupon the order was placed
with, as it froze it:

| Placed with                                       | `setQuantity()`             | `addLines()`                                          |
| ------------------------------------------------- | --------------------------- | ----------------------------------------------------- |
| The shipped percentage coupon                     | the share scales            | the percentage of its price, if it takes the discount |
| A fixed coupon, a shop's own coupon, or no coupon | kept, held to the new price | 0                                                     |

A new line takes the discount as `Reach::takesDiscount()` answers for the
order's coupon.

An order placed before `discount_percentage` was frozen reads as placed
without a percentage.

`retotal()` moves no status and writes no ledger entry. It releases the
[customer's basket](#the-customers-basket), then dispatches
`BalanceChanged` when the balance moved, then `Edited`, with the total
before and after, on every retotal it does not refuse; inside the lock they
go out after the commit. See [Events](events.md).

### A paid order

A paid order may be edited. It stays paid, and its
[balance](payment.md#the-balance) says the difference: above zero is
[balance due](payment.md#where-the-money-stands), below zero is to give
back. Charge a balance due with a
[supplement](payment.md#paying-the-balance-due), or record money received.
Give money back with a refund, a new voucher
([`creditAsCoupon()`](payment.md#as-a-voucher)) or another
[credit](payment.md#credits). The coupon was redeemed on `Paid`, for the
reduction the order took then; an edit does not redeem it again.

### When an edit is refused

`$order->isEditable()` says whether the shop may edit; `editRefusal()` says
why not, as the exception the edit throws. `addLines()`, `setQuantity()` and
`retotal()` refuse the same orders:

| Order                                                                          | Throws            |
| ------------------------------------------------------------------------------ | ----------------- |
| A draft: its lines come from the cart when it is placed                        | `NotPlaced`       |
| A canceled order: it keeps what was ordered                                    | `AlreadyCanceled` |
| A payment under way (`hasPaymentUnderWay()`), a supplement on a paid order too | `PaymentUnderWay` |

A payment under way is for the old total: the customer could still pay it.
[Abandon it](payment.md#abandoning-an-attempt) first.

`retotal()` alone refuses an order placed before its
[figures were frozen](#lines-placed-before-the-figures-were-frozen) where
it needs them: a line without a share when the lines took part of the
reduction, or no delivery rate when delivery less its share costs anything.
It throws `NotRetotalable`, naming `ecommerce:fill-order-line-figures`. Where
those figures are 0 the order is retotaled exactly.

A line placed before 3.14.0 has no `vat_percentage` either, read the same as
an untaxed line's, and the fill command does not fill it. `retotal()`
refuses with `NotRetotalable` when such a line's `item_class` is a
`TaxableInterface`, or is gone and the order took tax: its tax cannot be
counted again. Inside the lock the lines changed before a refusal roll back
with it.

### The customer's basket

An edit releases the customer's basket. `retotal()` soft-deletes every
living cart whose [cart→order link](cart.md#the-cart-order-link) points at
the order, as [Paid](payment.md#paid-releases-the-cart) does: `deleted` is
set and the link stays, as provenance. It happens in the same call, so
inside the lock the edit and the release commit or roll back together.

A soft-deleted cart is absent to the storages. The customer's next visit
starts a fresh, empty cart, linked to nothing. A checkout from it — a retry
after a failed payment — places a new order; it cannot
[re-place](#re-placement) the edited order over the edit. The edited order
stays as the shop left it, unpaid: cancel it, or send a pay link.

- **The customer finds an empty basket.** The old lines live on in the
  order, not in a cart.
- **A refused retotal releases nothing.** Nor does a rolled-back one.
- **Paying the edited order later releases nothing more.** Paid finds the
  basket already released, so its release is a no-op.
- **Only `ecommerce_cart` is reached.** The session and cookie storages keep
  their carts there; a shop's own `CartStorageInterface` that keeps them
  elsewhere releases its basket itself.
- **Re-place through the link.** The basket protects the edit only when the
  checkout finds the order to re-place through it (`getOrderId()`, as
  [re-placement](#re-placement) describes). A project that calls
  `place($order)` with an order it holds some other way — a return URL, the
  session — still re-freezes it over the edit.

## The price convention travels with the order

```php
$order->prices; // 'inclusive' | 'exclusive'
$order->getPriceConvention(); // PriceConvention
```

Frozen because "was this total gross or net" is not recoverable from the numbers
alone. A shop that switches convention next year must still be able to reprint
this invoice as it was charged.

## The uuid

`Order.uuid` is a version 4 UUID, `3f2b8c1e-…`, given to every row on its first
save — a draft too — and never changed. It is the key a URL names an order by,
so the URL cannot be guessed whatever the reference looks like:

```php
OrderRepository::create()->byUuid($uuid)->firstOrNull();
```

Like the reference, finding an order by its uuid is **not** permission to show
it: a link in a mail is forwarded, a tab is left open on a shared screen. The
page still establishes who is asking.

The column is nullable — a row written with raw SQL still inserts — and
unique. Its revision adds it **empty**: orders saved after the migration get a
uuid, older ones do not until a console command gives them one:

```sh
php oak migration migrate
php oak ecommerce:fill-order-uuids   # Gave 1284 orders a uuid.
```

Run it once after migrating, before a page looks an older order up with
`byUuid()`. It uses the same generator a new order does — not `UUID()`, which
is a version 1: the time and the server's MAC address — skips any order that
already has one, and is safe to run again.

## Finding orders

```php
OrderRepository::create()->placed()->all(); // never drafts
OrderRepository::create()->byOrderId('12-K4M7QX9RTB')->firstOrNull();
OrderRepository::create()->byUuid($uuid)->firstOrNull(); // what a URL names
OrderRepository::create()->byPaymentId($mollieId)->firstOrNull(); // current attempt only
OrderRepository::create()->forCustomer($customer)->all();
OrderRepository::create()->forUser($userId)->placed()->all(); // order history
OrderRepository::create()->withPaymentStatus(PaymentStatus::Paid)->all();
OrderRepository::create()->placed()->owing()->all(); // balance > 0
OrderRepository::create()->placed()->toGiveBack()->all(); // balance < 0
OrderRepository::create()
    ->toGiveBack()
    ->withPaymentPosition(PaymentPosition::Canceled)
    ->all(); // canceled, money kept
OrderRepository::create()
    ->placed()
    ->withPaymentPosition(PaymentPosition::Open, PaymentPosition::BalanceDue)
    ->all(); // still to pay
OrderRepository::create()->drafts()->updatedBefore($cutoff)->all(); // the reaper's
```

`forUser()` is an account's order history in **one query** — an inner join
through the account's single customer row (`UNIQUE` on
`ecommerce_customer.user`, so the join cannot fan out) — and it composes with
the other scopes: `forUser($id)->placed()` is what a customer-facing history
page wants. See [Customer](customer.md#one-row-per-account).

`placed()` is spelled `state NOT IN ('', 'draft')` rather than
`= 'placed'` on purpose, so an order in a state word of the project's own
stays in every list. Canceled orders stay in too: a list that should leave
them out names the positions it shows (`withPaymentPosition()` without
`Canceled`). For a query of the shop's own, `OrderState::placedSqlTest()`
and `PaymentPosition::sqlTest($positions)` give the same tests as
`[sql, ...params]`, each with an optional table name or alias.

`owing()` and `toGiveBack()` read the balance alone. A canceled order never
owes, so it is never in `owing()`; one still holding money is in
`toGiveBack()`, since canceling and giving the money back are two calls and a
gateway's refund lands only once it is final. Narrow with
`withPaymentPosition(Canceled)` for those alone, or `ToGiveBack` for live paid
orders alone.

`withPaymentStatus()` takes the enum — the only thing the package ever writes
to the column — and still accepts a plain string for callers that predate it.
One subtlety: a legacy order _reads_ as pending through `getPaymentStatus()`,
but its column holds `''`, so filtering on `PaymentStatus::Pending` will not
find it — the query runs against what the column holds; only the reader
interprets.

### Filtering by payment position

`withPaymentPosition()` takes one or more
[payment positions](payment.md#where-the-money-stands) and matches an order
in any of them, as `getPaymentPosition()` reads it:

```php
use Tnt\Ecommerce\Payment\PaymentPosition;

$repository->withPaymentPosition(PaymentPosition::ToGiveBack);
$repository->withPaymentPosition(
    PaymentPosition::Open,
    PaymentPosition::BalanceDue
);
```

The positions are one bracketed `OR` group, so it composes with the other
scopes. A canceled order is in `Canceled` and in no other position, so
`withPaymentPosition(Open, BalanceDue)` never lists one. An unknown status
counts as Open, as the order reads it. `owing()` and `toGiveBack()` stay the raw balance filters, for
every status.

Only the paid positions (Paid, Balance due, To give back) compare the
balance, which is indexed. `payment_status` has no index of its own, so a
group that names Open, Refunded, Partially refunded or Not paid reads every
placed order. That is fine for a shop's order count; a shop with far more
orders adds an index on `payment_status` in a revision of its own.

## Figures over a period

`Tnt\Ecommerce\Order\OrderStats` counts and adds up placed orders over a
`dry\util\Period` (dry 4.15.2), by when they were placed — what a ranged
dashboard widget shows:

```php
use Tnt\Ecommerce\Order\OrderStats;

$stats = new OrderStats(fn() => ['`payment_status` != ?', 'failed']);

$now = $stats->figures($period); // OrderFigures
$then = $stats->figures($period, comparison: true); // the same days a year back

$now->totals(); // ['orders' => …, 'paid' => …, 'revenue' => …, 'paid_revenue' => …]
$now->paidRevenue; // cents per bucket of the period, for a chart
```

- **One query per period.** `INTERVAL(created, …)` sorts each order into its
  bucket in the pass that sums it, along the `(state, created)` index; the
  totals are the buckets added up, so cards and charts cost the same two
  queries.
- **Paid is `PaymentStatus::Paid` alone.** A refunded order gave its money
  back, and a partly refunded one is no longer worth its `total`.
- **Placed** is `state NOT IN ('', 'draft', 'canceled')`: a state word of
  the project's own counts. A canceled order is not counted: it is worth
  nothing to the shop.
- **The scope is the shop's own.** Whatever else leaves an order out —
  failed payments, test orders — is a WHERE clause and its parameters,
  `[sql, ...parameters]`, ANDed onto the query —
  `PaymentPosition::sqlTest([PaymentPosition::Paid])` is one. It only
  narrows: canceled orders cannot be counted back in.

## A project's own models

A project that adds columns to `ecommerce_order`, `ecommerce_order_item`,
`ecommerce_customer` or `ecommerce_address` extends the package's model.
Name the subclass in `config/ecommerce.php` and the package uses it:

```php
'models' => [
    'order' => \app\model\Order::class,
    'order_item' => \app\model\OrderItem::class,
    'customer' => \app\model\Customer::class,
    'address' => \app\model\Address::class,
],
```

Each key is optional. With a class set, every order, line, customer or
address the package builds or loads is that class: the cart's new order,
`Order::newDraft()`, `Customer::forUser()`, the repositories, the order a
webhook finds, the order `OrderLock` reads by id, the order an event
carries, and every relation (`$payment->order`, `$order->customer`,
`$order->items`, `$line->parent`, `$customer->addresses`).

The class has to extend the package's model, be buildable, and keep its
`TABLE`, `CONNECTION` and `DATABASE`. Anything else throws
`Tnt\Ecommerce\UnsupportedModel` when the provider registers, before
anything changed.

**Relations.** dry reads a model's relations off its static
`$special_fields`. The provider rewrites the package's arrays to name your
classes. A subclass that declares its own `$special_fields` gets the
package's relations merged in: its own keys win, a package class it names is
swapped for yours, and a relation a later release adds arrives without you
copying it.

```php
class Order extends \Tnt\Ecommerce\Model\Order
{
    public static $special_fields = [
        'is_test' => \dry\orm\special\Boolean::class,
    ];
}
// After register(): is_test, customer => \app\model\Customer, discount.
```

**Types.** The repositories are templated. A project's repository types its
results with `@extends OrderRepository<\app\model\Order>`; without the tag
they type as the package's model, as before. A repository that sets its own
`$model` keeps it.

**Where it stops.**

- The map is applied in `register()`. A model used before the provider
  registers sees only its own `$special_fields`.
- A subclass the map does not name is not merged: it keeps exactly the
  array it declares.
- `new Order()` and `Order::load()` in your own code still mean the
  package's class. Call your class, or `Models::order()`.

`Tnt\Ecommerce\Model\Models` answers what is configured: `order()`,
`orderItem()`, `customer()`, `address()`.

## Events

The order events, when each goes out and what a listener's throw does:
[Events](events.md).

`Created` fires before payment, so a listener on it must not assume the order
was paid for — send the confirmation mail from `Paid`. And because a
re-placed order announces itself again, a `Created` listener must be
idempotent per order id; `isRePlaced()` tells the two apart. Placing
dispatches no `BalanceChanged`: `Created` stands for the balance placing
wrote.

## Testing checkout without a database

Two protected seams exist for exactly this: `Cart::newOrder()` and
`Order::newOrderItem()`, which build the
[configured classes](#a-projects-own-models) — plus, for the payment half,
`Order::fetchPaymentEntries()` and `PaymentLedger::write()`, which the
package's `tests/Support/InMemoryPaymentLedger` keeps in memory. Override each with a subclass whose `save()` keeps to
memory and the whole of `checkout()` — the money freezing, the customer copy,
the lines, the events, the payment — runs for real with no connection anywhere
near it. The package's own `tests/Support/InMemoryLineOrder` is the worked
example.

## See also

- [Addresses](addresses.md) — the book, and what freezing copies
- [Customer](customer.md) — the account link, and a full worked checkout
- [Payment](payment.md) — the ledger, the gateway contract and the events
- [Events](events.md) — when the order events go out, and in what order
- [Tax](tax.md) — the convention an order records
