# The cancel belongs to the payment ledger

A canceled order owes nothing, so canceling rewrites its balance, and only
`PaymentLedger` writes the balance. We put the cancel on
`PaymentLedger::cancel()` rather than on the order or an `OrderService`: one
compare-and-set UPDATE writes the state and the balance together, and only
the call that changed the row dispatches `Canceled`. A cancel that needed a
second `rebalance()` call — the pattern for an edited total — would leave a
canceled order owing its total when that call is forgotten or the request
dies between the two, and its money to give back would be on no list. For
the same reason the ledger dispatches no `Paid` for a canceled order: `Paid`
means "bought, go fulfil it", which a canceled order never is, and leaving
that to every listener would fail silently.

## Considered options

- `Order::cancel()` or an `OrderService`, then `$ledger->rebalance()`:
  matches how an edited total is recorded, but two calls can be half done.
- `Order::cancel()` calling the ledger itself: a model depending on a
  service.

## Consequences

- `PaymentLedger` writes `state` as well as money columns. A future
  lifecycle step that touches the balance belongs here too; one that does
  not (stock, fulfilment) is the project's, after the call.
- Edited totals still take two calls; they could follow this pattern later.
  `retotal()` now does so for the package's own edit: one write of the totals
  and the balance. A project's own totals still use `rebalance()`.
- Since 2026-12-18 a cancel can also give a voucher's take back. On an order
  nobody paid for, the call that canceled it writes a second time: the
  give-back's entry, the voucher's balance and the balance again. The state
  and the balance still land in the one UPDATE first, and only that call
  gives back. Run it inside `OrderLock::run()`, one transaction, so a crash
  between the two writes leaves neither.
