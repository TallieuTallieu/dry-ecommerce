# Installation

Putting the package into a dry3 project, from `composer require` to a cart that
adds up. Written against a real integration (Delhaize Nederename, sc-11225), so
the order below is the order things actually have to happen in.

## Requirements

|              |                                                                                        |
| ------------ | -------------------------------------------------------------------------------------- |
| PHP          | `^8.4`                                                                                 |
| dry          | `^4.0`                                                                                 |
| oak          | `^4.2`                                                                                 |
| dry-dbi      | `^3.0`                                                                                 |
| dry-accounts | `^3 \|\| ^4 \|\| ^5` — **optional**: `suggest`, `conflict` below 3, `require-dev` here |

dry-accounts is a supported pairing, not a dependency. Exactly one class in
`src/` names it (`AccountsUserResolver`), only in a constructor type hint, which
PHP resolves lazily — so a shop with no accounts never loads that file and the
package installs and runs without it. See [Customer](customer.md).

## Getting the package

```sh
composer require tallieutallieu/dry-ecommerce
```

The repository is not on Packagist, so the project needs the VCS repository as
well:

```json
"repositories": [
  { "type": "vcs", "url": "git@github.com:TallieuTallieu/dry-ecommerce.git" }
]
```

### While 4.x is unreleased

The newest tag is `3.5.0`; the 4.x line lives on master and requires `dry ^4.0`.
Until it is tagged, a project resolves it from a sibling checkout instead:

```json
"repositories": [
  { "type": "path", "url": "../dry-ecommerce", "options": { "symlink": true } }
],
"require": { "tallieutallieu/dry-ecommerce": "@dev" }
```

Two things this breaks that are easy to miss:

- **Docker.** `../dry-ecommerce` is outside the project mount, so the container
  needs it mounted or the symlink in `vendor/` dangles:
    ```yaml
    volumes:
        - .:/var/www/html
        - ../dry-ecommerce:/var/www/dry-ecommerce
    ```
- **Deployment.** A path repository is a development arrangement. Nothing built
  this way is deployable — switch to the tagged release first.

## Registering the service provider

```php
$app->register([
    // ...
    \Tnt\Dbi\RepositoryProvider::class,
    \Tnt\Account\AccountServiceProvider::class,

    \Tnt\Ecommerce\EcommerceServiceProvider::class,
]);
```

**After** dry-accounts, if the shop uses it: `AccountsUserResolver` is
constructed with that package's `AuthenticationInterface`.

