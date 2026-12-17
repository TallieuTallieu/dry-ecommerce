# The order log is written at dispatch, and never throws

A shop's staff read an order's log to learn what happened to it, and a
line that says "paid" for a change that was rolled back is worse than no
line. Since [ADR 0002](0002-events-after-commit-the-packages-reactions-first.md)
the order events go out after the lock's commit, so a listener can no
longer write in the change's transaction. We write the package's line when
`OrderEvents` receives the event, before it keeps or sends it: inside
`OrderLock::run()` the line commits or rolls back with the change, and
outside a lock it is written at once, like the change. Writing never
throws: a failure goes to oak's logger, else PHP's error log, and the
change carries on — the log records the order and must not take it down.

The table is always created by a revision, and `ecommerce.order_log`
(default off) turns the package's lines on: a shop that keeps its own log
loses nothing, and turning the lines on needs no migration. The lines keep
facts (a kind, an amount, the ledger entry, a balance's before) and are
worded when read, in the reader's language. A shop's own lines are stored
as their text, and may not take the package's kinds.

## Considered options

- A reaction run when the event goes out, after the commit: a crash
  between the commit and the send loses the line, and the line is written
  in a transaction of its own.
- An oak listener on `OrderEvent`: the same, and its place among the
  shop's listeners would depend on the order of the service providers.
- A separate migrator that creates the table only when the log is on:
  a shop that turns it on later has to migrate again, and a shop's own
  lines have no table.

## Consequences

- A line is written before any listener hears the event: a listener can
  read it.
- A failed line is a gap in the log, not a failed request. A failure that
  ends the transaction itself, a deadlock, still fails the change, as it
  would without the log.
- Only `OrderEvents` built by the container writes lines. A ledger given a
  dispatcher of its own, or built where no app booted the package, writes
  none, as it runs none of the package's reactions.
- `by` is free text: a deleted account leaves its name on the line.
