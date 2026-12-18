<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Model;

use dry\orm\Model;
use Tnt\Ecommerce\I18n\Translations;
use Tnt\Ecommerce\Money;
use Tnt\Ecommerce\Order\OrderLogKind;

/**
 * One line of the order log, `ecommerce_order_log`. Append-only: written by
 * {@see \Tnt\Ecommerce\Order\OrderLog}, never updated. The package's lines
 * keep facts and are worded when read; a shop's own keep their text. See
 * docs/order-log.md.
 *
 * @property int|null $id
 * @property int $created
 * @property Order|null $order
 * @property string $kind
 * @property int|null $amount
 * @property PaymentEntry|null $entry
 * @property string|null $text
 * @property string|null $reason
 * @property string|null $by
 * @property string|null $data
 */
class OrderLogEntry extends Model
{
    const TABLE = 'ecommerce_order_log';

    /**
     * @var array<string, string>
     */
    public static $special_fields = [
        'order' => Order::class,
        'entry' => PaymentEntry::class,
    ];

    /**
     * The package's kind, or null on a shop's own line.
     *
     * @return OrderLogKind|null
     */
    public function getKind(): ?OrderLogKind
    {
        return OrderLogKind::tryFrom($this->kind);
    }

    /**
     * What the line says, in the request's language: a package line's
     * words ("Received € 20,00", "Balance € 20,00 → € 0,00"), or a shop
     * line's own text.
     *
     * @return string
     */
    public function describe(): string
    {
        $kind = $this->getKind();

        if ($kind === null) {
            return (string) ($this->text ?? $this->kind);
        }

        $values = match ($kind) {
            OrderLogKind::Placed,
            OrderLogKind::RePlaced,
            OrderLogKind::MoneyReceived,
            OrderLogKind::Credited
                => [Money::format((int) $this->amount)],
            OrderLogKind::BalanceChanged => [
                Money::format($this->before()),
                Money::format((int) $this->amount),
            ],
            default => [],
        };

        return Translations::word(
            'ecommerce_order_log_' . $kind->value,
            $kind->value,
            null,
            ...$values
        );
    }

    /**
     * A balance line's balance before, in cents; 0 on any other line.
     *
     * @return int
     */
    private function before(): int
    {
        $data = json_decode((string) $this->data, true);

        return is_array($data) && is_int($data['before'] ?? null)
            ? $data['before']
            : 0;
    }
}
