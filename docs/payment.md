# Payment

A gateway **reports**; the package **writes**. Every payment attempt, every
status a provider reports and every cent that moves goes into an append-only
payment ledger, `ecommerce_payment_entry`. The ledger is the order's payment
history, and it is where the order's money figures and its `payment_status`
come from. No gateway writes `payment_status`, `payment_id` or a ledger entry,
and none redirects the visitor itself.

```php
interface PaymentInterface
{
    public function provider(): string;
    public function pay(OrderInterface $order): PaymentOutcome;
}
```

`provider()` is the name every ledger entry is filed under — stable and
lowercase, e.g. `mollie`. Renaming it orphans the entries already written.
Lookups and uniqueness are per provider. Running two gateways side by side is
not supported yet.

`Cart::checkout()` — and `Cart::place()`, the
[place-step](orders.md#the-place-step) it is one call into — calls `pay()`
once, last, after the order and its lines are written and `Created` has been
dispatched. So a gateway always receives an order that already exists and has
a reference. A [re-placement](orders.md#re-placement) calls it again, which is
a fresh attempt to pay the same order.

## Choosing one

```php
// config/ecommerce.php
'payment' => \Tnt\Ecommerce\Payment\NullPayment::class,
```

It is resolved through the container, so a gateway can constructor-inject
whatever it needs.

> ### `NullPayment` is the default and it charges nobody
>
> It is the shipped dummy gateway. It behaves exactly like a real gateway whose
> every payment succeeds on the spot, minus the money. `pay()` answers
> `PaymentSettled` with a capture of what the order still owes
> (`getOutstanding()`: the total, less what a [voucher](#vouchers) paid),
> under a payment id it mints per placement. The ledger records it and the order reads `paid`.
> `Paid` fires, single-use coupons are redeemed, and no money moves. Nothing
> anywhere warns about it.
>
> It is the right default for a package that cannot know which gateway a shop
> uses, and it makes a checkout exercisable end to end before payment is wired
> up. It is also a live risk in any project that has not got round to payment
> yet. Set a real gateway (e.g. `dry-mollie`) before launch.

## What pay() answers

`pay()` says what it did, as one of three `PaymentOutcome` value objects in
`Tnt\Ecommerce\Payment`. `Cart::place()` hands the outcome to
`PaymentLedger::start()` and then acts on it:

| Outcome                                     | Meaning                                                  | What the package does                                                                                                                                                                         |
| ------------------------------------------- | -------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PaymentRedirect($paymentId, $checkoutUrl)` | The provider created a payment; the visitor must pay it. | Writes `attempt_started`, points `payment_id` at it, and redirects through `RedirectorInterface`: a `302` that exits.                                                                         |
| `PaymentSettled(PaymentReport)`             | Decided on the spot (`NullPayment`, a saved card).       | Writes `attempt_started`, points `payment_id` at it, applies the report. **No redirect**: `place()` returns the order and the project's controller sends the visitor on.                      |
| `PaymentRefused(?$paymentId)`               | The provider would not create the payment.               | With an id: `attempt_started` plus `status_reported: failed`. Without one: no entry (there is no attempt to file it under), and the column reads `failed` on its own. No redirect either way. |

A refused order ends up `failed`, dispatches `PaymentFailed` and stays
[re-placeable](orders.md#re-placement), with the basket still standing; what a
[voucher](#vouchers) paid toward it goes back, with an id or without. One
exception: if an earlier attempt already captured money, the money decides the
status, exactly as it does everywhere else.

The redirect is the package's rather than the gateway's so the attempt is
recorded **before** the visitor leaves. The shipped redirector exits, and
nothing after it runs.

## The ledger

One table, append-only. Nothing updates or deletes an entry. `PaymentLedger`
is its one writer, a container singleton; `Shop::ledger()`
(`Tnt\Ecommerce\Facade\Shop`) hands it out where there is no container to
ask.

| Column       | Holds                                                                   |
| ------------ | ----------------------------------------------------------------------- |
| `order`      | The order. Empty only on an `unknown_payment` entry.                    |
| `provider`   | `PaymentInterface::provider()`.                                         |
| `payment_id` | The provider's id for the attempt.                                      |
| `kind`       | One of the eleven kinds below (`EntryKind`).                            |
| `status`     | The reported status, on a `status_reported` entry.                      |
| `amount`     | Cents, zero or more, on a money entry. The kind says which way it went. |
| `reference`  | The provider's own id for a money movement.                             |
| `method`     | How the money was paid, on a `captured` entry. See below.               |
| `card_label` | The card's brand, on a `captured` entry whose provider named one.       |
| `coupon`     | The voucher, on a `voucher` entry. See [Vouchers](#vouchers).           |

| Kind                  | Written when                                                                                                                                             |
| --------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `attempt_started`     | `pay()` answered with a payment id. The first entry of every attempt.                                                                                    |
| `status_reported`     | A report's status differs from that attempt's last reported status, or a [voucher's take](#vouchers) paid the order whole.                               |
| `captured`            | Money arrived.                                                                                                                                           |
| `refunded`            | Money went back.                                                                                                                                         |
| `refund_reversed`     | A refund was undone.                                                                                                                                     |
| `chargeback`          | The customer's bank took the money back.                                                                                                                 |
| `chargeback_reversed` | A chargeback was undone.                                                                                                                                 |
| `credited`            | Money went back other than by a refund. See [Credits](#credits).                                                                                         |
| `unknown_payment`     | A webhook named a payment id no attempt carries.                                                                                                         |
| `attempt_abandoned`   | The shop ended the payment under way, a supplement included, where the provider said nothing of it. See [Abandoning an attempt](#abandoning-an-attempt). |
| `capture_reversed`    | A capture was undone: a voucher's take given back. Every reader takes the capture as never made. See [Vouchers](#vouchers).                              |

**An attempt** is the set of entries sharing a `payment_id`. There is no
attempts table. `ecommerce_order.payment_id` stays as the pointer to the
**current** attempt. Only the package writes it: it is cleared at the start of
`Cart::place()` and set when an attempt starts. Money counts on **any**
attempt. "Current" only decides whose status reports describe the order.

**Idempotency is the table's.** A money movement is unique on
`(provider, kind, reference)`, the provider's own id for it. So a report
applied twice writes nothing the second time. A status entry is written only
when the status changed, so a replayed report writes no status either. A
pending report on a fresh attempt is no change, because an attempt starts out
pending.

**A reversal needs its counterpart.** A `refund_reversed`,
`chargeback_reversed` or `capture_reversed` entry is written only if the
`refunded`, `chargeback` or `captured` with the same provider and reference
is already in the ledger, or arrives in the same report.

**Unknown ids are recorded.** A webhook about a payment id no attempt carries
writes one `unknown_payment` entry, with no order, and then still throws
`UnknownPayment`.

The order answers its money from the entries. See
[Orders](orders.md#money-received):

```php
$order->getPaid(); // Σ captured, less the captures reversed
$order->getReturned(); // Σ refunded − Σ refund_reversed + Σ chargeback − Σ chargeback_reversed
$order->getCredited(); // Σ credited
$order->getNet(); // paid − returned − credited
$order->getBalance(); // total − net, stored; see below
$order->getOutstanding(); // max(0, balance)
```

The order reads its entries once and remembers them, so `getNet()` and its
siblings, `hasCapture()` and `PaymentLedger::derive()` cost one query
between them. Every `PaymentLedger` entry point (`start()`, `apply()`,
`credit()`, `creditAsCoupon()`, `receive()`, `abandon()`, `restart()`,
`startSupplement()`, `takeVoucher()`, `creditVoucher()`,
`giveBackVouchers()`, `cancel()`, `recompute()`, `rebalance()`,
`retotal()`) first calls
`$order->forgetPaymentEntries()`, so rows another request wrote, such as a
webhook's, still count. Outside the
ledger the memo can be stale: a second instance of the same row in the same
request does not see the first one's writes. Call `forgetPaymentEntries()`
to read the table again.

To read the ledger in the admin, see [Admin](admin.md). It is off until the
project turns it on.

## The balance

`ecommerce_order.balance` holds the order's frozen total less the money it
kept, in signed cents. A [canceled order](#a-canceled-order) owes nothing,
so its balance is 0 less the money it kept:

| Order    | Balance       |
| -------- | ------------- |
| placed   | `total − net` |
| canceled | `0 − net`     |
| draft    | `0`           |

| Balance | Means                                                                                 |
| ------- | ------------------------------------------------------------------------------------- |
| `> 0`   | Still owed: nothing paid yet, a refund, or a total raised after pay.                  |
| `0`     | Settled.                                                                              |
| `< 0`   | To give back: the total came down after payment, paid twice, or the shop canceled it. |

It is stored, not summed, so "orders still owing" is one indexed filter
rather than a ledger sum per row:

```php
OrderRepository::create()->placed()->owing(); // balance > 0
OrderRepository::create()->placed()->toGiveBack(); // balance < 0, canceled too
$order->getBalance();
$order->getOutstanding(); // max(0, balance)
```

Neither filter says anything about the status: add
`withPaymentStatus(PaymentStatus::Paid)` for paid orders whose total rose
since, leave it off and a pending order owes its whole total too.

**`Cart::place()` writes it first, then `PaymentLedger`.** Placement sets
it next to the payment status, so a new order never holds an empty balance.
Every ledger write path ends in `recompute()`, which
writes the balance before it derives the status; so does a refusal that
leaves no attempt. It is written on its own (`UPDATE … SET balance, updated`), never
through `save()`, so a webhook's copy of the order cannot put back what staff
changed meanwhile.

**After editing an order's lines, call `retotal()`.** It counts the totals
again from the lines and writes them with the balance, in one statement; see
[Editing a placed order](orders.md#editing-a-placed-order). A project that
works its total out itself calls `rebalance()` after: the ledger only writes
when money moves, and the total changed without any:

```php
$order->total = $newTotal; // the project's own re-totalling
$order->saveColumns('total');

$ledger->rebalance($order); // writes balance only
```

Neither derives nor moves `payment_status`. `rebalance()` dispatches
`BalanceChanged` when the balance it wrote differs from the one the order
held, and nothing else; `retotal()` sends `Edited` after it. A paid order whose total rose stays `paid` and owes the difference;
whether that is a problem is the shop's call, not the status's. The next
`recompute()` (a later report, a credit, part of the difference received)
keeps it `paid`: once somebody paid for an order, money decides, not its
current attempt. Since the rule reads refunds rather than the balance, money
short of a raised total never reads as refunded either.

`getBalance()` reads the column alone, so a label never disagrees with a
filter. `balanceFromEntries()` works the figure out from the entries
(`total − net`, or `0 − net` once canceled); it is what placement,
`rebalance()` and `retotal()` write. The column is `NOT NULL DEFAULT 0`: the revision that
added it filled it for every existing order from its entries. A project
whose rows still hold `NULL` fills them **before** migrating, as the ledger
would, with:

```bash
php oak ecommerce:fill-order-balances   # Wrote the balance of 744 orders.
php oak migration migrate
```

The revision that makes the column `NOT NULL` refuses a table still holding
`NULL`. The command reaches only rows without a balance, so it is safe to run
again.

## Writing an order

`$order->saveColumns('total', 'tax')` writes only the columns named, and
`updated`, as the order holds them: one `UPDATE … SET total = ?, tax = ?,
updated = ? WHERE id = ?`. A whole `save()` writes back every column as this
request read it, so a payment status a webhook wrote, or a staff edit,
committed meanwhile would be undone. Use `saveColumns()` for any write to a
placed order.

- A relation goes in as its id, as `save()` writes it.
- A name that is not a plain column (`/^[a-z0-9_]+$/i`), or `id`, throws
  `InvalidArgumentException`.
- An order never saved has no row to update: it is inserted whole, through
  `save()`.

The package writes this way itself: `Cart::place()` saves only the columns it
freezes (a new order is inserted whole), `PaymentLedger::start()` only
`payment_id`, and `Order::setCustomer()` and `setFulfillment()` only
`customer` and `fulfillment_method`.

> [!important] Upgrading
> Save a project's own columns **before** `place()`. A column set in
> `place()`'s callback or in a `Created` listener is no longer saved by the
> package: save it there with `saveColumns()`.

## Where the money stands

The payment status says what happened to the payment, and stays `paid` when a
change of the total moves the balance. Staff need both in one word: the
order's **payment position**. A canceled order's position is Canceled
("Canceled by shop"), whatever its money.

```php
use Tnt\Ecommerce\Payment\PaymentPosition;

$order->getPaymentPosition(); // PaymentPosition::BalanceDue, say
$order->getPaymentPosition()->label(); // 'Balance due'
$order->getBalanceDue(); // 2000: the balance, in this position only
$order->getToGiveBack(); // 0
```

`getBalanceDue()` and `getToGiveBack()` give the position's amount in
positive cents, and 0 in any other position, so the figure and the label
never disagree. `getToGiveBack()` also counts a canceled order's money: its
balance below zero. A canceled order's balance due is 0.

| State    | Status                          | Balance | Position           |
| -------- | ------------------------------- | ------- | ------------------ |
| canceled | any                             | any     | Canceled by shop   |
| placed   | `pending`                       | any     | Open               |
| placed   | `paid`                          | `0`     | Paid               |
| placed   | `paid`                          | `> 0`   | Balance due        |
| placed   | `paid`                          | `< 0`   | To give back       |
| placed   | `partially_refunded`            | any     | Partially refunded |
| placed   | `refunded`                      | any     | Refunded           |
| placed   | `failed`, `canceled`, `expired` | any     | Not paid           |

The payment status `canceled` is the payment's (withdrawn by the shop, or
backed out of by the customer at the provider), not the order's: its label
is "Payment canceled", and its position Not paid. Only the order state `canceled` reads "Canceled by shop".

Only a paid order reads the balance. A refund on an unchanged total raises
it, so a partially refunded order would read as owing when nothing is; the
shop that lowers the total before every give-back can read the balance
itself.

The position reads the stored balance, as
[`withPaymentPosition()`](orders.md#filtering-by-payment-position) does, so a
label and a list filter never disagree. `label()` gives the backend's
word ([translated](#translating-the-packages-words); English below) and `style()` an `EnumView` label colour (Canceled is
`STYLE_LABEL_ERROR`, red); `options()` gives both as `[value, label, style]`
per position, for a list column or filter
([`PaymentPositionFilter`](admin.md#the-payment-position-filter) is that
filter). A shop with a position of its own wraps the enum rather than
extending it.

The payment status has the same three for the status alone:

| Status               | `label()`          | `style()` |
| -------------------- | ------------------ | --------- |
| `pending`            | Pending            | warning   |
| `paid`               | Paid               | success   |
| `failed`             | Failed             | error     |
| `canceled`           | Payment canceled   | disabled  |
| `expired`            | Expired            | disabled  |
| `refunded`           | Refunded           | default   |
| `partially_refunded` | Partially refunded | default   |

`cameToNothing()` is true for `failed`, `canceled` and `expired`: no money
arrived. `moneyArrived()` is true for `paid`, `partially_refunded` and
`refunded`, part or all of it gone back since. `pending` is neither.

## Translating the package's words

Every payment word the package shows (a status, a position, a ledger entry's
kind, a provider, a payment method, the
[Ledger screen](admin.md#the-ledger)'s own, and the
[coupon screen](admin.md#coupons)'s voucher words) reads through one chain of dry
translators, in the request's language (`Response::$language`):

1. the project's `app/i18n/<language>.inc.php`,
2. the package's own file, in `src/I18n/data/`: English, Dutch and French
   (the French is not yet checked by a French speaker); a language the
   package has no file for reads its English,
3. dry's own file for the language.

A key nobody has reads as its plain code (`stripe`, `twint`), never dry's
`[missing]`. `Tnt\Ecommerce\I18n\Translations::forCurrentLanguage()` builds the
chain, once per language; `Translations::word($key, $code)` asks it.

The language is whatever the request set. dry defaults to `nl`; a project
whose admin reads English sets `\dry\http\Response::$language = 'en';` in its
`app/configuration/admin.inc.php`.

| Key                                      | Words                                                                                              |
| ---------------------------------------- | -------------------------------------------------------------------------------------------------- |
| `ecommerce_payment_status_<status>`      | a [payment status](#where-the-money-stands): `paid`                                                |
| `ecommerce_payment_position_<position>`  | a payment position: `balance_due`                                                                  |
| `ecommerce_entry_kind_<kind>`            | a ledger entry's kind: `captured` reads "Received"                                                 |
| `ecommerce_provider_<provider>`          | a provider, as `PaymentInterface::provider()` names it                                             |
| `ecommerce_payment_method_<method>`      | a payment method, by the provider's code: `bancontact`                                             |
| `ecommerce_payment_method_<method>_card` | the method with a card's brand, `%s`: "Terminal (%s)"                                              |
| `ecommerce_payment_outcome_<outcome>`    | a payment's outcome on the Ledger: `pending` reads "Waiting"; also `received`, `open`              |
| `ecommerce_ledger_step_<kind>`           | an entry as a step of the Ledger's timeline: `captured` reads "received"                           |
| `ecommerce_ledger_<word>`                | the Ledger's `title`, `intro`, `singular`, `plural` and `column_<column>` headers                  |
| `ecommerce_coupon_type_voucher`          | the voucher type on the [coupon screen](admin.md#coupons)                                          |
| `ecommerce_coupon_voucher_description`   | the line under a new voucher's amount                                                              |
| `ecommerce_voucher_history_<word>`       | a voucher's History page: `title`, `singular`, `plural`, `intro`, `column_<column>`, `kind_<kind>` |
| `ecommerce_order_log_<kind>`             | an [order log](order-log.md#its-words) line, and its screen's own words                            |

`ecommerce_entry_kind_status_reported` takes the provider for its `%s`
("%s reported", then the status after a colon). A method without a `_card`
word reads its word, a middle dot and the brand: "Bancontact · Maestro". The
package words the providers `manual`, `mollie`, `coupon`, `voucher` and `null`, the
methods `free`, `cash` and `store_voucher` (a voucher's take), and Mollie's common methods (`applepay`,
`bancontact`, `banktransfer`, `belfius`, `creditcard`, `directdebit`,
`giftcard`, `googlepay`, `ideal`, `kbc`, `klarna`, `payconiq`, `paypal`,
`pointofsale`, `voucher`).

**Overriding a word** is adding its key to the project's own lang file:

```php
// app/i18n/nl.inc.php
return [
    'ecommerce_payment_status_canceled' => 'Geannuleerd',
    'ecommerce_payment_method_pointofsale_card' => 'Onthaal (%s)',
    'ecommerce_payment_method_twint' => 'TWINT',
];
```

The enums' `label()` and `options()` still take a `dry\i18n\Translator`
of the shop's own; one that `has()` the case's key wins over the chain. The
key is `translationKey()`.

```php
PaymentStatus::Paid->translationKey(); // 'ecommerce_payment_status_paid'
PaymentPosition::BalanceDue->translationKey(); // 'ecommerce_payment_position_balance_due'

$order->getPaymentPosition()->label(); // 'Saldo te ontvangen' in nl
PaymentStatus::options($translator); // the shop's words first, same values and styles
```

## A canceled order

A shop that cancels an order ([Orders](orders.md#canceling-an-order)) ends
what the customer owes: the order's total no longer counts, and its balance
is 0 − net. The money kept is what the shop gives back.

```php
$ledger->cancel($order); // balance −net, position Canceled
$order->getToGiveBack(); // net
$ledger->creditAsCoupon($order, 10000, 'Order canceled'); // balance 0, a new €100 voucher
```

€100 paid, then canceled:

| After                              | Net | Balance | Status     | Position |
| ---------------------------------- | --- | ------- | ---------- | -------- |
| `cancel()`                         | 100 | −100    | `paid`     | Canceled |
| `creditAsCoupon()` of €100         | 0   | 0       | `paid`     | Canceled |
| or a refund of €100, once reported | 0   | 0       | `refunded` | Canceled |
| or a credit of €40                 | 60  | −60     | `paid`     | Canceled |

- **The status does not move.** `cancel()` neither derives nor moves
  `payment_status`; it dispatches `Canceled` (after `BalanceChanged` when
  the balance moved), no payment event. The status
  keeps saying what the payment did. A credit is no refund, so a canceled order credited back stays
  `paid`; one refunded through the gateway reads `refunded`, as any order
  would.
- **Unpaid, it settles at once.** A canceled order nothing was captured on
  reads 0. Money that still arrives after the cancel — a customer paying an
  old checkout link — reads as to give back.
- **Never bought.** Money arriving moves the status to `paid` and
  dispatches `MoneyReceived` and `BalanceChanged`, but no `Paid`: nothing redeems its coupon, releases its cart or fulfils it.
  Refund events fire as for any order, since giving the money back is what
  comes next.
- **Every write keeps the rule.** `recompute()` and `rebalance()` both write
  `0 − net` for a canceled order, so a later report or credit lands on it.
- **A voucher.** Nobody paid for the order: the cancel gives its takes back
  itself. Somebody did: put a take back on its voucher with
  [`creditVoucher()`](#a-canceled-order-with-a-voucher).
- **Lists.** Every position other than Canceled leaves canceled orders out.
  `toGiveBack()` reads the balance alone, so it lists the canceled orders
  still holding money; `withPaymentPosition(Canceled)` narrows to them. See
  [Orders](orders.md#finding-orders).

## Credits

A shop can give money back other than through the gateway: a discount code
worth what the order came down by, or worth what a
[canceled order](#a-canceled-order) kept, say. That is no refund. The order was paid
and stays paid, but the money kept is lower, and the balance must know it.

```php
$ledger->credit($order, 2000, 'coupon', $code); // €20 back as a code
```

`credit(Order $order, int $amount, string $provider, string $reference)`
writes one `credited` entry, dispatches `Credited` with it, and recomputes.

- **It lowers net, not returned.** `getCredited()` counts it, `getNet()`
  subtracts it, `getReturned()` does not, so `derive()` never reads a credit
  as `refunded` or `partially_refunded`, and a credited order is not
  [re-placeable](orders.md#re-placement).
- **It settles a lowered total.** €100 paid, the total lowered to €80
  (balance −2000), €20 credited: balance 0, still `paid`. Lowering a total
  that a credit then matches keeps net ≥ total, so the order stays paid in
  full.
- **One per reference.** Unique on `(provider, kind, reference)` like any
  movement: crediting the same reference twice writes nothing and dispatches
  nothing the second time.
- **A provider of its own.** The entry belongs to no payment attempt, so it
  is filed under its reference as `payment_id`. Name a provider that is not
  the gateway's (`coupon`, not `mollie`): a webhook looks payment ids up per
  provider.
- **`credit()` makes no code.** It records that the money went back. To
  give it as a voucher, use `creditAsCoupon()`, below.

### As a voucher

```php
$voucher = $ledger->creditAsCoupon($order, 2000, 'Line removed'); // a new €20 voucher
$voucher->get_code(); // the code to send the customer
```

`creditAsCoupon(Order $order, int $cents, string $note): Coupon` gives money
back as a new [voucher](discounts.md#vouchers) of `$cents`, its note
`$note`, its code generated. It writes one `credited` entry under the
provider `coupon` (`PaymentLedger::PROVIDER_COUPON`), its reference the
voucher's code. It dispatches `Credited`, then `BalanceChanged`, and returns
the voucher, saved.

- **Only what is to give back.** A placed or canceled order, and `$cents`
  above 0 and at most what the order has to give back: its balance below 0. More, or an order with nothing to give back, throws `NotCreditable`;
  a draft throws `NotPlaced`.
- **The package names the provider.** You pass none: it is
  `PaymentLedger::PROVIDER_COUPON`, a word the Ledger already translates.
- **The voucher's History stays empty.** The entry carries no `coupon`: it
  lowers the order's net, not the voucher's balance. The voucher's
  [History](admin.md#coupons) shows its takes once it is spent.
- **The voucher first.** It is saved before the entry is written. When the
  entry cannot be written, the voucher and its code are deleted again, and
  the exception goes on.
- **Run it under the lock.** Inside `OrderLock::run()`, as an edit: two
  staff members giving back at once would each see the whole sum to give.

## Paying again

A placed order that nobody has paid for can be paid again without
re-placing it: the order keeps its lines, total and reference, and a fresh
attempt starts through the gateway you pass.

```php
$outcome = $ledger->restart($order, $gateway); // PaymentRedirect, PaymentSettled or PaymentRefused
```

- **It accepts what [re-placement](orders.md#re-placement) accepts.** An
  order paid in full or in part throws `AlreadyPaid`, a canceled one
  `AlreadyCanceled`, a draft `NotPlaced`. A fully refunded order may be paid
  again.
- **A live attempt is abandoned first** ([below](#abandoning-an-attempt)),
  so the customer cannot pay it as well. If the gateway reports it paid
  meanwhile, that lands as paid and `restart()` throws `AlreadyPaid`. Its
  events go out before `pay()` is called: a listener that throws on them
  stops `restart()` there.
- **A voucher's take goes back, and is not taken again.** What a
  [voucher](#vouchers) paid toward the last attempt went back when it came
  to nothing, or goes back as the live attempt is abandoned, and `pay()`
  then charges the whole outstanding. A customer who wants the voucher used
  goes back through the basket: re-placing takes from it anew.
- **Then as a placement.** `payment_id` is cleared and the status derived
  without a current attempt, `pay()` is called and its outcome recorded
  through `start()`. A refused attempt reads `failed` and dispatches
  `PaymentFailed` again, even on an order that was failed already.
- **It redirects nowhere.** It returns what `pay()` answered: send the
  visitor to a `PaymentRedirect`'s `checkoutUrl`, or mail it.

## Paying the balance due

A paid order whose total rose since has a balance due. A **supplement** is
a payment for it, beside the order's first payment. The order keeps its
first payment, and reads `paid` throughout.

```php
$lock->run($order, function (Order $order) use ($ledger, $gateway) {
    return $ledger->startSupplement($order, $gateway); // PaymentRedirect, PaymentSettled or PaymentRefused
});
```

`startSupplement(Order $order, PaymentInterface $gateway): PaymentOutcome`
calls the gateway's `supplement($order, $cents)` for the whole balance due,
and records the outcome through `start()`.

- **The gateway must supplement.** Only a gateway that implements
  [`SupplementsPaymentInterface`](#supplement-charge-the-balance-due-optionally)
  can. Another throws `NotSupplementable`, before anything is written.
  `pay()` is never used instead: it charges what the order owes against its
  total.
- **Only a balance due.** A draft throws `NotPlaced`, a canceled order
  `AlreadyCanceled`. Any position other than BalanceDue throws
  `NoBalanceDue`: an order nobody paid for (pay it again with
  [`restart()`](#paying-again)), a partially refunded one (its balance does
  not say what is due), or one with nothing due.
- **One at a time.** Whatever payment is under way, an earlier supplement
  included, is [abandoned](#abandoning-an-attempt) first. As there, the
  ledger asks its own gateway to withdraw it, not the one you pass. If it
  turns out paid meanwhile, that money lands, and with nothing left due
  `startSupplement()` throws `NoBalanceDue`. Its events go out before
  `supplement()` is called.
- **The supplement becomes the current attempt.** `payment_id` points at
  it. So `OrderRepository::byPaymentId()` finds the order by the
  supplement's id, and no longer by the first payment's. Money on any
  attempt counts, and `getPaymentMethod()` answers the latest capture's
  method: the supplement's, once it is paid.
- **Paid stays paid.** The order reads `paid` while the supplement runs,
  when it pays, and when it comes to nothing. It fires no second `Paid`. A
  refusal, with an id or without, leaves it `paid`.
- **An earlier one still lands.** Every attempt stays findable by its
  entries, so the webhook still finds an earlier supplement. Money on it
  lands as a capture, and over-payment reads as
  [to give back](#the-balance). The ledger does not abandon the newer one
  then: a shop's `BalanceChanged` listener may call `abandon()`.
- **Run it under the lock.** Inside `OrderLock::run()`, so two requests do
  not start two supplements at once.
- **It redirects nowhere.** It returns what `supplement()` answered: send
  the visitor to a `PaymentRedirect`'s `checkoutUrl`, or mail it.

## Abandoning an attempt

`abandon($order)` ends the order's payment under way
(`Order::hasPaymentUnderWay()`: a current attempt that captured nothing, was
not abandoned, and last reported `pending`). Without one it does nothing. A
[supplement](#paying-the-balance-due) on a paid order counts: the order
keeps reading `paid`, and abandoning it moves no status.

A gateway that can withdraw a payment at its provider implements the
optional `CancelsPaymentInterface`:

```php
interface CancelsPaymentInterface
{
    public function cancel(string $paymentId): ?PaymentReport;
}
```

The ledger asks the shop's gateway (`PaymentInterface`, which the container
hands it) when it is the provider the attempt was started under, and
applies what it reports, as `apply()` would:

| `cancel()` reports              | The attempt reads                              |
| ------------------------------- | ---------------------------------------------- |
| `canceled`                      | `canceled`                                     |
| an end it reached first         | that end (`expired`, `failed`)                 |
| paid, with its capture          | `paid`: the money got there first              |
| still `pending`, or `null`      | abandoned: one `attempt_abandoned`, `canceled` |
| (the gateway has no `cancel()`) | abandoned: one `attempt_abandoned`, `canceled` |

`PaymentCanceled` fires as for any attempt that reads `canceled`. An
exception from `cancel()` (the provider could not be asked) writes nothing
and leaves the attempt live.

- **Abandoned is final for the status.** No report after it revives the
  attempt: a later `pending`, `expired` or `failed` is recorded but the
  attempt keeps reading `canceled`.
- **Money still lands.** A capture on the abandoned attempt counts as on any
  attempt. Alone it pays the order. On an order paid otherwise since (a
  restart, money received) or canceled, it reads as
  [to give back](#the-balance).

## A gateway in test mode

A gateway that can run on its provider's test environment, where no real
money moves (a Mollie `test_` key, a sandbox account), implements the
optional `TestModeInterface`:

```php
interface TestModeInterface
{
    public function isTestMode(): bool;
}
```

The package never asks it: an order paid in test mode is recorded, reads
`paid` and fires `Paid` like any other. What a test order is, is the
shop's. A shop that wants to mark its own asks the gateway each time it
starts a payment, and keeps the answer where it chooses:

```php
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Contracts\TestModeInterface;

$gateway = $app->get(PaymentInterface::class);
$inTestMode = $gateway instanceof TestModeInterface && $gateway->isTestMode();
```

- **It says how the gateway runs now.** It knows nothing of an order paid
  before the key changed, so keep the answer at the time of the payment.
- **A gateway without it is not in test mode.** `NullPayment` does not
  implement it: it moves no money either, but it is no provider's test
  environment. A shop that counts its orders as tests says so itself.

## Vouchers

A [voucher](discounts.md#vouchers) is money, so it pays the order through
the ledger rather than coming off its total. `Cart::place()` hands the
basket's voucher to `PaymentLedger::takeVoucher()` after `Created` and
before `pay()`:

```php
$ledger->takeVoucher($order, $voucher); // PaymentReport of what it paid, or null
$ledger->giveBackVouchers($order, $paymentId); // what it paid toward that attempt goes back
```

**The take.** One statement takes `min(balance, what the order owes)` off
the voucher, never below 0:
`balance = balance - LAST_INSERT_ID(LEAST(balance, ?))`. Two orders paying
with one voucher at once take turns on the row, so together they never take
more than it holds. What it took is booked as one `captured` entry under the
provider `voucher` (`PaymentLedger::PROVIDER_VOUCHER`), filed under its own
reference as payment id, with the method `store_voucher`
(`PaymentLedger::METHOD_STORE_VOUCHER`) and the voucher in `coupon`; then the
ledger recomputes. The method is not `voucher`: that is Mollie's meal and eco
vouchers, money that does come in, and `Order::getPaymentMethod()` and the
ledger screen's method column don't show the provider. An entry that cannot be written puts
the money back.

**Inside your transaction.** The take is two statements, the voucher's
`UPDATE` and the entry's `INSERT`. Run `place()` with a voucher inside your
own transaction, as you do for [placing with a coupon](discounts.md#the-quote-is-honoured):
a crash between the two then leaves neither, where on their own it could
leave the voucher's balance lowered with no entry to say where it went. The
package opens none: before dry 6, dry's `start_transaction()` would commit
yours, and `OrderLock::run()` throws inside one. Your transaction holds the
voucher's row until it commits, so a second order paying with the same
voucher waits for the first. The `coupon` column, indexed with `id`, lets a
shop check a voucher against its entries: its `value`, less its takes, plus
its give-backs and its [credits](#a-canceled-order-with-a-voucher), is its
`balance`.

| The voucher covers          | Placing                                                                                                                                                                         |
| --------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| the whole order             | Skips `pay()` and `start()`: no attempt. The take reports its payment `paid`; the order reads `paid` and `Paid` fires; placing answers `PaymentSettled` with the take's report. |
| part of it                  | `pay()` charges what is still due, `getOutstanding()`. The order reads `pending` until the gateway's money arrives.                                                             |
| nothing (empty, no voucher) | As without one.                                                                                                                                                                 |

**The give-back.** A take goes back with a `capture_reversed` entry under its
reference, which every reader takes as the capture never made: `getPaid()`,
`hasCapture()`, `getPaymentMethod()` and the rest, and the
[Ledger](admin.md#the-ledger). The entry is written first, and only the call
that wrote it puts the money back on the voucher, so the table's UNIQUE
(`provider`, `kind`, `reference`) gives a take back once, however many
requests try. `giveBackVouchers($order, $paymentId)` gives back the takes
paired with that attempt: those booked after the attempt before it started.
Without a payment id, those after the last attempt started. On an order
nobody has paid for, a take goes back by itself, in the same call that
ends its payment, so the order owes its whole total again:

- when `pay()` throws, before the exception leaves `place()`;
- when the gateway refuses, with a payment id or without one (`start()`);
- when the attempt it was taken for comes to nothing: a report says
  `failed`, `expired` or `canceled` (`apply()`, a webhook's included);
- when [abandoning](#abandoning-an-attempt) ends that attempt without
  money: abandoned, or withdrawn by the gateway;
- when the shop [cancels](#a-canceled-order) the order: only the call that
  canceled it gives back, every take that stands.

An order somebody paid for keeps its take: paid meanwhile, by the gateway or
[outside it](#money-outside-the-gateway), the voucher paid its part. A take
that paid the order whole belongs to no attempt: a supplement that comes to
nothing leaves it standing.

**Re-placing.** While its payment is under way, a voucher's take does not
stop a [re-placement](orders.md#re-placement): `isRePlaceable()` leaves it
out then. Re-placing abandons that payment first, which gives the voucher
back, then freezes the order again and takes from the basket's voucher
anew. Back from the gateway, before re-placing, the cart counts that take
as the voucher's own: it shows the voucher, `getVoucherPayment()` and
`getAmountDue()` as before placing, so re-placing charges the same. An
order paid by a voucher alone has no payment under way, and is not
re-placeable.

**Paid whole.** A take that covers the order also writes a
`status_reported` `paid` under its reference, the voucher's own report.
`Order::isPaidByVoucher()` reads it: somebody paid for that order, so it
stays `paid` once its total is raised, through a credit, a recompute or a
[supplement](#paying-the-balance-due), and stays not re-placeable. A partial take
reports nothing, so the gateway's attempt decides until its money arrives.
Given back, the take no longer counts, its report with it.

**Paying again.** [`restart()`](#paying-again) finds the take given back
already, or abandons the payment under way and so gives it back, but does
not take again: its `pay()` charges the whole outstanding. The voucher pays
again only through the basket, by re-placing.

### A canceled order with a voucher

A canceled order nobody paid for gets its voucher back from `cancel()`
itself (above). One somebody paid for keeps its takes: the money is to give
back like any other. To put a take back on the same voucher, credit it:

```php
$ledger->cancel($order);
$take = $order->getFirstCapture(); // a voucher's take: isVoucherTake()
$ledger->creditVoucher($order, $take->reference); // true; the voucher has it back
```

`creditVoucher(Order $order, string $reference): bool` writes one
`credited` entry under the provider `voucher`, with the take's reference,
amount and coupon, then puts the money back on the voucher and recomputes.
It lowers net and the balance like any [credit](#credits), dispatches
`Credited`, and leaves the status `paid`.

- **Canceled orders only.** Any other throws `Tnt\Ecommerce\NotCreditable`.
- **The whole take.** It credits what the take paid, all of it. A take given
  back already, or a reference no take of the order carries, throws. Part
  of it, or a new code, is a [`credit()`](#credits) of your own.
- **No more than was kept.** It throws when the order's net is below the
  take: money already refunded or credited would go back twice.
- **Once.** The entry is written first, unique on (`voucher`, `credited`,
  the take's reference), and only the call that wrote it puts the money
  back; crediting again answers `false`. A take credited back is never
  given back as well.
- **A row of its own.** Filed under a payment id of its own (`voucher_…`),
  so the [Ledger](admin.md#the-ledger) shows a **Credited** row beside the
  take's.

Run it, as the cancel, inside [`OrderLock::run()`](orders.md#locking-an-order):
two takes credited at once could each pass the net test alone.

## Money outside the gateway

Money the shop took itself, at the counter or by bank transfer, is recorded
as a capture under the provider `manual` (`PaymentLedger::PROVIDER_MANUAL`):

```php
$ledger->receive($order, 4500, 'cash'); // a reference is made
$ledger->receive($order, 4500, 'transfer', 'bank-2026-118'); // your own
```

`receive(Order $order, int $amount, string $method, ?string $reference = null)`
writes one `captured` entry and recomputes, so it pays the order and
dispatches as any capture does: `MoneyReceived`, then `BalanceChanged`, then
`Paid` (not on a canceled order).

- **Filed under its reference**, as a [credit](#credits) is: the order's
  `payment_id`, its current attempt, stays as it was. With no reference one
  is made (`manual_…`); with your own, receiving it twice writes nothing the
  second time.
- **The method is kept as given**, on the capture, so
  `$order->getPaymentMethod()` answers it. See
  [How it was paid](#how-it-was-paid).
- **Abandon the payment under way** when the customer should no longer pay
  it, before or after `receive()`, which leaves it open; money that still
  arrives on it reads as to give back.

## How it was paid

A report can say how the payment was paid: the provider's id for the method
(`bancontact`, `creditcard`, `ideal`, …) and, for a card, its brand
(`Mastercard`). Both are optional `PaymentReport` arguments, and both are
kept on the `captured` entry the report writes, in `method` and
`card_label`. No other kind carries them.

```php
$order->getPaymentMethod(); // 'bancontact', 'creditcard', 'free' or null
$order->getPaymentCardLabel(); // 'Mastercard' or null
$entry->getMethod(); // per capture
$entry->getCardLabel();
```

- **The order answers its latest capture.** That is one method per paid
  order, which is what an invoice or an accounting export prints. An order
  with captures on several attempts (a late payment of a superseded one)
  answers the latest. Walk `getPaymentEntries()` for each capture's own.
- **A refund changes nothing.** Money goes back the way it came, so a
  refunded order still says how it was paid.
- **Written once, with the capture.** The ledger is append-only. A later
  report naming another method for a capture already written does not touch
  it.
- **A free order reads `free`** (`Order::PAYMENT_METHOD_FREE`). Nothing
  stores the word: a latest capture of €0 that carries no method is a free
  order settled without a provider, whichever gateway settled it. A capture
  with money and no method reads `null`.
- **`null` means not known.** A gateway that reports no method, and every
  order captured before the columns existed. There is no backfill.

The method is the provider's own vocabulary, unchecked. The admin's
[Ledger](admin.md#the-ledger) shows its
[word](#translating-the-packages-words), with the card's brand
(`Terminal (Mastercard)`).

## Deriving the status

`payment_status` is derived from the entries by `PaymentLedger` after every
write. There is no setter. The rule is checked top to bottom, and the first
row that matches decides:

| Entries say                                                                                                                                        | Status                                                                                     |
| -------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------ |
| A capture, and net ≥ the order's total                                                                                                             | `paid`                                                                                     |
| A current attempt that captured nothing of its own, and nobody has paid for the order: no capture, or money captured and every cent of it returned | `canceled` once it was abandoned, else that attempt's last reported status, else `pending` |
| Otherwise money decides: nothing captured, or a voucher's partial take alone                                                                       | `pending`                                                                                  |
| ...paid > 0 and paid − returned ≤ 0                                                                                                                | `refunded`                                                                                 |
| ...returned > 0                                                                                                                                    | `partially_refunded`                                                                       |
| ...anything else                                                                                                                                   | `paid`                                                                                     |

The first row covers a free order: a €0 capture keeps net 0 ≥ total 0, so the
order is paid. The second row covers a re-placed order waiting on its new
attempt. The old attempts' money still counts toward the figures, but it does
not describe an order that is waiting to be paid again. A fully refunded order
that is re-placed reads `pending` (or whatever its new attempt reports). Once
it pays again it reads `paid`, not `partially_refunded`, because net covers
the total.

"Nobody has paid for it" is the money test
[re-placement](orders.md#re-placement) reads, `Order::isPaidFor()`: paid
less returned, not net, so a credit never makes an order unpaid. Here it
leaves out a [voucher's](#vouchers) takes: voucher money short of the total
is no payment, before the gateway's attempt starts and while it runs, so it
never reads `paid` on its own, nor dispatches `Paid`. A take that paid the
order whole reported it `paid`, and counts (`Order::isPaidByVoucher()`).
Once somebody has paid,
money decides whatever the current attempt says. An order paid around its
attempt (the link expired, the customer paid cash) whose total is then
raised stays `paid` when a later report, a credit or part of the difference
recomputes it; a new attempt for the difference (a supplement) leaves it `paid`
while it runs and when it pays. Neither moves the status, so neither fires
`PaymentExpired` or a second `Paid`.

Which figures each row reads matters once an order is
[credited](#credits) or its total changes after payment:

| Row                  | Reads                                     | So                                                              |
| -------------------- | ----------------------------------------- | --------------------------------------------------------------- |
| `paid` in full       | net (paid − returned − credited) vs total | a credit matching a lowered total keeps the order paid          |
| `refunded`/`partial` | paid and returned only                    | a credit is never a refund, however large                       |
| never                | the stored balance                        | a total raised after payment leaves the order `paid`, and owing |

The ledger dispatches the matching event — `Paid` for `paid`,
`PaymentFailed` for `failed` and so on, nothing for `pending` — **only when
the derived status changes**. Before it go `MoneyReceived` for every capture
the call wrote, `Credited` for a credit, and `BalanceChanged` when the
balance moved. The events, their parent
`PaymentCameToNothing`, and when they go out — at once, or after an
[`OrderLock`](orders.md#locking-an-order)'s commit — are in
[Events](events.md#the-order-events). `BalanceChanged`'s `before` is the
balance on the order the caller holds, so it is exact only inside the lock;
a stale copy outside it can report a wrong `before`, or a move another
request already reported.

Several things follow from the rule, and none of them needs a transition
guard:

- **A late `expired` after a capture leaves the order `paid`.** The report is
  recorded and the money outranks it.
- **A replayed report changes nothing and dispatches nothing.** That holds
  when two requests settle the same report at once, too: a provider's return
  and its webhook usually arrive together. The status moves with a
  conditional update — only while the column still holds what the request
  read — and only the request whose update moved it dispatches.
- **A failed attempt is no dead end.** Without money, the latest report
  decides.
- **A superseded attempt still counts.** A customer who abandons the first
  checkout and pays it after a re-placement has paid, as long as the capture
  covers the total. The webhook resolves through the ledger, and the capture
  lands on the order.

Read it back through the enum:

```php
use Tnt\Ecommerce\Payment\PaymentStatus;

$order->getPaymentStatus() === PaymentStatus::Paid;
```

`getPaymentStatus()` reads anything it cannot parse as `Pending`. That includes
the empty string on orders from before the lifecycle existed. Pending is the
one status that claims nothing. This is the **payment's** state, not a
fulfillment status.

### The two kinds of refund

A refund is not one thing. A shop that gives €1 back on a €100 order has not
undone that order. One that gives the whole €100 back has. The ledger tells
them apart by the amounts, so no gateway has to:

- **`partially_refunded`**: some of the money went back, and the order is
  still an order somebody paid for. It is not re-placeable, exactly as `paid`
  is not.
- **`refunded`**: every cent captured went back. Nobody has paid for that order
  any more, so it **is** re-placeable.

## Paid releases the cart

Placing an order deliberately leaves the cart standing. With an asynchronous
gateway, a failed or canceled payment must bring the visitor back to a basket
that is still there. The basket is finally spent at `Paid`, so the package
follows the [cart→order link](cart.md#the-cart-order-link) and
**soft-deletes** the cart: `ecommerce_cart.deleted = time()`, found through
`CartRepository::byOrder()`. The row survives with its order link intact, for
provenance. Both storages treat it as absent from then on, so the payer's next
visit starts an empty cart. After [an edit](orders.md#the-customers-basket)
the cart is already released, and this release is a no-op. The same `Paid`
also redeems the order's coupon
([Discounts](discounts.md)).

Those are the package's only reactions, and they are not listeners: the
event sender runs them before any listener, whatever order the service
providers were registered in, so a shop's `Paid` listener finds the coupon
redeemed and the cart released. See [Events](events.md#in-what-order).
`Paid` fires from the ledger, once per change to `paid`. A synchronous shop
that still calls `$cart->clear()` after checkout keeps working, because the
hard delete just gets there first.

## Writing a gateway

`PaymentInterface` is all a synchronous gateway needs. `NullPayment` is the
worked example. A real, asynchronous provider also implements the webhook
half:

```php
interface PaymentGatewayInterface extends PaymentInterface
{
    public function reportOf(string $paymentId): PaymentReport;
}
```

Set it the usual way, with `'payment' => \Tnt\Mollie\MolliePayment::class`,
and the provider binds it under both names.

### pay(): create the payment and say so

```php
public function provider(): string
{
    return 'mollie';
}

public function pay(OrderInterface $order): PaymentOutcome
{
    // Only the package's Order can hold a voucher's take: any other owes its total.
    $due = $order instanceof Order ? $order->getOutstanding() : $order->getTotal();

    try {
        $payment = $this->provider->createPayment([
            'amount' => Money::toDecimal($due), // cents -> '12.50'
            // description, return URL, webhook URL: yours, from config
        ]);
    } catch (ProviderRejected $e) {
        return new PaymentRefused();
    }

    return new PaymentRedirect($payment->id, $payment->checkoutUrl);
}
```

- **Write nothing and redirect nowhere.** The package records the attempt,
  points `payment_id` at it and sends the visitor. A re-placement calls
  `pay()` again, and the new attempt becomes current while the old one's
  entries stay.
- **Charge what is still due.** `getOutstanding()`, not `getTotal()`: a
  [voucher](#vouchers) may have paid part of the order before `pay()`.
  `getOutstanding()` is on the package's `Order`, not on `OrderInterface`.
  Only that model can hold a voucher's take, so an order of another class
  owes its total, as `NullPayment` charges it.
- **Amounts come from `Money::toDecimal()`.** The order's money is integer
  cents, and providers want `'12.50'` strings. Do not divide by 100.
- **A refusal is an outcome.** Swallowing it would leave the order pending
  forever, with nobody on the way to pay it.

### reportOf(): tell the whole story, every time

When the provider announces a change, the package's `PaymentWebhook` finds the
order through the ledger (`provider` + `payment_id`, on any attempt). It then
asks the gateway for a report and, under the order's
[lock](orders.md#locking-an-order), hands it to `PaymentLedger::apply()` with
the order as read under the lock. The gateway is asked before the lock is
taken, so the row is never held while the provider answers. When no attempt
carries the posted id, a gateway that implements `ResolvesPaymentIdInterface`
is asked what id the attempt is filed under; see
[resolvePaymentId()](#resolvepaymentid-translate-a-posted-id-optionally).
Interrogate the provider's API, and never trust the webhook body:

```php
public function reportOf(string $paymentId): PaymentReport
{
    $payment = $this->provider->getPayment($paymentId);
    $movements = [];

    if ($payment->isPaid()) {
        $movements[] = new Movement(
            EntryKind::Captured,
            $payment->id,
            Money::fromDecimal($payment->amount)
        );
    }

    foreach ($payment->refunds() as $refund) {
        // Only once the refund can no longer be canceled.
        $movements[] = new Movement(
            EntryKind::Refunded,
            $refund->id,
            Money::fromDecimal($refund->amount)
        );
    }

    return new PaymentReport(
        $paymentId,
        $this->statusFor($payment),
        $movements,
        method: $payment->method, // optional: how it was paid
        cardLabel: $payment->details->cardLabel ?? null // optional: a card's brand
    );
}
```

- **Report everything, every time.** Every movement the provider knows of,
  each under the provider's own id. The ledger writes only what is new, so a
  full report is always safe to repeat.
- **A paid report carries its capture.** Money is what makes an order paid.
  A `paid` status with no `captured` movement reads as a reported status, not
  as money.
- **Report a refund only once it is final.** A refund the provider can still
  cancel is not money returned yet. A `*_reversed` movement is written only if
  its counterpart is already in the ledger.
- **Map the provider's vocabulary onto `PaymentStatus`.** `Pending` is the
  honest answer for a payment still open.
- **Say how it was paid, if the provider knows.** `method` and `cardLabel`
  are optional; a gateway that leaves them out still works, and its orders
  read no method. See [How it was paid](#how-it-was-paid).

### cancel(): withdraw a payment, optionally

Implement `CancelsPaymentInterface` when the provider can withdraw an open
payment, so [abandoning](#abandoning-an-attempt) it really stops it taking
money. Cancel it at the provider and report it as `reportOf()` would,
including a capture when it was paid first. Return `null` when the provider
says nothing; throw when it cannot be asked.

### supplement(): charge the balance due, optionally

Implement `SupplementsPaymentInterface` when the shop asks for the balance
due of an edited order ([Paying the balance due](#paying-the-balance-due)):

```php
interface SupplementsPaymentInterface
{
    public function supplement(
        OrderInterface $order,
        int $cents
    ): PaymentOutcome;
}
```

Create a new payment of `$cents` at the provider and answer as `pay()`
does. The ledger records it as a new attempt under its id, so the webhook
finds it as any other. `NullPayment` settles it on the spot.

A payment link works too. The attempt is then filed under the link's id, and
the payment made through it posts an id of its own. Also implement
`ResolvesPaymentIdInterface`, so the webhook can find the link's attempt.

### resolvePaymentId(): translate a posted id, optionally

Implement `ResolvesPaymentIdInterface` when the provider can post the webhook
an id that no attempt carries. Mollie does this for a payment made through a
payment link: it posts the payment's `tr_` id, while the attempt is filed
under the link's `pl_` id.

```php
interface ResolvesPaymentIdInterface
{
    public function resolvePaymentId(string $paymentId): string;
}
```

Return the id the attempt is filed under. Return the posted id unchanged
when it is no alias, and when the provider does not know it. Throw when the
provider cannot be asked.

The webhook asks only when the ledger knows nothing of the posted id, so an
id it knows costs no extra provider call. When the translated id has an
attempt, the webhook goes on as for a known id: `reportOf()` and the entries
get the translated id. Otherwise it records the posted id as unknown and
throws `UnknownPayment`, the 404. An exception from `resolvePaymentId()` escapes, so
the provider retries; nothing is written.

### isTestMode(): say it runs on test, optionally

Implement `TestModeInterface` when the provider has a test environment, so a
shop can [tell its test orders apart](#a-gateway-in-test-mode). Answer from
what the gateway runs on, e.g. the configured key, without asking the
provider: a shop may ask on every placement.

### What the project wires

The package is route-agnostic, so a project on an asynchronous gateway
registers one webhook route and points it at the handler:

```php
// The provider POSTs its payment id; hand it to the package.
'payment-webhook/' => function ($request) use ($app) {
    $app->get(\Tnt\Ecommerce\Payment\PaymentWebhook::class)->handle(
        $request->post->string('id')
    );
},
```

Take the handler from the container, as above: that is how it gets the
container's `OrderLock`. One built by hand without it applies the report
unlocked. Before dry 6, call `handle()` outside a transaction of your own:
the lock [refuses to start inside one](orders.md#locking-an-order), and
throws. On dry 6 it runs inside yours, and the row stays locked until you
commit. A
subclass that overrides the constructor passes the lock on to the parent's,
or its webhook runs unlocked too.

`handle()` throws `UnknownPayment` when no attempt carries the id, after
recording one `unknown_payment` entry. With a gateway that translates ids
([resolvePaymentId()](#resolvepaymentid-translate-a-posted-id-optionally)), that is when
neither the posted id nor its translation has an attempt; the entry names the
posted id. Answer the provider with a 404 and let it retry or give up. Swallowing the exception would tell a provider posting
garbage that all is well.

The **return page**, where the provider sends the visitor back, reads the
order's own state and nothing else. The webhook may or may not have arrived
first, so the page asks `getPaymentStatus()`. `Paid` gets a thank-you,
`Pending` gets "we are confirming your payment", and a failed, canceled or
expired attempt offers the still-standing cart again
([re-placement](orders.md#re-placement)). Never conclude anything from query
parameters. The visitor's return proves only that they came back.

## Available gateways

- **Mollie**: `dry-mollie`, https://github.com/TallieuTallieu/dry-mollie.
  Since 6.0 it implements the ledger contract above. It now requires
  `dry-ecommerce ^3.35`. A supplement through a payment link also needs the
  release that adds `ResolvesPaymentIdInterface`.

## See also

- [Orders](orders.md): what an order looks like when `pay()` receives it,
  and its money figures
- [Discounts](discounts.md): why redemption hangs off `Paid`
- [Events](events.md): when the payment events go out, and in what order
- [Admin](admin.md): the read-only Ledger screen
