# Cart

```php
<?php

$cart = $app->get(CartInterface::class);

$cart->add($buyable, 2);
$cart->add($buyable, 1, ['cheese' => 'no goat']); // a second line — see below
$cart->remove($buyable); // removes every line of the buyable
$cart->clear();
$items = $cart->items();

$itemId = $items[0]->getId(); // the line's own id — what a basket form round-trips
$cart->updateQuantity($itemId, 3); // set the line to 3; zero or less removes it
$cart->removeItem($itemId); // remove exactly this line

$cart->setFulfillment($shipping);
$fulfillment = $cart->getFulfillment();
$fulfillmentCost = $cart->getFulfillmentCost();

$refused = $cart->applyCode($typed); // null, or why not — see docs/discounts.md
$cart->addDiscount($discountCode); // a code row already in hand
$discountCode = $cart->getDiscount();
$cart->removeDiscount();
$voucherCode = $cart->getVoucher(); // a voucher, in a slot of its own; or null
$cart->removeVoucher();

$subTotal = $cart->getSubTotal();
$total = $cart->getTotal();
$reduction = $cart->getReduction();
$tax = $cart->getTax();
$voucherPayment = $cart->getVoucherPayment(); // what the voucher pays of the total
$amountDue = $cart->getAmountDue(); // the total less that

$order = $cart->checkout($customer); // or checkout() — a guest, no customer row
$order = $cart->place($draft); // place an existing draft — see docs/orders.md
```

`add()` adds what you ask it to. **Stock does not veto it**, and `canAdd()` is how
you ask:

```php
if (!$cart->canAdd($buyable, 2)) {
    // out of stock, or not stocked at all — your call what happens next
}

$cart->add($buyable, 2); // adds either way
```

That split is deliberate. Whether a shop refuses a sale it cannot fill today,
takes it as a backorder, or oversells on purpose and reconciles later is trade
policy, and two shops selling the same thing answer it differently. This package
does not know which shop it is in, so it reports what the stock says and leaves
the decision where the knowledge to make it lives.

`Cart::getTax()` draws the same line, for the same reason.

## Applying a typed code

