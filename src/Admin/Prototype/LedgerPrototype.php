<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin\Prototype;

use dry\admin\component\StringView;
use dry\admin\Module;
use dry\admin\Portal;
use dry\orm\component\InlineManager;
use Tnt\Ecommerce\Admin\LedgerManager;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Money;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\PaymentDashboard;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\Repository\PaymentEntryRepository;

/**
 * PROTOTYPE — throwaway. Three ledger layouts beside the current one,
 * switched by a floating bar (or ← →). The choice is kept in the
 * `ledger_prototype` cookie, so an order's Payments page follows it.
 * Question: what should the ledger look like?
 */
final class LedgerPrototype
{
    public const VARIANTS = [
        'ledger' => 'Now — current ledger',
        'ledger-a' => 'A — One line per payment',
        'ledger-b' => 'B — Day book',
        'ledger-c' => 'C — Statement per order',
    ];

    public const MONEY_KINDS = [
        'captured',
        'refunded',
        'refund_reversed',
        'chargeback',
        'chargeback_reversed',
        'credited',
    ];

    /** Where an order's page lives; the project would register this. */
    public static ?\Closure $orderUrl = null;

    private static bool $barShown = false;

    /** @var array<string, list<PaymentEntry>> */
    private static array $payments = [];

    public static function portal(): Portal
    {
        $now = new LedgerManager();
        $now->index->add_component(self::barColumn('ledger'));

        return new Portal(
            'payments',
            'Payments',
            [$now, new LedgerVariantA(), new LedgerVariantB(), new LedgerVariantC()],
            ['icon' => Module::ICON_CURRENCY]
        );
    }

    public static function chosen(): string
    {
        $chosen = $_COOKIE['ledger_prototype'] ?? 'ledger';

        return isset(self::VARIANTS[$chosen]) ? $chosen : 'ledger';
    }

    public static function onOrder(): InlineManager
    {
        $manager = match (self::chosen()) {
            'ledger-a' => new LedgerVariantA(true),
            'ledger-b' => new LedgerVariantB(true),
            'ledger-c' => new LedgerVariantC(true),
            default => null,
        };

        if ($manager === null) {
            $inline = LedgerManager::onOrder();
            $inline->manager_to_inline->index->add_component(self::barColumn('ledger'));

            return $inline;
        }

        return InlineManager::create($manager)->set_foreign_key('order');
    }

    public static function barColumn(string $current): StringView
    {
        return StringView::create('id', [
            'header' => '',
            'value' => static fn(): string => self::bar($current),
        ])->set_html();
    }

    /** The floating switcher, drawn once per response. */
    public static function bar(string $current): string
    {
        if (self::$barShown) {
            return '';
        }
        self::$barShown = true;

        $keys = json_encode(array_keys(self::VARIANTS));
        $label = htmlspecialchars(self::VARIANTS[$current]);
        $go =
            "var k=$keys,c='$current',i=(k.indexOf(c)+d+k.length)%k.length,n=k[i];" .
            "document.cookie='ledger_prototype='+n+';path=/';" .
            "if(/\\/payments\\/ledger/.test(location.pathname)){location.href='/backend/payments/'+n+'/';}else{location.reload();}";
        $fn = "window.ledgerProto=function(d){{$go}};" .
            "if(!window.__lpk){window.__lpk=1;document.addEventListener('keydown',function(e){" .
            "var t=e.target;if(t&&(t.tagName==='INPUT'||t.tagName==='TEXTAREA'||t.isContentEditable))return;" .
            "if(e.key==='ArrowLeft')window.ledgerProto(-1);if(e.key==='ArrowRight')window.ledgerProto(1);});}";

        return '<img src="data:," alt="" style="display:none" onerror="' .
            htmlspecialchars($fn) .
            '">' .
            '<div onclick="event.stopPropagation()" style="position:fixed;left:50%;bottom:20px;transform:translateX(-50%);z-index:99999;' .
            'background:#111;color:#fff;border-radius:999px;padding:9px 16px;box-shadow:0 8px 28px rgba(0,0,0,.4);' .
            'font:600 13px system-ui,sans-serif;display:flex;gap:14px;align-items:center;white-space:nowrap">' .
            '<span style="color:#f5b700;letter-spacing:.08em;font-size:11px">PROTOTYPE</span>' .
            '<a href="#" onclick="window.ledgerProto(-1);return false" style="color:#fff;text-decoration:none">◀</a>' .
            '<span>' . $label . '</span>' .
            '<a href="#" onclick="window.ledgerProto(1);return false" style="color:#fff;text-decoration:none">▶</a>' .
            '<span style="opacity:.5;font-weight:400">← →</span></div>';
    }

