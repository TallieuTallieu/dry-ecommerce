# A supplement is an attempt on the order

A paid order whose total rose has a balance due, and the shop wants the
customer to pay it. We start that payment, a supplement, as one more
attempt on the order: `startSupplement()` records it through `start()`,
and the order's `payment_id` moves to it. The ledger already finds every
attempt by its entries, so the webhook finds an earlier supplement as well
as the newest, and money on any of them counts. Nothing new is stored: no
column on the order and no table of supplements. One is live at a time:
whatever is under way is abandoned first.

## Considered options

- A column per supplement, or a table of them: a project column the
  webhook would have to know, for what the entries already hold.
- Keep `payment_id` on the first payment: `abandon()` and
  `hasPaymentUnderWay()` read the current attempt, so a supplement could be
  neither withdrawn nor seen as under way, and an edit would not be
  refused while one runs.
- Charge it through `pay()`: pay() charges what the order owes against its
  total, and a gateway may build its payment from the order's lines. A
  gateway opts in with `SupplementsPaymentInterface`; none falls back.

## Consequences

- `OrderRepository::byPaymentId()` finds the order by the supplement's id,
  no longer by the first payment's.
- `getPaymentMethod()` answers the latest capture's method: the
  supplement's, once it is paid.
- Money on an older open checkout still lands, and an over-payment reads
  as to give back. The ledger does not abandon the newer supplement then;
  a shop's `BalanceChanged` listener may.
