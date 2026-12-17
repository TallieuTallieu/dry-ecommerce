# Events after commit; the package's reactions first

A listener that hears an order event acts on it: it mails the customer,
books a slot, tells a warehouse. Inside `OrderLock::run()` the events went
out before the commit, so a listener could act on a change that was then
rolled back, and a mail could promise an order the database never held.
And the package's own reactions to `Paid` (redeem the coupon, release the
cart) were oak listeners like any other, so a shop's listener registered
earlier ran first and found the coupon unredeemed.

We send every order event through one sender, `OrderEvents`, a container
singleton. Inside the outermost `OrderLock::run()` it keeps the events and
sends them after the commit, once the lock is let go; a rollback drops them.
Outside a lock each of the package's writes is saved on its own, so its
event goes out right after it, as before. Sending runs the package's
reactions first, then dispatches the event object to oak, so a listener on
a parent class (`PaymentCameToNothing`, `OrderEvent`) hears it too.

## Considered options

- An after-commit hook in dry's connection: dry has none, and the package's
  only transaction is `OrderLock`'s.
- Queue outside a lock too, until the end of the request: `Created` would no
  longer go out before `pay()`, and a request that exits on a redirect
  would never send.
- Keep the reactions as listeners, registered first: their place would
  depend on the order a project registers its service providers in.

## Consequences

- A listener that throws after the commit cannot roll the change back. The
  remaining events still go out, then its throwable leaves `run()`.
- A `PaymentLedger` or `Cart` built by hand with `new` takes the booted
  app's sender. A ledger given a dispatcher that is not the app's own, or
  built where no app booted the package, dispatches at once to that
  dispatcher alone, without the reactions.
- A transaction a project opens itself does not hold the events back; only
  `OrderLock` does.
