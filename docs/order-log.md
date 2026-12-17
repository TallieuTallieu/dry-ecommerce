# Order log

What happened to an order, a line at a time: placed, money in, paid,
canceled, and the shop's own lines beside them, each with when and who.

## Turning it on

The table, `ecommerce_order_log`, is always created by the migrations. The
package writes its own lines only once a shop turns them on in
`config/ecommerce.php`:

```php
return [
    'order_log' => true,
];
```

Only `true` turns them on; unset or anything else, the package writes none.
A shop's [own lines](#a-shops-own-lines) are written either way.

## The package's lines

One line per [order event](events.md#the-order-events), written as
`OrderEvents` receives it:

| Kind                         | Event                      | Keeps                                         |
| ---------------------------- | -------------------------- | --------------------------------------------- |
| `placed`                     | `Created`                  | `amount`: the order's total                   |
| `re_placed`                  | `Created`, `isRePlaced()`  | `amount`: the order's total                   |
| `money_received`             | `MoneyReceived`            | `amount` and `entry`: the capture             |
| `credited`                   | `Credited`                 | `amount` and `entry`: the credit              |
| `balance_changed`            | `BalanceChanged`           | `amount`: the balance after; `data`: `before` |
| `paid`                       | `Paid`                     |                                               |
| `payment_failed`             | `PaymentFailed`            |                                               |
| `payment_canceled`           | `PaymentCanceled`          |                                               |
| `payment_expired`            | `PaymentExpired`           |                                               |
| `payment_refunded`           | `PaymentRefunded`          |                                               |
| `payment_partially_refunded` | `PaymentPartiallyRefunded` |                                               |
| `canceled`                   | `Canceled`                 | `reason` and `by`: `getReason()`, `getBy()`   |

The kinds are `Tnt\Ecommerce\Order\OrderLogKind`. Amounts are cents. An
event of the shop's own, and an order with no row yet, write nothing.

**When.** At dispatch, not when the event goes out. Inside
[`OrderLock::run()`](orders.md#locking-an-order) the line is written in the
lock's transaction: it commits with the change, and a rollback takes it
with the change. Outside a lock it is written at once, like the change
before it. So a line is there before any listener hears the event.

**Never throws.** A line that cannot be written — a missing table, a
foreign key, a resolver that throws — is reported to oak's
`Oak\Contracts\Logger\LoggerInterface` when the container has one, else to
PHP's `error_log()`, and the change carries on: the log never takes an
order change down. The logger is built only to report, so one that cannot
be built falls back to `error_log()` too. MySQL undoes a failed statement alone, so the lock's
transaction still commits.

## Who

Every line has a free-text `by`. `Canceled`'s line takes the event's
`getBy()`. Any other line, and a cancel without one, asks the actor, a
resolver a project registers once per request:

```php
use Tnt\Ecommerce\Order\OrderLog;

// The signed-in staff member's name, or null for the customer.
OrderLog::actor(static fn(): ?string => $staff->current()?->name);
```

`OrderLog::actor(null)` unsets it. Without one, `by` is empty: the
customer, a webhook, the site. `by` holds 255 characters; a longer one is
cut to fit.

## A shop's own lines

A shop writes what the package cannot know, a mail sent or a rule set
aside, through the container's `OrderLog`:

```php
$log = $app->get(\Tnt\Ecommerce\Order\OrderLog::class);

$log->write($order, 'mail', 'Confirmation sent to jan@example.com');
$log->write(
    $order,
    'overrule',
    'Delivered on a closed day',
    'Els',
    'Customer asked'
);
```

`write(Order $order, string $kind, string $text, ?string $by = null, ?string $reason = null): bool`:

- **Its own words.** `$text` is kept as written and shown as it is: the
  shop words it, in the language it wants.
- **Its own kinds.** Any word up to 64 characters except the package's:
  one of `OrderLogKind` throws `Tnt\Ecommerce\ReservedLogKind`.
- **Who.** `$by`, else the actor.
- **Never throws for the write.** A failure is reported, as above, and
  answers `false`.

`$log->of($order)` answers the order's lines, oldest first, as
`Tnt\Ecommerce\Model\OrderLogEntry`. `describe()` words one: the package's
in the request's language, a shop's its text.

## On the order

`Tnt\Ecommerce\Admin\OrderLogManager::onOrder()` inlines the log on the
shop's own order page: when, what and who, oldest first, with a line's
reason under what it says. Read-only, like the
[Ledger](admin.md#the-ledger): no create, edit or delete.

```php
use Tnt\Ecommerce\Admin\OrderLogManager;

$this->add_subpage(
    action\SubPage::create('log', 'Log', [
        OrderLogManager::onOrder()->set_title('Log'),
    ])
);
```

## Its words

Read when the line is shown, not when it is written, through the same chain
as the [payment words](payment.md#translating-the-packages-words):
English, Dutch and French in the package, overridden by the project's own
file.

| Key                                | Words                                             |
| ---------------------------------- | ------------------------------------------------- |
| `ecommerce_order_log_<kind>`       | a package line: `placed` reads "Placed, total %s" |
| `ecommerce_order_log_<word>`       | the screen's `title`, `singular`, `plural`        |
| `ecommerce_order_log_column_<col>` | the headers: `when`, `what`, `by`                 |

`balance_changed` takes the balance before and after for its two `%s`; the
money lines their amount.

## Testing

`Tests\Support\InMemoryOrderLog` in this package's own tests is the real
log over an in-memory write; a shop's test can do the same by overriding
`save()`, the one write.

## See also

- [Events](events.md): the events the lines stand for
- [ADR 0003](adr/0003-the-order-log-is-written-at-dispatch.md)
