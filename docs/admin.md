# Admin

The package ships two admin screens: a read-only **Ledger** of every payment
ledger entry, and **Coupons** for [the shipped coupon](discounts.md#the-shipped-coupon).
It has no Orders screen. A shop builds its own, because what an order screen
shows is the shop's business; the package hands it
[a payment position filter](#the-payment-position-filter) and
[a Cancel order action](#cancel-order) to put in it.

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

The entries under a heading per payment (`Mollie · tr_WDqYK6vllg`, and how
many entries it holds), the newest payment first, its entries oldest first: a
payment reads top-down as what happened to it. The footer says
`Grouped by payment` and counts the entries. The columns:

| Column  | Shows                                                                                                                            |
| ------- | -------------------------------------------------------------------------------------------------------------------------------- |
| Created | Date and time the entry was written.                                                                                             |
| Order   | The order's row id, and its public reference (`order_id`) once placed. Only in the stand-alone module.                           |
| Entry   | What the entry records, as a sentence (below). Under it, the provider's reference for a movement, when it is not the payment id. |

| Kind                  | Reads                                                         |
| --------------------- | ------------------------------------------------------------- |
| `attempt_started`     | Attempt started, with a link to the provider's dashboard      |
| `status_reported`     | Mollie reported: Paid (the status's `label()`)                |
| `captured`            | Received € 211,99 · bancontact (the method, and a card brand) |
| `refunded`            | Refunded −€ 20,00                                             |
| `refund_reversed`     | Refund reversed € 20,00                                       |
| `chargeback`          | Charged back −€ 211,99                                        |
| `chargeback_reversed` | Chargeback reversed € 211,99                                  |
| `unknown_payment`     | Unknown payment id, with a link to the provider's dashboard   |
| `attempt_abandoned`   | Attempt abandoned                                             |

An amount is in euros, negative where the money went back to the customer. A
kind added later reads as its own name, with its amount if it moves money.
The method reads as stored: the provider's code, not capitalised, with the
card's brand after a middle dot.
The attempt and the reported statuses are muted, so the money stands out. An
empty cell reads `-`. The view popup still shows every column as stored.

The search box matches the payment id, the reference, the order's row id and
its public reference. 25 entries to a page; dry's page links carry a count
of their own beside the footer's.

**On an order's page**, inline it through `LedgerManager::onOrder()`: the
order's entries only, without the Order column, the search box and the pages.
Every row names the same order, and an order's entries fit on one screen.

```php
LedgerManager::onOrder()->set_title('Payments');
```

`onOrder()` is `InlineManager::create(new LedgerManager())->set_foreign_key('order')`
with the trimming done up front. Inlining `new LedgerManager()` by hand keeps
the stand-alone module's look.

**It cannot write.** The ledger is append-only and `PaymentLedger` is its one
writer (see [Payment](payment.md#the-ledger)). So the manager has no create,
delete or multi-delete action. A row opens in an `action\Edit` with
`'readonly' => true`: a view-only popup, whose save dry's API refuses.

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
Ledger shows the link once per payment, beside its first entry.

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

| Order                      | Message                                                                                                |
| -------------------------- | ------------------------------------------------------------------------------------------------------ |
| canceled, money kept       | Order 2600012 canceled. € 100,00 was paid and is not refunded: refund it at the provider or credit it. |
| canceled, nothing kept     | Order 2600012 canceled.                                                                                |
| already canceled           | Order 2600012 was not canceled: it already was.                                                        |
| a draft                    | Order #12 was not canceled: it is a draft, never placed.                                               |
| refused by the shop's rule | Order 2600012 was not canceled: _the rule's reason_                                                    |

The order is named by its reference, or `#` and its row id before it has
one. The money kept is `getNet()`. The shop's rule runs only on an order not
canceled yet. `link($cancel)` is the action's link in a `Conditional` on
`state` not `canceled`.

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
| Type    | Percentage or fixed amount.                                                                            |
| Value   | `7.5%`, or the fixed amount in units.                                                                  |
| Balance | What is left on a fixed coupon; empty for a percentage.                                                |
| Uses    | `uses / max_uses`, or the count alone when unlimited.                                                  |
| Valid   | `always`, `from …`, `until …`, or both dates, in the shop's [timezone](installation.md#configuration). |
| Note    | The shop's own note.                                                                                   |

The search box matches the code (through `ecommerce_discount_code`) and the
note.

**Create** asks for the type, on two tabs that start on Percentage — an
`EnumSwitcher`, since dry's create form loads no row for a `Conditional` to
test. A percentage takes the percentage (`7,5` or `7.5`) and the maximum uses,
`1` by default; a fixed amount takes the amount in euros and no use limit, its
balance being the limit. Then the code — empty generates one; the first and
last day; the minimum in euros, held against the products that take a
discount; and a note.

**Edit** shows the type, a fixed coupon's amount and balance, and the uses
read-only. The code is read-only too, used or not, with a copy button: a
customer may hold it from the moment it is made, so a mistyped code is a new
coupon. The percentage, dates, minimum, a percentage coupon's maximum uses and
note stay editable. A coupon without dates opens with them empty; emptying one
clears it. Saving never writes the balance or the uses — only a redemption
does.

**Redemptions**, a page of the coupon's own: every order it was spent on, with
the amount the order took off and what the coupon could not cover
(`claimed` while a redemption is unsettled). Read-only.

There is **no delete**. A coupon an order was placed with stays, so its
redemptions and the orders' codes keep pointing at something; end a coupon by
giving it a last day.