    /** @return list<PaymentEntry> the payment's entries, oldest first */
    public static function entries(PaymentEntry $entry): array
    {
        $key = $entry->provider . '|' . $entry->payment_id;

        if (!isset(self::$payments[$key])) {
            $all = [];
            foreach (PaymentEntryRepository::create()->forPayment($entry->provider, $entry->payment_id)->all() as $e) {
                $all[] = $e;
            }
            usort($all, static fn($a, $b) => $a->id <=> $b->id);
            self::$payments[$key] = $all;
        }

        return self::$payments[$key];
    }

    public static function lastStatus(PaymentEntry $entry): ?PaymentStatus
    {
        $status = null;
        foreach (self::entries($entry) as $e) {
            if ($e->kind === EntryKind::StatusReported->value && $e->status) {
                $status = PaymentStatus::tryFrom($e->status);
            }
        }

        return $status;
    }

    public static function outcome(PaymentEntry $entry): string
    {
        $status = self::lastStatus($entry);
        if ($status !== null) {
            return match ($status) {
                PaymentStatus::Paid => 'Paid',
                PaymentStatus::Pending => 'Waiting',
                PaymentStatus::Failed => 'Failed',
                PaymentStatus::Canceled => 'Canceled',
                PaymentStatus::Expired => 'Expired',
                PaymentStatus::Refunded => 'Refunded',
                PaymentStatus::PartiallyRefunded => 'Partly refunded',
            };
        }

        return self::received($entry) > 0 ? 'Received' : 'Open';
    }

    public static function outcomeStyle(PaymentEntry $entry): string
    {
        return match (self::outcome($entry)) {
            'Paid', 'Received' => StringView::STYLE_LABEL_SUCCESS,
            'Failed' => StringView::STYLE_LABEL_ERROR,
            'Canceled', 'Expired' => StringView::STYLE_LABEL_DISABLED,
            'Refunded', 'Partly refunded' => StringView::STYLE_LABEL_WARNING,
            default => StringView::STYLE_LABEL_DEFAULT,
        };
    }

    public static function received(PaymentEntry $entry): int
    {
        $sum = 0;
        foreach (self::entries($entry) as $e) {
            if (in_array($e->kind, self::MONEY_KINDS, true)) {
                $sum += LedgerManager::signed($e);
            }
        }

        return $sum;
    }

    public static function method(PaymentEntry $entry): string
    {
        foreach (self::entries($entry) as $e) {
            $method = LedgerManager::method($e);
            if ($method !== null) {
                return $method;
            }
        }

        return '—';
    }

    public static function timeline(PaymentEntry $entry): string
    {
        $steps = [];
        foreach (self::entries($entry) as $e) {
            $steps[] = date('H:i', $e->created) . ' ' . match ($e->kind) {
                'attempt_started' => 'started',
                'status_reported' => strtolower($e->provider) . ': ' . ($e->status ?? '?'),
                'captured' => 'received ' . Money::format(LedgerManager::signed($e)),
                default => str_replace('_', ' ', $e->kind) . ($e->amount ? ' ' . Money::format(LedgerManager::signed($e)) : ''),
            };
        }

        return implode('  →  ', $steps);
    }

    public static function dashboard(PaymentEntry $entry): ?string
    {
        return PaymentDashboard::url($entry->provider, $entry->payment_id);
    }

    public static function orderLink(?Order $order, ?string $text = null): string
    {
        if ($order === null) {
            return '<span style="opacity:.5">no order</span>';
        }
        $text ??= (string) ($order->order_id ?: $order->id);
        $url = self::$orderUrl ? (self::$orderUrl)($order) : null;

        return $url === null
            ? htmlspecialchars($text)
            : '<a href="' . htmlspecialchars($url) . '" onclick="event.stopPropagation()">' . htmlspecialchars($text) . '</a>';
    }
}