`applyCode($typed)` puts a typed code on the cart or answers a `RefusedCode`
saying why not — see [Discounts](discounts.md#applying-one).

A [voucher](discounts.md#vouchers)'s code goes to a slot of its own beside
the discount, from `applyCode()` and `addDiscount()` alike. It takes nothing
off: `getTotal()` and `getTax()` stay as they are, `getVoucherPayment()`
says what it pays at placing, its balance up to the total, and
`getAmountDue()` the total less that. Back from the gateway, before
re-placing, they read as before placing.

## What a coupon takes off

`getReduction()` is what the coupon in force takes off, **clamped to what it
may reach**: the lines whose buyable takes a discount, plus delivery for a
coupon that reaches it (the shipped fixed coupon does). Every coupon is held
to that, a shop's own included, and `getTax()` spreads the clamped figure over
the same lines and delivery. `place()` freezes delivery's share as
`ecommerce_order.fulfillment_reduction`. See
[Discounts](discounts.md#what-a-coupon-reaches).

## Lines merge on buyable _and_ options

A line is `(buyable, options)`. Adding the same buyable with the same options
merges into the existing line; a different selection is a different line; no
options merges with the no-options line exactly as before options existed.
Options are compared canonically, so the order the choices were assembled in
does not matter. See [Options](options.md) for the whole design.

Because one buyable can now sit on several lines, three operations name their
target differently:

| Call                          | Names           | Does                                                           |
| ----------------------------- | --------------- | -------------------------------------------------------------- |
| `remove($buyable)`            | the buyable     | removes **every** line of it — a buyable cannot name a variant |
| `updateQuantity($itemId, $n)` | one line, by id | sets it to `$n`; `$n <= 0` removes it                          |
| `removeItem($itemId)`         | one line, by id | removes exactly that line                                      |

The id is `CartItemInterface::getId()` — an opaque storage-issued token (the
row id, for the session-backed storage). Both by-id calls **no-op on an
unknown id**: a stale basket form is ordinary, not an error.

`canAdd()` checks stock against the buyable's total across all of its
option-variants — stock counts tapas, not selections of tapas.

## Lines that hang off other lines

Some lines only exist because another line does: a deposit on a crate, a
returnable container on what it contains, a mandatory accessory. A line can
name the line it belongs to:

```php
$cart->add($crate);
[$crateLine] = $cart->items();

$cart->add($deposit, 1, [], $crateLine);

$cart->childrenOf($crateLine); // [the deposit line]
$depositLine->getParent(); // $crateLine
```

Three rules follow from making this a field of the line rather than something
a basket re-derives on every render:

- **The parent is part of the merge key.** A line is
  `(buyable, options, parent)`. The same deposit under two different crates is
  two lines — merging them would leave one deposit paying for two crates — and
  a loose deposit never merges into a parented one.
- **Removing a line removes what hangs off it.** A deposit whose crate has
  left the basket is not a thing the shop sells. This holds for
  `removeItem()`, for `updateQuantity($id, 0)` and for `remove($buyable)`.
  The self foreign key in the schema is `ON DELETE SET NULL` and does _not_
  do this — InnoDB does not run cascades on a self-referencing key, so the
  storage does it, and the constraint only stops a line pointing at a row that
  is gone.
- **Stock still counts the buyable.** `canAdd()` and `quantityOf()` sum every
  line holding a buyable, parented or not. The parent is part of the _line's_
  identity, not the buyable's.

The link survives the freeze at checkout: order lines carry it too, and
`OrderItemInterface::getParent()` reads it back. A host that had to rebuild
this from line options after placement — from a `Created` listener, comparing
canonical JSON in nested loops — does not need to.

Quantities are **not** linked. Two crates do not silently become two deposits;
what a child's quantity should be when its parent changes is the shop's rule,
not the package's.

## Where the cart lives

The cart's contents are behind `CartStorageInterface`, and the provider binds
one of two row-backed storages — both keep the cart in `ecommerce_cart` and
its lines in `ecommerce_cart_item`; they differ only in how the visitor's row
is found again:

|                                | Row found by                            | Survives                                           |
| ------------------------------ | --------------------------------------- | -------------------------------------------------- |
| `SessionCartStorage` (default) | its id, kept in the session             | the session                                        |
| `CookieCartStorage`            | its `token`, kept in a dedicated cookie | `ecommerce.cart_lifetime` days past the last visit |

Both read their key through `static::` — `SessionCartStorage::SESSION_KEY`
(`cart`) and `CookieCartStorage::COOKIE_NAME` (`ecommerce_cart`) — so a second
cart beside the visitor's, a till's basket, is a subclass that names its own:

```php
final class TillCartStorage extends SessionCartStorage
{
    public const SESSION_KEY = 'till_cart';
}
```

### The cookie cart

Set a lifetime and the cookie cart is bound instead:

```php
// config/ecommerce.php
'cart_lifetime' => 30,   // days, int — unset keeps the session cart
```

The cookie holds the cart row's **token** — `bin2hex(random_bytes(16))`,
minted at row creation — and never the row id, which is guessable and would
let a visitor walk other people's baskets by counting. Anything in the cookie
that does not look like a token is ignored, and a token pointing at a missing
**or soft-deleted** cart reads as no cart at all: the visitor starts fresh,
which is the honest answer for a reaped or spent basket.

The expiry **slides**: every request that finds the cart writes the cookie
again, a full lifetime from that moment. The lifetime therefore measures
inactivity — a basket in daily use never expires; one left alone for
`cart_lifetime` days does.

The same lifetime is what the [draft reaper](orders.md#the-reaper) measures
abandonment against — one knob, two consumers, and the same reading twice:
days since anybody last touched the thing.

## A cart in memory

`Cart::inMemory()` (`Tnt\Ecommerce\Cart\Cart`) gives a cart of its own for a
preview or a quote: the container's cart, so a shop's own cart class, with an
`InMemoryCartStorage` for its lines. Nothing it holds reaches the session or
the database, and each call is a new, empty cart.

```php
$preview = Cart::inMemory();
$preview->add($product, 3);
$preview->getTotal(); // cents, as the visitor's cart would add it up
```

> [!warning] It shares the app's shop
> Its fulfillment methods are the shop's, and the shop keeps the attributes
> they collect on the **visitor's** cart (see
> [below](#fulfillment-attributes-live-on-the-cart)). An attribute a method
> sets through an in-memory cart lands on the visitor's basket, and one it
> reads comes from there, session and all.

> [!warning] Bind the cart as a class
> `inMemory()` hands the container an `InMemoryCartStorage` for the cart's
> storage. A `CartInterface` bound to a factory closure ignores that, so the
> cart comes back on the visitor's storage. Bind it as a class name, as the
> package does.

## The cart→order link

`ecommerce_cart.order` is a nullable foreign key to the order the cart is (or
became). The package writes it at [placement](orders.md#the-place-step); a
project MAY write it earlier — at draft creation, through
`CartStorageInterface::setOrderId()` — and the placement write is then just
the same value again. It is what the `Paid` reaction follows back to
[soft-delete the cart](#the-carts-afterlife), and it is provenance: a
soft-deleted cart keeps its order link forever. An
[edit](orders.md#the-customers-basket) releases the order's living carts the
same way: `retotal()` soft-deletes them, links kept, and the next visit starts
a fresh cart.

The key is `ON DELETE SET NULL`: reaping a draft order must not take a living
basket with it.

Two requests placing one cart at once — a double tap on pay — would each link
their own order. `claimOrderId()` links one only if the cart still points
where the caller read it, and answers where it points now, so the loser can
show the winner's order:

```php
$expected = $storage->getOrderId();
// ... make the draft ...

if ($storage->claimOrderId((int) $draft->id, $expected) !== (int) $draft->id) {
    // another request linked its order first
}
```

The row storages compare and set in one `UPDATE`. A cart with no row, or one
already released, claims nothing and answers null. `place()` itself still
writes the link with `setOrderId()`.

## The cart's afterlife

`checkout()`/`place()` deliberately leave the cart standing. With an
asynchronous gateway the visitor may come back from a failed or canceled
payment, and their basket must still be there — deleting it at placement is
only correct while payment is synchronous.

The moment the basket is finally spent is **Paid**: the package's reaction
to it ([Events](events.md#in-what-order)) follows the order link and writes `ecommerce_cart.deleted = time()`. That is
a soft delete — the row stays, pointing at its order — and both storages
treat a soft-deleted cart as absent everywhere, so the next visit starts an
empty cart while the old row keeps its history. An
[edit](orders.md#the-customers-basket) of the order releases the basket the
same way, earlier; Paid then finds nothing left to release.

`clear()` keeps its old meaning: the **explicit** call hard-deletes the row
and its lines, exactly as before. The soft path belongs to the Paid reaction
and the edit. A synchronous shop that calls `$cart->clear()` after checkout keeps
working; with the Paid reaction it has merely become unnecessary.

## Fulfillment attributes live on the cart

The answers a fulfillment method collects — a delivery date, a timeslot —
used to sit in the session under one key. The default
`AttributeStorageInterface` binding is now `CartAttributeStorage`, which
keeps the whole bag as JSON on the visitor's cart row
(`ecommerce_cart.fulfillment_attributes`, canonical `LineOptions` encoding —
one JSON convention per package). The answers live exactly as long as the
basket they belong to: they survive the session with a cookie cart, and they
die with the cart instead of leaking into the next visitor's order.

Nothing about the freeze path changed: placing still reads the method's
required attributes through `getAttribute()` and copies them onto the order.
`SessionAttributeStorage` still exists for a shop that binds it back; like
`SessionCartStorage`, it reads its `SESSION_KEY` through `static::`.

## The storage contract

`CartStorageInterface` is the seam between the cart's arithmetic and wherever
the contents live. Besides the line operations above it carries:

```php
public function getOrderId(): ?int;                       // the cart→order link
public function setOrderId(?int $id): void;
public function claimOrderId(int $orderId, ?int $expected): ?int; // compare and set
public function getFulfillmentAttributes(): array;        // the whole bag
public function setFulfillmentAttributes(array $attributes): void;
public function childrenOf(CartItemInterface $parent): array; // the lines under one line
```

`add()` takes the parent as its fourth argument, and it is part of the merge
key a storage looks a line up by.

Writing either of the first two with no cart row yet **creates** one — the
same rule as `add()`. A shop with its own storage implementation adds these on
upgrade; see [What changed from 1.x](from-1x.md).

The voucher's slot is the optional `HoldsVoucherInterface` (`getVoucher()`,
`setVoucher()`). Every shipped storage implements it; a cart whose storage
does not throws a `LogicException` for a voucher's code.

`InMemoryCartStorage` implements the whole contract in an array, which is
what lets everything above run in a unit test with no session, cookie or
database anywhere near it.

### Upgrading: `claimOrderId()`

`CartStorageInterface::claimOrderId()` is new. A storage that extends
`SessionCartStorage`, `CookieCartStorage` or `DatabaseCartStorage` inherits
it; a storage written from scratch must add it, or it no longer satisfies the
interface:

```php
public function claimOrderId(int $orderId, ?int $expected): ?int
{
    // Set the cart's order to $orderId only if it is $expected (null: none),
    // atomically; return the order the cart points at now.
}
```
