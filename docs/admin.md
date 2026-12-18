# Admin

The package ships two admin screens: a read-only **Ledger** of every payment,
and **Coupons** for [the shipped coupon](discounts.md#the-shipped-coupon).
It has no Orders screen. A shop builds its own, because what an order screen
shows is the shop's business; the package hands it
[a payment position filter](#the-payment-position-filter),
[a Cancel order action](#cancel-order) and [the order's log](#the-order-log)
to put in it.

## Turning it on

Nothing registers automatically. A project opts in with one line in its
`app/configuration/admin.inc.php`:

```php
admin\Router::$modules[] = Application::get()->get(
    Tnt\Ecommerce\Contracts\LedgerPortalInterface::class
);
```

That adds a **Payments** portal holding the **Ledger** manager.

Why the admin config and not the provider's `boot()`: `boot()` runs on every
front-end request, and `admin\Router::route()` replaces the module list for a
visitor who is not signed in. The binding is lazy, so a request that never
asks for the portal never builds it.

## The Ledger

A row per payment — a provider and its payment id — the newest first. A
payment's entries make one row: what happened to it reads as a line under
how it was paid. The columns:

| Column   | Shows                                                                                                                                                  |
| -------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Started  | Date and time of the payment's first entry.                                                                                                            |
| Order    | The order's row id, and its public reference (`order_id`) once placed; a link once [registered](#a-link-to-the-order). Only in the stand-alone module. |
| Payment  | The method, with a card's brand: `Bancontact`, `Terminal (Mastercard)`. Under it, the timeline (below). A link to the provider's dashboard beside it.  |
| Outcome  | Where the payment ended up, as a coloured label (below).                                                                                               |
| Received | The money it kept: captured, less refunded and charged back, plus what was reversed. A credit is no money received.                                    |
| Provider | The provider, and under it the payment id.                                                                                                             |

The **outcome** is the status the provider reported last; a voucher's take
that paid the order whole reports **Paid** itself. A payment it reported
no status for reads **Received** once money came in on it, else **Open**.
An attempt the shop abandoned, or a payment whose every capture was reversed (a
[voucher's take given back](payment.md#vouchers)), reads **Canceled** whatever
was reported, until money comes in on it.
A credit (a `credited` entry, e.g. a coupon's) reads **Credited**.

| Outcome         | From                                          | Label   |
| --------------- | --------------------------------------------- | ------- |
| Paid            | `paid`                                        | green   |
| Received        | no status, a capture                          | green   |
| Waiting         | `pending`                                     | neutral |
| Open            | no status, no capture                         | neutral |
| Credited        | a credit                                      | neutral |
| Failed          | `failed`                                      | red     |
| Canceled        | `canceled`, abandoned, every capture reversed | muted   |
| Expired         | `expired`                                     | muted   |
| Refunded        | `refunded`                                    | orange  |
| Partly refunded | `partially_refunded`                          | orange  |

The **timeline** is every entry of the payment, oldest first, as a time and
a step: `08:37 started → 08:37 received € 174,65 → 08:37 mollie: paid`. A
step that moves money carries the amount, negative where the money went back
to the customer; a reported status reads as the provider and the status, in
lower case. A step on another day than the start carries its date
(`18/12 10:00 charged back −€ 10,00`).

A failed attempt has no method: a provider names it only once money comes in.
Its Payment cell reads `—`, as does the Received cell of a payment that kept
no money. An Order cell without an order reads `-`.

Amounts are in euros. Every word — the headers, the outcomes, the steps, the
providers, statuses and methods — is one a project can translate or override
([Payment](payment.md#translating-the-packages-words)); a code nobody words
reads as itself, so a kind added later reads as its code, with its amount if
it moves money.

The search box matches the payment id, the order's row id and public
reference, and a reference on any of the payment's entries. 25 payments to a
page, so a payment is never cut in half. A page reads its payments' entries in
one query, and their orders in another.

**On an order's page**, inline it through `LedgerManager::onOrder()`: the
order's payments only, without the Order column, the search box and the pages.
Every row names the same order, and an order's payments fit on one screen.

```php
LedgerManager::onOrder()->set_title('Payments');
```

`onOrder()` is `InlineManager::create(new LedgerManager())->set_foreign_key('order')`
with the trimming done up front. Inlining `new LedgerManager()` by hand keeps
the stand-alone module's look.

**It cannot write.** The ledger is append-only and `PaymentLedger` is its one
writer (see [Payment](payment.md#the-ledger)). So the manager has no action at
all: no create, edit or delete, and a row opens nothing.

### A link to the provider's dashboard

The package names no provider, so it links no payment until told where a
provider shows one. `Tnt\Ecommerce\Payment\PaymentDashboard` holds a link per
provider, keyed like `PaymentInterface::provider()`. Register it once per
request, before the admin renders: a gateway package from its service
provider's `boot()`, or a project from `app/configuration/admin.inc.php`
beside the Ledger's own line:

```php
use Tnt\Ecommerce\Payment\PaymentDashboard;

PaymentDashboard::register(
    'mollie',
    static fn(
        string $paymentId
    ): string => 'https://my.mollie.com/dashboard/payments/' .
        rawurlencode($paymentId)
);
```

`PaymentDashboard::url($provider, $paymentId)` answers the URL, or `null` for
a provider nobody registered; `forget($provider)` unlinks it again. The
Ledger shows the link on the payment's row, beside how it was paid.

### A link to the order

The package has no Orders screen, so it links no order until told where the
shop's admin shows one. Register the link once, beside the Ledger's own line;
`Tnt\Ecommerce\Admin\OrderPage` hands it the order:

```php
use Tnt\Ecommerce\Admin\OrderPage;
use Tnt\Ecommerce\Model\Order;

OrderPage::register(
    static fn(Order $order): string => '/backend/orders/edit:' .
        $order->id .
        '/payments:' .
        $order->id .
        '/'
);
```

`OrderPage::url($order)` answers the URL, or `null` while nobody registered
one or the link answered `''`; `forget()` unlinks it again. The Ledger's order
cell becomes a link to it.

### The payment summary

`LedgerManager::summary()` is a form group for an order's own Payments page,
above the inlined Ledger: the order's money at a glance. The order manager is
the shop's, so the shop places it:

```php
use Tnt\Ecommerce\Admin\LedgerManager;

$this->add_subpage(
    action\SubPage::create('payments', 'Payments', [
        LedgerManager::summary(),
        LedgerManager::onOrder()->set_title('Payments'),
    ])
);
```

| Line     | Shows                                                                                                   |
| -------- | ------------------------------------------------------------------------------------------------------- |
| Total    | The order's frozen total.                                                                               |
| Paid     | `getPaid()`: the money captured.                                                                        |
| Credited | `getCredited()`: given back other than by a refund, a code say.                                         |
| Refunded | `getReturned()`: refunds and chargebacks, less what was reversed.                                       |
| Balance  | `getBalance()` in words: **To come in € x**, **To give back € x**, or € 0,00.                           |
| Position | `getPaymentPosition()`: the payment position, under the balance; Canceled by shop for a canceled order. |

The balance gets words only while it means money to come in or give back: a
pending order (its whole total), a paid one (the difference a change of
the total left) and a canceled one, whatever its status (the money it kept,
since it owes nothing: "To give back € 120,00" until a credit or refund
brings it to € 0,00). Any other status shows the bare figure: a refund on an
unchanged total raises the balance, so a refunded order would read as owing
its whole total. It never says "balance due", which is a paid order's payment
position, shown on the line under it (see
[Payment](payment.md#where-the-money-stands)).
Amounts are euros, as [`Money::format()`](money.md#showing-an-amount)
writes them.

## The payment position filter

`Tnt\Ecommerce\Admin\PaymentPositionFilter`, a dry `EnumFilter` on the
[payment position](payment.md#where-the-money-stands) for the shop's own
orders list. It tests the SQL
[`withPaymentPosition()`](orders.md#filtering-by-payment-position) builds, so
the list, the repository and the order's label never disagree:

```php
use Tnt\Ecommerce\Admin\PaymentPositionFilter;
use Tnt\Ecommerce\Payment\PaymentPosition;

$this->index->add_filter(
    new PaymentPositionFilter([
        'default_checked' => [PaymentPosition::BalanceDue->value],
    ])
);
```

| Option            | Default        | What it does                                       |
| ----------------- | -------------- | -------------------------------------------------- |
| `title`           | `Payment`      | The filter's heading.                              |
| `multiple`        | `true`         | Several positions at once, as one `OR`.            |
| `default_checked` | none           | Position values checked when the list opens.       |
| `positions`       | every position | The `PaymentPosition`s offered, in the enum order. |

Its id, and the key its selection is posted under, is `payment_position`;
there is no such column. Its options are `PaymentPosition::options()`, with
their labels and colours. The counts beside them group the list by a
`CASE WHEN … END` that reads each order's position the way
`PaymentPosition::of()` does, Canceled first: dry's own `EnumFilter` would
group by the missing column.

## Cancel order

`Tnt\Ecommerce\Admin\CancelOrderAction`, a dry `Execute` action for the
shop's own order manager: id `cancel`, the cancel icon, a red confirm, and
shown in the record's header. It calls
[`PaymentLedger::cancel()`](orders.md#canceling-an-order) and refunds
nothing.

```php
use Tnt\Ecommerce\Admin\CancelOrderAction;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Payment\PaymentStatus;

$this->actions[] = $cancel = new CancelOrderAction(
    $app->get(PaymentLedger::class),
    // The shop's own rules: a reason not to, or null to go ahead.
    static fn(Order $order): ?string => $order->getPaymentStatus() ===
    PaymentStatus::Pending
        ? 'its payment is still pending.'
        : null
);

// In the list (a row popout, say), on orders not canceled yet:
$this->index->add_component(CancelOrderAction::link($cancel));
```

It answers with a message, never an API error, since the header offers it on
every order:

| Order                          | Message                                                                                                |
| ------------------------------ | ------------------------------------------------------------------------------------------------------ |
| canceled, money kept           | Order 2600012 canceled. € 100,00 was paid and is not refunded: refund it at the provider or credit it. |
| canceled, nothing kept         | Order 2600012 canceled.                                                                                |
| already canceled, or meanwhile | Order 2600012 was not canceled: it already was.                                                        |
| a draft                        | Order #12 was not canceled: it is a draft, never placed.                                               |
| refused by the shop's rule     | Order 2600012 was not canceled: _the rule's reason_                                                    |

"Meanwhile" is another request canceling it after the page was drawn:
`cancel()` answered `false`. The order is named by its reference, or `#`
and its row id before it has one. The money kept is `getNet()`. The shop's rule runs only on an order not
canceled yet. `link($cancel)` is the action's link in a `Conditional` on
`state` not `canceled`.

**Under the lock.** It cancels inside
[`OrderLock::run()`](orders.md#locking-an-order), on the order read under
the lock: the shop's rule, the cancel and the message all read that copy,
not the one dry loaded. So a payment the webhook settled while the page was
open is in the money it reports, and the order events go out after the
commit. Built with `new`, it takes the booted app's `OrderLock`; a lock
passed as the third argument wins. Where no app booted the package, a
script or a test, it runs unlocked, on the order it was handed.

## The order log

`Tnt\Ecommerce\Admin\OrderLogManager::onOrder()`, the order's
[log](order-log.md) inlined on the shop's own order page: when, what and
who, oldest first. Read-only. See
[Order log](order-log.md#on-the-order).

```php
OrderLogManager::onOrder()->set_title('Log');
```

## Coupons

`Tnt\Ecommerce\Admin\CouponManager`. Not bound and not in any portal: a
project adds it to a portal of its own, in `app/configuration/admin.inc.php`:

```php
admin\Router::$modules[] = new dry\admin\Portal('shop', 'Shop', [
    // ... the shop's own managers
    new Tnt\Ecommerce\Admin\CouponManager(),
]);
```

The list, newest first, 25 to a page:

| Column  | Shows                                                                                                  |
| ------- | ------------------------------------------------------------------------------------------------------ |
| Code    | The code a customer types, with a copy button.                                                         |
| Type    | Percentage, fixed amount or [voucher](discounts.md#vouchers).                                          |
| Value   | `7.5%`, or the fixed amount or the voucher's worth in units.                                           |
| Balance | What is left on a fixed coupon or a voucher; empty for a percentage.                                   |
| Uses    | `uses / max_uses`, or the count alone when unlimited.                                                  |
| Valid   | `always`, `from …`, `until …`, or both dates, in the shop's [timezone](installation.md#configuration). |
| Note    | The shop's own note.                                                                                   |

The search box matches the code (through `ecommerce_discount_code`) and the
note.

**Create** asks for the type, on three tabs that start on Percentage — an
`EnumSwitcher`, since dry's create form loads no row for a `Conditional` to
test. A percentage takes the percentage (`7,5` or `7.5`) and the maximum uses,
`1` by default; a fixed amount and a voucher take the amount in euros and no
use limit, the balance being the limit. Then the code — empty generates one; the first and
last day; the minimum in euros, held against the products that take a
discount; and a note.

**Edit** shows the type, a fixed coupon's or a voucher's amount and balance,
and the uses read-only. The code is read-only too, used or not, with a copy button: a
customer may hold it from the moment it is made, so a mistyped code is a new
coupon. The percentage, dates, minimum, a percentage coupon's maximum uses and
note stay editable. A coupon without dates opens with them empty; emptying one
clears it. Saving never writes the balance or the uses — only a redemption
does.

**Redemptions**, a page of the coupon's own: every order it was spent on, with
the amount the order took off and what the coupon could not cover
(`claimed` while a redemption is unsettled). Read-only. Not listed for a
voucher: it pays rather than takes off.

**History**, a page of a voucher's own, listed for vouchers only: its
[ledger](payment.md#vouchers) entries, by the entry's `coupon` column, newest
first. Read-only.

| Column   | Shows                                                                                      |
| -------- | ------------------------------------------------------------------------------------------ |
| Date     | When the entry was written.                                                                |
| Order    | The order's row id, and its public reference once placed.                                  |
| Movement | **Taken** (a take), **Given back** (its give-back) or **Credited back** (`creditVoucher`). |
| Amount   | What it did to the balance: `−€ 30,00` for a take, `+€ 30,00` for a give-back or credit.   |

The voucher's worth, plus the History's amounts, is its balance. A take that
paid its order whole also writes a `status_reported` with the voucher on it;
it moves no money, so the History leaves it out.

There is **no delete**. A coupon an order was placed with stays, so its
redemptions and the orders' codes keep pointing at something; end a coupon by
giving it a last day. A voucher's ledger entries hold on to it too: their
`coupon` column is a foreign key without `ON DELETE`, so the database would
refuse to delete a voucher with entries anyway.

The voucher type, the History's title, intro, headers and movements are worded
in English, Dutch and French under `ecommerce_coupon_type_voucher`,
`ecommerce_coupon_voucher_description` and `ecommerce_voucher_history_*`
([Payment](payment.md#translating-the-packages-words)); the rest of the
coupon screen is English.