The provider binds the cart, the shop, the attribute and cart storages, the
payment gateway, the user resolver and the tax policy, and — in console context
only — registers its migrator, the `ecommerce:reap-drafts` command
([the reaper](orders.md#the-reaper)), and the one-off
`ecommerce:fill-order-uuids` ([the uuid](orders.md#the-uuid)),
`ecommerce:fill-order-balances` ([the balance](payment.md#the-balance)) and
`ecommerce:fill-order-line-figures`
([lines placed before the figures were frozen](orders.md#lines-placed-before-the-figures-were-frozen))
commands.

## Configuration

`config/ecommerce.php`. Every key has a default, and every default is the
reading that leaves a shop's totals where they are.

| Key                 | Default                             | What it decides                                                                                                                                                                                                |
| ------------------- | ----------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `payment`           | `NullPayment::class`                | The gateway. See the warning below.                                                                                                                                                                            |
| `user_resolver`     | `GuestUserResolver::class`          | Whether a checkout can link to an account.                                                                                                                                                                     |
| `prices`            | `inclusive`                         | Whether quoted prices already contain their tax.                                                                                                                                                               |
| `delivery_tax_rate` | `0`                                 | The rate charged on fulfillment cost.                                                                                                                                                                          |
| `cart_lifetime`     | unset                               | Days, `int`. Set and `> 0`: the cart lives in its own cookie for that long ([cookie cart](cart.md#the-cookie-cart)), and the draft reaper measures abandonment against it. Unset: the session cart, as always. |
| `order_reference`   | `RandomOrderReference::class`       | What `order_id` looks like. `YearlyOrderReference::class` for [yearly numbers](orders.md#yearly-numbers), or a shop's own class implementing `OrderReferenceInterface`.                                        |
| `timezone`          | PHP's `date_default_timezone_get()` | An IANA name such as `Europe/Brussels`: the timezone a shop-day is counted in — the year of a [yearly number](orders.md#yearly-numbers) and a coupon's [last day](discounts.md#the-shipped-coupon).            |
| `order_log`         | `false`                             | `true`: the package writes a line per order event in the [order log](order-log.md). Its table is created either way.                                                                                           |
| `models`            | unset                               | A project's own classes for `order`, `order_item`, `customer` and `address`: the package builds and loads them in place of its own. See [A project's own models](orders.md#a-projects-own-models).             |

```php
<?php

return [
    'payment' => \Tnt\Ecommerce\Payment\NullPayment::class,
    'user_resolver' => \Tnt\Ecommerce\Account\AccountsUserResolver::class,
    'prices' => 'inclusive',
    'delivery_tax_rate' => 0,
    'cart_lifetime' => 30,
    'order_reference' => \Tnt\Ecommerce\Order\YearlyOrderReference::class,
    'timezone' => 'Europe/Brussels',
    'order_log' => true,
    'models' => [
        'order' => \app\model\Order::class,
    ],
];
```

> **`NullPayment` gives everything away for free.** It marks an order paid
> without taking any money and it is the default, so a shop that never sets
> `payment` has a working checkout that charges nobody. Replace it before going
> live.

Anything unset, or set to a value the package does not recognise, falls back to
the default rather than erroring — a typo in a config file costs a wrong tax
figure, not a shop that will not boot. `models` is the exception: a bad value
throws `Tnt\Ecommerce\UnsupportedModel` while the provider registers. Loading
the wrong class without a word would be worse than not booting.

### The clock

Every timestamp the package writes comes from a [PSR-20](https://www.php-fig.org/psr/psr-20/)
clock, and one rule decides which: **bind `Psr\Clock\ClockInterface` in the
container, or call `Clock::set()` in a test — either reaches the services and
the models.**

The provider binds `ClockInterface` to `Tnt\Ecommerce\Clock\SystemClock`,
and the services the container builds take it in their constructor. The
models, which the container does not build, read the static
`Tnt\Ecommerce\Clock\Clock`, which also carries the configured `timezone`;
on boot the provider points it at the bound clock, so a shop that binds its
own (after the package's provider) gets it everywhere. A service built by
hand without a clock reads `Clock` too, at each call. A test stops time for
all of them:

```php
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Clock\FrozenClock;

Clock::set(new FrozenClock(new DateTimeImmutable('2026-12-31 23:30:00')));
// …and Clock::set(null) after, back to the wall clock.
```

A service handed a clock of its own keeps it: `Clock::set()` does not reach
a service the container built with the bound clock. A test that boots the
provider binds its `FrozenClock` in the container instead.

## Migrations

The provider registers a migrator named `ecommerce` with forty-two
revisions: fifteen create the tables below, and the others alter existing
tables (the frozen `fulfillment_attributes` column on
`ecommerce_order`, the per-line `options` columns on both line tables, the
drop of the address name columns, the nullable `customer` and the `state`
column on `ecommerce_order`, the cart's lifecycle columns — `order`, `token`,
`deleted`, `fulfillment_attributes` — the indexes behind the repository
lookups, the nullable placement columns on `ecommerce_order`, so a
[draft's](orders.md#draft-or-placed-the-order-state) partial row is
honest and legal under strict `sql_mode`, the `UNIQUE` on
`ecommerce_customer.user` that enforces
[one row per account](customer.md#one-row-per-account), the index on the
buyable behind `ecommerce_order_item` and on `ecommerce_order`'s fulfillment
method, the `parent` column on both line tables for
[lines that hang off other lines](cart.md#lines-that-hang-off-other-lines),
the `box` column for the
[bus number](addresses.md) on the address book and both frozen blocks, the
[`variant` columns](variants.md) on both line tables, and the
[`vat_percentage`](tax.md#the-order-line-keeps-its-rate) each order line was
sold at, [how a capture was paid](payment.md#how-it-was-paid) on the
ledger, the order's [`uuid`](orders.md#the-uuid), added empty — run `ecommerce:fill-order-uuids` after migrating —
the uppercase, [unique discount codes](discounts.md#codes), the order's
`fulfillment_reduction`, and its [`balance`](payment.md#the-balance), filled
from the ledger; run `ecommerce:fill-order-balances` before migrating where it
still holds `NULL`; its [`canceled_at`](orders.md#canceling-an-order); each
order line's [share of the reduction and title](orders.md#order-lines), and
the order's delivery rate and coupon percentage, added empty — run
`ecommerce:fill-order-line-figures` after migrating — the basket's
[voucher](discounts.md#vouchers) slot, and the
[voucher](payment.md#vouchers) each ledger entry it paid is filed under). One of the fifteen creates `ecommerce_payment_entry`, the
[payment ledger](payment.md#the-ledger); another `ecommerce_order_sequence`,
the counter behind [yearly order numbers](orders.md#yearly-numbers), empty
unless the shop opts in; two `ecommerce_coupon` and
`ecommerce_coupon_redemption`, for [the shipped coupon](discounts.md#the-shipped-coupon); and
`CreateOrderLogTable`, the fortieth, `ecommerce_order_log`, the
[order log](order-log.md):

```
ecommerce_customer          ecommerce_cart
ecommerce_discount_code     ecommerce_cart_item
ecommerce_fulfillment_method ecommerce_stock
ecommerce_order             ecommerce_stock_item
ecommerce_order_item        ecommerce_address
ecommerce_payment_entry     ecommerce_order_sequence
ecommerce_coupon            ecommerce_coupon_redemption
ecommerce_order_log
```

```sh
php oak migration migrate
php oak migration list        # ecommerce (42/42)
```

Revisions are **appended to the list, never inserted into it.** Oak's migrator
records how many revisions a shop has run, not which — so adding a new revision
next to the table it relates to would renumber everything after it and make an
existing shop run the wrong statement. `CreateAddressTable` and the revisions
after it sit at the end for exactly this reason, not because they came last
conceptually.

### If your project already added one of these columns

Revisions are hardcoded, so a project that added `ecommerce_order_item.parent`
or a `box` column itself — as several did, because the package had no room for
either — will halt the migration on a duplicate column. Drop the project's own
revision **and** the column before running, or rename the column out of the
way, and let the package's revision put it back. The package now owns the
concept; a project-side copy of it has nothing left to do.

### If your project already has a coupon table

`CreateCouponTable` and `CreateCouponRedemptionTable` create
`ecommerce_coupon` and `ecommerce_coupon_redemption`. A project that named its
own coupon table either of those halts the migration on an existing table:
rename the project's table — and its model's `TABLE` — before migrating. Its
codes stay valid either way, since they point at its own coupon class.

`MakeDiscountCodeUnique` uppercases every existing code and then makes `code`
unique, dropping the plain `idx_code` the unique replaces. Two codes that differ only in case or surrounding spaces make it fail
loudly on a duplicate entry; rename one of them by hand, then run it again.

### Upgrading a shop that predates the address book

A shop from before `ecommerce_address` carried its addresses as twelve inline
columns on `ecommerce_customer` (`address_*` and `shipping_*`). The migrator
only creates the new table; moving the data over is a by-hand step, one
`INSERT … SELECT` per kind:

```sql
INSERT INTO ecommerce_address
  (created, updated, customer, type, is_default,
   street, number, box, postal_code, city, country)
SELECT UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), id, 'billing', 1,
       address_street, address_number, '',
       address_postal_code, address_city, address_country
FROM ecommerce_customer
WHERE address_street <> '';
-- and the same again with type 'shipping' from the shipping_* columns
```

The old inline columns carried recipient names; the book does not — an address
is purely a _where_, and the identity an order is placed under is frozen on the
order itself (see [addresses](addresses.md)). The old name columns are simply
not carried over.

Adapt the column list to what the old schema actually held, and leave the old
columns in place until the shop's own code stops reading them. Orders are
unaffected either way — they froze their copies at checkout.

## Making something sellable

The one thing the package cannot provide. A model becomes sellable by
implementing [`BuyableInterface`](buyable.md) — five methods, all of which any
model that is for sale can already answer:

```php
use Tnt\Ecommerce\Contracts\BuyableInterface;

class Product extends Model implements BuyableInterface
{
    public function getId(): string
    {
        // A string, but it has to be an integer written as one — cart and
        // order lines store item_id as an int and cast on the way in.
        return (string) $this->id;
    }

    public function getTitle(): string
    {
        return $this->name;
    }
    public function getDescription(): string
    {
        return $this->description;
    }
    public function getThumbnailSource(): string
    {
        return $this->photo_url;
    }

    /** In CENTS. €12.50 is 1250. See docs/money.md. */
    public function getPrice(): int
    {
        return $this->price_in_cents;
    }
}
```

Stock and tax are **capabilities**, not requirements. Implement
[`HasStockInterface`](stock.md), [`TaxableInterface`](tax.md), both, or
neither; a buyable that implements neither is a complete buyable that is always
addable and contributes no tax.

### If your prices are not already in cents

They very often are not — a `decimal(10,2)` of euros is the common dry3
shape. Convert at the boundary, in `getPrice()`, and only there:

```php
public function getPrice(): int
{
    return (int) round((float) $this->price * 100);
}
```

One multiplication on one value, rounded immediately, is safe. What is not safe
is holding money in a float and adding it up — which is the whole argument in
[Money](money.md). The real fix is a `bigint` column of cents.

## Checking it works

```php
$cart = $app->get(\Tnt\Ecommerce\Contracts\CartInterface::class);

$cart->add($product, 3);

$cart->getSubTotal(); // cents
$cart->getTotal(); // cents
$cart->getTax(); // cents — 0 unless the buyable is Taxable
```

Outside a web request — a console command, a test — the session-backed defaults
have nothing to key on. [`Cart::inMemory()`](cart.md#a-cart-in-memory) gives a
cart kept in memory, with the configured user resolver. With
`ecommerce.user_resolver` set to `AccountsUserResolver`, build the cart by hand
instead:

```php
use Tnt\Ecommerce\Account\GuestUserResolver;
use Tnt\Ecommerce\Cart\Cart;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Contracts\RedirectorInterface;
use Tnt\Ecommerce\Contracts\ShopInterface;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Tax\PriceConvention;
use Tnt\Ecommerce\Tax\TaxPolicy;

$cart = new Cart(
    $app->get(ShopInterface::class),
    new InMemoryCartStorage(),
    $app->get(PaymentInterface::class),
    new GuestUserResolver(),
    $app->get(PaymentLedger::class),
    $app->get(RedirectorInterface::class),
    new TaxPolicy(PriceConvention::Inclusive, 0)
);
```

`GuestUserResolver` rather than the configured resolver is not just a
simplification: `AccountsUserResolver` reads the session unconditionally, and
with no session started Oak's file session handler fails on a null id. A
checkout cannot currently run in a cron or a queue worker with accounts
configured.

## Next

- [Cart](cart.md) — what a cart is and what it adds up
- [Buyable](buyable.md) — the contract and the two capabilities
- [Money](money.md) — cents, and the rounding rule everything obeys
- [Customer](customer.md) — guests, accounts, and the dry-accounts pairing
- [Tax](tax.md) — rates, and whether your prices include them
