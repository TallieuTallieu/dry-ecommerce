<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Order;

use Closure;
use Oak\Contracts\Logger\LoggerInterface;
use Throwable;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Events\Order\BalanceChanged;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Events\Order\Created;
use Tnt\Ecommerce\Events\Order\Credited;
use Tnt\Ecommerce\Events\Order\MoneyReceived;
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderLogEntry;
use Tnt\Ecommerce\ReservedLogKind;

/**
 * An order's log: a line per order event of the package, once
 * `ecommerce.order_log` is on, and the shop's own lines. The package's
 * lines are written when {@see \Tnt\Ecommerce\Events\OrderEvents} receives
 * the event, so inside {@see OrderLock::run()} they commit or roll back
 * with the change. Writing never throws: a line that cannot be written is
 * reported to oak's logger and the change carries on. A container
 * singleton. See docs/order-log.md.
 */
class OrderLog
{
    /**
     * Who is acting, for a line that is not told.
     *
     * @var (Closure(): ?string)|null
     */
    private static ?Closure $actor = null;

    /**
     * @param bool $enabled Whether the package writes its own lines:
     *                      `ecommerce.order_log`.
     * @param LoggerInterface|(Closure(): ?LoggerInterface)|null $logger
     *        Where a line that cannot be written is reported, or what
     *        builds it then; PHP's error log without one.
     */
    public function __construct(
        private readonly bool $enabled = false,
        private readonly LoggerInterface|Closure|null $logger = null
    ) {}

    /**
     * Name who is acting for every line not told who: a signed-in staff
     * member, say. Null unsets it.
     *
     * @param (callable(): ?string)|null $actor
     * @return void
     */
    public static function actor(?callable $actor): void
    {
        self::$actor = $actor === null ? null : $actor(...);
    }

    /**
     * The package's line for an order event, when the log is on. An event
     * that is not the package's, or an order without a row, writes nothing.
     *
     * @param OrderEvent $event
     * @return void
     */
    public function record(OrderEvent $event): void
    {
        $kind = OrderLogKind::of($event);
        $order = $event->getOrder();

        if (
            !$this->enabled ||
            $kind === null ||
            !($order instanceof Order) ||
            $order->id === null
        ) {
            return;
        }

        try {
            $line = self::line($order, $kind->value);
            $by = null;

            if ($event instanceof Created) {
                $line->amount = $order->getTotal();
            } elseif (
                $event instanceof MoneyReceived ||
                $event instanceof Credited
            ) {
                $line->amount = $event->getEntry()->getAmount();
                $line->entry = $event->getEntry();
            } elseif ($event instanceof BalanceChanged) {
                $line->amount = $event->getAfter();
                $line->data = (string) json_encode([
                    'before' => $event->getBefore(),
                ]);
            } elseif ($event instanceof Canceled) {
                $line->reason = $event->getReason();
                $by = $event->getBy();
            }

            $line->by = self::by($by);
            $this->save($line);
        } catch (Throwable $error) {
            $this->report($error, $order, $kind->value);
        }
    }

    /**
     * A line of the shop's own, in its own words, whether or not the
     * package's lines are on. Never throws for the write: a failure is
     * reported and answers false.
     *
     * @param Order $order
     * @param string $kind The shop's own word, `mail` say.
     * @param string $text What happened, as the admin shows it.
     * @param string|null $by Who; the {@see actor()} when null.
     * @param string|null $reason Why.
     * @return bool Whether the line was written.
     *
     * @throws ReservedLogKind When $kind is one of the package's own.
     */
    public function write(
        Order $order,
        string $kind,
        string $text,
        ?string $by = null,
        ?string $reason = null
    ): bool {
        $reserved = OrderLogKind::tryFrom($kind);

        if ($reserved !== null) {
            throw ReservedLogKind::of($reserved);
        }

        try {
            $line = self::line($order, $kind);
            $line->text = $text;
            $line->reason = $reason;
            $line->by = self::by($by);
            $this->save($line);
        } catch (Throwable $error) {
            $this->report($error, $order, $kind);

            return false;
        }

        return true;
    }

    /**
     * The order's lines, oldest first.
     *
     * @param Order $order
     * @return list<OrderLogEntry>
     */
    public function of(Order $order): array
    {
        $lines = [];

        foreach (
            OrderLogEntry::all(
                'WHERE `order` = ? ORDER BY `id`',
                (int) $order->id
            )
            as $line
        ) {
            if ($line instanceof OrderLogEntry) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * Insert the line. A test seam like
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::write()}.
     *
     * @param OrderLogEntry $line
     * @return void
     */
    protected function save(OrderLogEntry $line): void
    {
        $line->save();
    }

    /**
     * @param Order $order
     * @param string $kind
     * @return OrderLogEntry
     */
    private static function line(Order $order, string $kind): OrderLogEntry
    {
        $line = new OrderLogEntry();
        $line->created = Clock::time();
        $line->order = $order;
        $line->kind = $kind;

        return $line;
    }

    /**
     * Who: $by, else the actor; cut to the 255 characters `by` holds, as
     * strict MySQL refuses a longer one with the line.
     *
     * @param string|null $by
     * @return string|null
     */
    private static function by(?string $by): ?string
    {
        $by ??= self::$actor === null ? null : (self::$actor)();

        return $by === null ? null : mb_substr($by, 0, 255);
    }

    /**
     * @param Throwable $error
     * @param Order $order
     * @param string $kind
     * @return void
     */
    private function report(Throwable $error, Order $order, string $kind): void
    {
        $message = sprintf(
            "Order log: could not write '%s' for order %s: %s",
            $kind,
            (string) $order->id,
            $error->getMessage()
        );

        try {
            $logger =
                $this->logger instanceof Closure
                    ? ($this->logger)()
                    : $this->logger;

            if ($logger !== null) {
                $logger->log($message);

                return;
            }
        } catch (Throwable) {
            // A logger that fails, or cannot be built, falls back to PHP's.
        }

        error_log($message);
    }
}
