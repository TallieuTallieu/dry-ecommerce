# Money

**Every monetary value in this package is an `int` counting cents.** €12.25 is
`1225`. That covers prices, line totals, subtotals, fulfillment costs,
reductions and tax amounts, in the contracts, in the models and in the columns —
`ecommerce_order.{total,subtotal,reduction,fulfillment_cost}` and
`ecommerce_order_item.price` are `bigint`, not `decimal`.

There is no `float` anywhere in that list, because this package adds money up in
loops: `Cart::getSubTotal()` accumulates one line total per item, and float
accumulation drifts. `0.1 + 0.2 + 0.3` is not `0.6`; `10 + 20 + 30` is always
`60`.

`bigint` rather than `int` is deliberate. PHP's `int` is a signed 64-bit
integer, and `bigint` is the only integer column that holds all of it; an
`int(11)` would stop at 2,147,483,647 cents (€21,474,836.47), which is _less_
range than the `decimal(10,2)` it replaces, and MySQL would truncate a large
order rather than refuse it.

## The rounding rule

Integers do not remove rounding, they concentrate it. Multiplying an amount by a
_rate_ — VAT at 6%, 12% or 21%, a percentage discount — produces fractional
cents. The rule, which `Tnt\Ecommerce\Money` implements and which your
`TaxRateInterface` and `CouponInterface` implementations are expected to follow:

> **1. Round half away from zero.** A result of exactly half a cent rounds up in
> magnitude: 21% of `50` is `10.5`, and becomes `11`. Banker's rounding is
> deliberately not used — on a single invoice line it looks arbitrary.
>
> **2. Round once, on the smallest amount the rate genuinely applies to.**
> Per-line VAT is computed and rounded per line; a cart-level percentage
> discount is computed and rounded once, on the subtotal. Totals are then plain
> integer sums of amounts that have already been rounded — never a rate applied
> to a total.

The second half is a real choice, because rounding per line and rounding the
total give different answers. Two lines of `1250` at 21%: per line, `263 + 263 =
526`; on the total, 21% of `2500` = `525`. This package takes `526`. Each line
is a figure that gets printed and can be checked on its own, so the total has to
be the sum of the printed lines — a total that does not add up from the figures
above it is the worse of the two failures on an invoice.

Use `Money::percentageOf()` rather than rolling your own; it is where the rule
lives.

```php
<?php

use Tnt\Ecommerce\Money;

$vat = Money::percentageOf($line->getPrice(), 21); // 21% VAT on one line
$off = Money::percentageOf($cart->getSubTotal(), 10); // 10% off the cart

Money::percentageOf(25, 6); // 1.5 cents -> 2
Money::percentageOf(4999, 10); // 499.9 cents -> 500
```

`Money::lineTotal()` is the other operation on money, and the one every cart
line goes through:

```php
Money::lineTotal(1250, 3); // three at €12.50 -> 3750
```

Rates are honoured to four decimal places of a percent, so `21`, `21.5` and
`0.0625` all land where they should.

## Showing an amount

`Money::toDecimal()` writes cents out in units, exactly:

```php
Money::toDecimal(1225); // '12.25'
Money::toDecimal(5); // '0.05'
Money::toDecimal(-1225); // '-12.25'
```

Two decimal places always, a full stop between them, a `-` in front of a
negative amount, and no thousands separator. It returns a `string`, so the
whole range of an `int` survives it.

**One euro display, Belgian style.** `toDecimal()` itself is not a currency
format: no symbol, no comma for the decimal point, no locale. For a person,
`Money::format()` writes euros the way a Belgian shop does, and it is the
package's one display of an amount:

```php
Money::format(123456); // '€ 1.234,56'
Money::format(5); // '€ 0,05'
Money::format(-2000); // '−€ 20,00', a minus sign (U+2212), not a hyphen
```

A full stop between thousands, a comma before the cents, `€ ` in front and
the minus in front of that. There is no locale switch: it would pull
`ext-intl` into a package that does not otherwise need it. A shop that shows
amounts another way writes its own from `toDecimal()`.
`LedgerManager::euros()`, where this format started, is a deprecated alias of
it.

What `toDecimal()` is for is getting out of cents without a `float` doing it.
`$cents / 100` is the thing it replaces — that one expression puts back, on the
very last step, the representation the rest of this package works to keep out.

## Reading an amount in

`Money::fromDecimal()` is the same boundary the other way, and the more
important of the two. Money leaves this package as a figure on a page, but it
_enters_ it as text — an admin field, a config value, a price import — and that
is where a wrong amount gets in.

```php
Money::fromDecimal('12.25'); // 1225
Money::fromDecimal('12.5'); // 1250, the way a person types it
Money::fromDecimal('12'); // 1200
Money::fromDecimal('  -0.05  '); // -5, space ignored
```

Anything else raises `Tnt\Ecommerce\NotAnAmount`, for one of three reasons:

| Text                               | Why it is refused                                                                                                                                  |
| ---------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| `''`, `'abc'`, `'12.2.5'`, `'1e3'` | Not an amount. A plain `(int)` cast reads every one of these as `0`, and `0` is a believable price.                                                |
| `'12.255'`                         | Finer than a cent. `Money` could round it and will not: that changes a price nobody asked to change. Round it where the extra precision came from. |
| `'92233720368547758.08'`           | In cents, past what a PHP `int` holds.                                                                                                             |

`'12,25'`, `'1,234.56'` and `'€ 12,25'` are refused too, symmetrically with
`toDecimal()` emitting none of those. Whatever formats an amount for a person
is what unformats it again.

The pair round-trips exactly, across the whole range of an `int`:

```php
Money::fromDecimal(Money::toDecimal($cents)) === $cents; // always
```

## Where the exactness stops

Integer cents are exact over a range, not everywhere, and `Money` refuses the
two ways out of that range rather than answering approximately:

| Raises                          | When                                                                                                                                                                                                                                                                                            |
| ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Tnt\Ecommerce\AmountTooLarge`  | The amount is past the ceiling for its rate. The amount is multiplied twice on the way to an answer — once by the rate, once by 2 to round the half — so at 21% the largest exact amount is 219,604,096,115,589,897 cents. `getMaximumAmount()` reports the ceiling for the rate that was used. |
| `Tnt\Ecommerce\UnsupportedRate` | The rate is finer than `0.0001%`, or is too large to scale, or is `INF` or `NAN`. A rate of exactly `0` is fine and takes nothing off.                                                                                                                                                          |

Both extend `InvalidArgumentException`, so one `catch` covers the pair.

Neither is reachable with a real order at a real VAT rate — the ceiling is
around €2.19 quadrillion. They are reachable by passing something that is not
cents, or not a percentage, which is when an exception is worth more than an
amount. Before these existed, an amount over the ceiling raised a `TypeError`
from inside `intdiv()`, and a rate of `0.000004`, `INF` or `NAN` quietly
returned `0` cents behind a PHP warning.
