<?php

namespace Tnt\Ecommerce\Model;

use dry\db\Connection;
use dry\db\FetchException;
use dry\orm\Model;
use InvalidArgumentException;
use LogicException;
use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\Address\AddressType;
use Tnt\Ecommerce\Address\FrozenAddress;
use Tnt\Ecommerce\Cart\LineOptions;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Contracts\AddressInterface;
use Tnt\Ecommerce\Contracts\CartItemInterface;
use Tnt\Ecommerce\Contracts\CouponInterface;
use Tnt\Ecommerce\Contracts\CustomerInterface;
use Tnt\Ecommerce\Contracts\FulfillmentInterface;
use Tnt\Ecommerce\Contracts\HasAddressesInterface;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\OrderItemInterface;
use Tnt\Ecommerce\Contracts\TaxableInterface;
use Tnt\Ecommerce\Contracts\TotalingInterface;
use Tnt\Ecommerce\Discount\Reach;
use Tnt\Ecommerce\Facade\Shop;
use Tnt\Ecommerce\Money;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Order\OrderUuid;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\PaymentUnderWay;
use Tnt\Ecommerce\Repository\PaymentEntryRepository;
use Tnt\Ecommerce\Tax\PriceConvention;

/**
 * An order, as stored in `ecommerce_order` — a draft being filled in, a
 * placed one, or one the shop canceled after placing it. Totals, identity and addresses are frozen onto the row at
 * placement rather than recomputed; {@see $customer} is the account link
 * (null for a guest), the frozen columns are what an invoice prints. Money
 * columns are integer cents. See docs/orders.md.
 *
 * @see \Tnt\Ecommerce\Money
 *
 * @property int|null $id
 * @property int $created
 * @property int $updated
 * @property string|null $order_id
 * @property string|null $uuid
 * @property string|null $payment_id
 * @property int|null $total
 * @property int|null $subtotal
 * @property int|null $reduction
 * @property int|null $fulfillment_cost
 * @property int|null $fulfillment_reduction
 * @property int|float|string|null $delivery_vat_percentage
 * @property int|float|string|null $discount_percentage
 * @property int|null $tax
 * @property int|null $balance
 * @property string|null $prices
 * @property string $state
 * @property string|null $payment_status
 * @property string|int|null $fulfillment_method
 * @property string|null $fulfillment_attributes
 * @property DiscountCode|null $discount
 * @property CustomerInterface|null $customer
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string|null $email
 * @property string|null $company
 * @property string|null $vat
 * @property string|null $billing_street
 * @property string|null $billing_number
 * @property string|null $billing_box
 * @property string|null $billing_postal_code
 * @property string|null $billing_city
 * @property string|null $billing_country
 * @property string|null $shipping_street
 * @property string|null $shipping_number
 * @property string|null $shipping_box
 * @property string|null $shipping_postal_code
 * @property string|null $shipping_city
 * @property string|null $shipping_country
 * @property string|null $remark
 * @property string|null $telephone
 * @property string|null $channel
 * @property int|null $fulfilled_at
 * @property int|null $canceled_at
 * @property-read \dry\orm\relationship\HasMany $items
 */
class Order extends Model implements OrderInterface, TotalingInterface
{
    const TABLE = 'ecommerce_order';

    /**
     * What {@see getPaymentMethod()} answers for a free order. Derived, never
     * stored: no provider took part.
     */
    const PAYMENT_METHOD_FREE = 'free';

    /**
     * @var array<string, string>
     */
    public static $special_fields = [
        'customer' => Customer::class,
        'discount' => DiscountCode::class,
    ];

    /**
     * This order's payment entries once {@see getPaymentEntries()} read
     * them; null until then. See {@see forgetPaymentEntries()}.
     *
     * @var list<PaymentEntry>|null
     */
    private ?array $paymentEntries = null;

    /**
     * A fresh draft, not yet saved: every column placement writes left NULL,
     * which is what "not filled in yet" looks like. Called on the package's
     * class, a draft of the class `ecommerce.models` names; on a subclass,
     * of that subclass. See docs/orders.md.
     *
     * @return static
     */
    public static function newDraft(): static
    {
        $class =
            static::class === self::class ? Models::order() : static::class;

        /** @var static $order */
        $order = new $class();
        $order->state = OrderState::Draft->value;
        $order->created = Clock::time();
        $order->updated = Clock::time();

        return $order;
    }

    /**
     * Every new row gets its {@see OrderUuid} on the insert — a draft too, so
     * a URL can name it before placement.
     *
     * @return void
     */
    public function save()
    {
        $this->assignUuid();

        parent::save();
    }

    /**
     * Write only these columns of the row, and `updated`, as this model holds
     * them. A whole save() writes back every column as this request read it,
     * so a payment status or a staff edit committed since would be undone.
     * An order never saved has no row to update: it is inserted whole. See
     * docs/payment.md#writing-an-order.
     *
     * @param string ...$columns
     * @return void
     *
     * @throws InvalidArgumentException For a name that is not a plain column,
     *                                  or `id`.
     */
    public function saveColumns(string ...$columns): void
    {
        $columns = array_values(array_unique([...$columns, 'updated']));

        foreach ($columns as $column) {
            if (
                !preg_match('/^[a-z0-9_]+$/i', $column) ||
                strtolower($column) === 'id'
            ) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Not a column saveColumns() can write: "%s"',
                        $column
                    )
                );
            }
        }

        $this->updated = Clock::time();

        if ($this->id === null) {
            $this->save();

            return;
        }

        $params = [];

        foreach ($columns as $column) {
            // The raw column, as dry's save() writes it: an object (a
            // relation's model) goes in as its id.
            $value = $this[static::get_table() . '.' . $column] ?? null;
            // @phpstan-ignore property.notFound (save() too takes any object's id)
            $params[] = is_object($value) ? $value->id : $value;
        }

        $params[] = (int) $this->id;

        $this->writeColumns(
            'UPDATE `' .
                static::get_full_table_name() .
                '` SET `' .
                implode('` = ?, `', $columns) .
                '` = ? WHERE `id` = ?',
            $params
        );
    }

    /**
     * Run the UPDATE {@see saveColumns()} built. A test seam: override it to
     * keep the row in memory.
     *
     * @param string $sql
     * @param list<mixed> $params
     * @return void
     */
    protected function writeColumns(string $sql, array $params): void
    {
        Connection::get()->update_query($sql, ...$params);
    }

    /**
     * The columns {@see freezeCustomer()} writes: who placed the order and
     * both address snapshots.
     *
     * @return list<string>
     */
    public static function frozenIdentityColumns(): array
    {
        $columns = ['first_name', 'last_name', 'email', 'company', 'vat'];

        foreach (AddressType::cases() as $type) {
            $columns = [...$columns, ...$type->columns()];
        }

        return $columns;
    }

    /**
     * A seam beside {@see save()}: a test double that keeps the row in memory
     * calls this from its own save().
     *
     * @return void
     */
    protected function assignUuid(): void
    {
        if ($this->id === null && (string) $this->uuid === '') {
            $this->uuid = OrderUuid::generate();
        }
    }

    /**
     * Write one cart line onto this order, as the order's own copy: the frozen
     * line total plus the canonical options ({@see LineOptions}; NULL when the
     * line had none), the variant it was sold as — its id and title — and the
     * buyable's title. Its share of the reduction is {@see copyLines()}'s to
     * write.
     *
     * The parent/child link is NOT copied here: a child may be frozen
     * before its parent has a row, so {@see copyLines()} writes it in a
     * second pass over the lines this returns.
     *
     * @param CartItemInterface $cartItem
     * @return OrderItem
     */
    public function add(CartItemInterface $cartItem): OrderItem
    {
        $item = $this->newOrderItem();
        $item->created = Clock::time();
        $item->updated = Clock::time();
        $item->order = $this;
        $item->quantity = $cartItem->getQuantity();
        $item->price = $cartItem->getPrice();
        $item->item_id = (int) $cartItem->getBuyable()->getId();
        $item->item_class = get_class($cartItem->getBuyable());
        $item->options = LineOptions::canonical($cartItem->getOptions());

        // The id always, the title while the buyable still offers the
        // variant: one withdrawn since the line was added keeps its id, so
        // the order still says which one was picked. See docs/variants.md.
        $item->variant = $cartItem->getVariantId();
        $item->variant_title = $cartItem->getVariant()?->getTitle();

        $buyable = $cartItem->getBuyable();

        // The order's own copy: renaming the product later does not rename
        // the line. Cut to the column, so a long title never fails placement.
        $item->title = mb_substr($buyable->getTitle(), 0, 255);

        // NULL for a buyable that carries no tax. See docs/tax.md.
        $item->vat_percentage =
            $buyable instanceof TaxableInterface
                ? $buyable->getTaxRate()->getPercentage()
                : null;
        $item->save();

        return $item;
    }

    /**
     * Add cart lines to a placed order, as placing copies them
     * ({@see copyLines()}). A line that takes the discount
     * ({@see Reach::takesDiscount()}) gets the order's frozen discount
     * percentage of its price as its share, else 0. Refused as any edit is
     * ({@see editRefusal()}); count the money again with
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::retotal()} after. See
     * docs/orders.md#editing-a-placed-order.
     *
     * @param array<int, CartItemInterface> $cartItems
     * @return array<int, OrderItem> The lines written, keyed as $cartItems.
     *
     * @throws LogicException What {@see editRefusal()} answers.
     */
    public function addLines(array $cartItems): array
    {
        $refusal = $this->editRefusal();

        if ($refusal !== null) {
            throw $refusal;
        }

        $percentage = $this->getDiscountPercentage();
        $coupon = $percentage === null ? null : $this->getCoupon();
        $shares = [];

        foreach ($cartItems as $index => $cartItem) {
            $shares[$index] =
                $percentage !== null &&
                Reach::takesDiscount($cartItem->getBuyable(), $coupon)
                    ? Money::percentageOf(
                        max(0, $cartItem->getPrice()),
                        $percentage
                    )
                    : 0;
        }

        return $this->copyLines($cartItems, $shares);
    }

    /**
     * Write cart lines onto this order: {@see add()} for each, with its share
     * of the reduction, then the parent/child links in a second pass, once
     * every line has a row — the cart hands its lines over in whatever order
     * it holds them. A link whose parent is not among them is dropped rather
     * than half-written. Unguarded: placing's step, with the shares it taxed
     * with; edit through {@see addLines()}.
     *
     * @internal Used by {@see \Tnt\Ecommerce\Cart\Cart::place()}.
     *
     * @param array<int, CartItemInterface> $cartItems
     * @param array<int, int> $shares Each line's share, in cents, keyed as
     *                                $cartItems.
     * @return array<int, OrderItem> The lines written, keyed as $cartItems.
     */
    public function copyLines(array $cartItems, array $shares): array
    {
        $lines = [];
        $frozen = [];

        foreach ($cartItems as $index => $cartItem) {
            $line = $this->add($cartItem);
            $line->reduction = $shares[$index] ?? 0;
            $line->save();

            $lines[$index] = $frozen[$cartItem->getId()] = $line;
        }

        foreach ($cartItems as $cartItem) {
            $parent = $cartItem->getParent();

            if ($parent === null) {
                continue;
            }

            $line = $frozen[$cartItem->getId()] ?? null;
            $parentLine = $frozen[$parent->getId()] ?? null;

            if ($line === null || $parentLine === null) {
                continue;
            }

            $line->setParent($parentLine);
        }

        return $lines;
    }

    /**
     * The empty line {@see add()} is about to fill in — a test seam, same
     * shape as {@see \Tnt\Ecommerce\Cart\Cart::newOrder()}.
     *
     * @return OrderItem
     */
    protected function newOrderItem(): OrderItem
    {
        $class = Models::orderItem();

        return new $class();
    }

    /**
     * @return iterable<int, OrderItemInterface>
     */
    public function getItems()
    {
        /** @var iterable<int, OrderItemInterface> */
        return $this->items;
    }

    /**
     * @param CustomerInterface $customer
     * @return mixed|void
     */
    public function setCustomer(CustomerInterface $customer)
    {
        $this->customer = $customer;
        $this->saveColumns('customer');
    }

    /**
     * The account link, or null for a guest order. The frozen columns below —
     * not this row — are what an invoice prints.
     *
     * @return CustomerInterface|null
     */
    public function getCustomer(): ?CustomerInterface
    {
        return $this->customer;
    }

    /**
     * The account link's id, or null for a guest — read off the column, so
     * the customer row is not loaded.
     *
     * @return int|null
     */
    public function getCustomerId(): ?int
    {
        $raw = $this[static::get_table() . '.customer'] ?? null;

        if ($raw instanceof Model) {
            return $raw->id;
        }

        return is_numeric($raw) ? (int) $raw : null;
    }

    /**
     * Take this order's own copy of who placed it and where it goes — an
     * address book is edited, and an invoice is a statement about the past.
     * A missing address freezes blank; nothing is substituted. Null freezes
     * NOTHING: a draft's identity columns were written progressively and must
     * not be blanked by a place-step with no customer. See docs/addresses.md.
     *
     * @param CustomerInterface|null $customer
     * @return void
     */
    public function freezeCustomer(?CustomerInterface $customer): void
    {
        if ($customer === null) {
            return;
        }

        $this->first_name = $customer->getFirstName();
        $this->last_name = $customer->getLastName();
        $this->email = $customer->getEmail();
        $this->company = $customer->getCompanyName();
        $this->vat = $customer->getVatNumber();

        $book = $customer instanceof HasAddressesInterface ? $customer : null;

        foreach (AddressType::cases() as $type) {
            $snapshot = $type->snapshotOf($book?->getAddress($type));

            foreach ($snapshot as $column => $value) {
                $this->{$column} = $value;
            }
        }
    }

    /**
     * The company this order was placed under, or '' — frozen at checkout.
     *
     * @return string
     */
    public function getCompanyName(): string
    {
        return (string) $this->company;
    }

    /**
     * The VAT number this order was placed under, or '' — frozen at checkout.
     *
     * @return string
     */
    public function getVatNumber(): string
    {
        return (string) $this->vat;
    }

    /**
     * The billing address as this order froze it — a {@see FrozenAddress},
     * never the live row. All fields blank for a pre-address-book order;
     * {@see FrozenAddress::isEmpty()} is how to ask.
     *
     * @return AddressInterface
     */
    public function getBillingAddress(): AddressInterface
    {
        return new FrozenAddress(
            AddressType::Billing,
            (string) $this->billing_street,
            (string) $this->billing_number,
            (string) $this->billing_box,
            (string) $this->billing_postal_code,
            (string) $this->billing_city,
            (string) $this->billing_country
        );
    }

    /**
     * The shipping address as this order froze it. Written out column by
     * column on purpose — a generated list feeding five positional strings is
     * one silent transposition away from a wrong label.
     *
     * @return AddressInterface
     */
    public function getShippingAddress(): AddressInterface
    {
        return new FrozenAddress(
            AddressType::Shipping,
            (string) $this->shipping_street,
            (string) $this->shipping_number,
            (string) $this->shipping_box,
            (string) $this->shipping_postal_code,
            (string) $this->shipping_city,
            (string) $this->shipping_country
        );
    }

    /**
     * The first name the order was placed under.
     *
     * @return string
     */
    public function getFirstName(): string
    {
        return (string) $this->first_name;
    }

    /**
     * The last name the order was placed under.
     *
     * @return string
     */
    public function getLastName(): string
    {
        return (string) $this->last_name;
    }

    /**
     * The email address the order was placed with.
     *
     * @return string
     */
    public function getEmail(): string
    {
        return (string) $this->email;
    }

    /**
     * The customer's remark on the order.
     *
     * @return string
     */
    public function getRemark(): string
    {
        return (string) $this->remark;
    }

    /**
     * The telephone number the order was placed with.
     *
     * @return string
     */
    public function getTelephone(): string
    {
        return (string) $this->telephone;
    }

    /**
     * Where the order came in, in the shop's own words (`webshop`, `pos`, …).
     *
     * @return string
     */
    public function getChannel(): string
    {
        return (string) $this->channel;
    }

    /**
     * When the order went out (unix time), or null while it has not.
     *
     * @return int|null
     */
    public function getFulfilledAt(): ?int
    {
        return $this->fulfilled_at === null ? null : (int) $this->fulfilled_at;
    }

    /**
     * When the shop canceled the order (unix time), or null while it stands
     * or when it was canceled before `canceled_at` was kept.
     *
     * @return int|null
     */
    public function getCanceledAt(): ?int
    {
        return $this->canceled_at === null ? null : (int) $this->canceled_at;
    }

    /**
     * @param FulfillmentInterface $fulfillmentMethod
     * @return mixed|void
     */
    public function setFulfillment(FulfillmentInterface $fulfillmentMethod)
    {
        $this->fulfillment_method = $fulfillmentMethod->getId();
        $this->saveColumns('fulfillment_method');
    }

    /**
     * @return FulfillmentInterface
     */
    public function getFulfillment(): FulfillmentInterface
    {
        return Shop::getFulfillment($this->fulfillment_method ?? '');
    }

    /**
     * The fulfillment attributes this order was placed with — the order's own
     * frozen copy, never read back through the method. Empty when nothing was
     * frozen. See docs/fulfillment.md.
     *
     * @return array<string, mixed>
     */
    public function getFulfillmentAttributes(): array
    {
        $raw = $this->fulfillment_attributes;

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        // A column that is not a JSON object reads as empty, not as an error.
        if (!is_array($decoded)) {
            return [];
        }

        $attributes = [];

        foreach ($decoded as $name => $value) {
            $attributes[(string) $name] = $value;
        }

        return $attributes;
    }

    /**
     * One frozen fulfillment attribute, or null when the order has none by
     * that name — null, never the MissingAttribute the live method throws.
     *
     * @param string $name
     * @return mixed
     */
    public function getFulfillmentAttribute(string $name): mixed
    {
        return $this->getFulfillmentAttributes()[$name] ?? null;
    }

    /**
     * @return \dry\orm\relationship\HasMany
     */
    public function get_items()
    {
        return $this->has_many(Models::orderItem(), 'order');
    }

    /**
     * @return int
     */
    public function getTotal(): int
    {
        return (int) $this->total;
    }

    /**
     * @return int
     */
    public function getSubTotal(): int
    {
        return (int) $this->subtotal;
    }

    /**
     * @return int
     */
    public function getReduction(): int
    {
        return (int) $this->reduction;
    }

    /**
     * The part of {@see getReduction()} that came off delivery, in cents —
     * frozen at placement; 0 for an order placed before it was recorded.
     * See docs/orders.md.
     *
     * @return int
     */
    public function getFulfillmentReduction(): int
    {
        return (int) $this->fulfillment_reduction;
    }

    /**
     * The rate delivery was taxed at, as a percentage — frozen at placement,
     * so a rate configured later does not restate it. Null on a draft, and
     * on an order placed before it was recorded until
     * `ecommerce:fill-order-line-figures` runs. See docs/orders.md.
     *
     * @return float|null
     */
    public function getDeliveryVatPercentage(): ?float
    {
        // The DECIMAL column reads back as a string: '21.0000'.
        return $this->delivery_vat_percentage === null
            ? null
            : (float) $this->delivery_vat_percentage;
    }

    /**
     * The percentage the shipped percentage coupon took off, frozen at
     * placement: 7.5 for 7.5%. Null for a fixed coupon, a shop's own coupon,
     * no coupon, and an order placed before it was recorded. See
     * docs/orders.md.
     *
     * @return float|null
     */
    public function getDiscountPercentage(): ?float
    {
        return $this->discount_percentage === null
            ? null
            : (float) $this->discount_percentage;
    }

    /**
     * What delivery cost, in cents — frozen at placement; 0 on a draft.
     *
     * @return int
     */
    public function getFulfillmentCost(): int
    {
        return (int) $this->fulfillment_cost;
    }

    /**
     * The code the order was placed with, as stored, or null: none, or a
     * code row deleted since. See docs/orders.md#the-discount-it-was-placed-with.
     *
     * @return string|null
     */
    public function getDiscountCode(): ?string
    {
        $code = (string) $this->discountRow()?->code;

        return $code === '' ? null : $code;
    }

    /**
     * The coupon behind the code the order was placed with, as it is today,
     * or null: none, or its code row or coupon deleted since.
     *
     * @return CouponInterface|null
     */
    public function getCoupon(): ?CouponInterface
    {
        return $this->discountRow()?->coupon;
    }

    /**
     * Whether the order's discount came off delivery too: what the coupon
     * says ({@see Reach::reachesDelivery()}) while its code and the coupon
     * still exist, else whether the order froze anything off delivery.
     *
     * @return bool
     */
    public function discountReachedDelivery(): bool
    {
        $coupon = $this->getCoupon();

        return $coupon !== null
            ? Reach::reachesDelivery($coupon)
            : $this->getFulfillmentReduction() > 0;
    }

    /**
     * The code row the order points at, or null — also when that row has
     * been deleted, which dry's ORM answers with a FetchException.
     *
     * @return DiscountCode|null
     */
    private function discountRow(): ?DiscountCode
    {
        try {
            return $this->discount;
            // @phpstan-ignore catch.neverThrown (the relation loads its row in __get)
        } catch (FetchException) {
            return null;
        }
    }

    /**
     * The tax frozen onto the order at checkout, in cents.
     *
     * Whether the customer paid this on top of {@see getTotal()} or inside it
     * is what {@see getPriceConvention()} records.
     *
     * @return int
     */
    public function getTax(): int
    {
        return (int) $this->tax;
    }

    /**
     * Whether the amounts on this order contain their tax — frozen at
     * checkout, not read from configuration. Pre-column rows read as inclusive.
     *
     * @return PriceConvention
     */
    public function getPriceConvention(): PriceConvention
    {
        return PriceConvention::tryFrom((string) $this->prices) ??
            PriceConvention::Inclusive;
    }

    /**
     * Draft, placed or canceled. An empty column reads as
     * {@see OrderState::Draft}, as the column's default says; a word this
     * package does not know — a project's own — reads as
     * {@see OrderState::Placed}, as the repository's SQL reads it. See
     * docs/orders.md.
     *
     * @return OrderState
     */
    public function getState(): OrderState
    {
        $state = (string) $this->state;

        if ($state === '') {
            return OrderState::Draft;
        }

        return OrderState::tryFrom($state) ?? OrderState::Placed;
    }

    /**
     * Whether {@see \Tnt\Ecommerce\Cart\Cart::place()} would accept this
     * existing order again: placed, and nobody has paid for it
     * ({@see isPaidFor()}). The one spelling of that rule; place()'s own
     * guard reads through it. A draft is placeable but not RE-placeable, and
     * a canceled order neither. A voucher taken for the payment under way
     * does not stop it: re-placing gives it back first. See docs/orders.md.
     *
     * @return bool
     */
    public function isRePlaceable(): bool
    {
        return $this->getState() === OrderState::Placed && !$this->isPaidFor();
    }

    /**
     * Whether somebody has paid for this order: money was captured, on any
     * attempt, and not every cent of it went back. A €0 capture counts — a
     * free order is paid. A voucher's take counts too, except while a
     * payment is under way ({@see hasPaymentUnderWay()}): it was taken for
     * that payment, and re-placing gives it back. A voucher that paid the
     * order whole always does ({@see isPaidByVoucher()}). The money test
     * behind {@see isRePlaceable()}; the ledger's derive() reads
     * {@see isPaidForBesidesVouchers()} and {@see isPaidByVoucher()}. See
     * docs/payment.md.
     *
     * @return bool
     */
    public function isPaidFor(): bool
    {
        return $this->isPaidByVoucher() ||
            $this->paidFor(!$this->hasPaymentUnderWay());
    }

    /**
     * Whether a voucher paid the order whole when it was placed: a take,
     * not given back, that reported its own payment paid. Only a take that
     * covered the order does ({@see
     * \Tnt\Ecommerce\Payment\PaymentLedger::takeVoucher()}); a partial one
     * reports nothing. Somebody paid for the order then, whatever its total
     * or a later attempt (a supplement) says. See docs/payment.md#vouchers.
     *
     * @return bool
     */
    public function isPaidByVoucher(): bool
    {
        $reported = [];

        foreach ($this->getPaymentEntries() as $entry) {
            if (
                $entry->provider === PaymentEntry::PROVIDER_VOUCHER &&
                $entry->kind === EntryKind::StatusReported->value &&
                $entry->getStatus() === PaymentStatus::Paid
            ) {
                $reported[$entry->payment_id] = true;
            }
        }

        foreach ($this->getCaptures() as $capture) {
            if (
                $capture->isVoucherTake() &&
                isset($reported[$capture->payment_id])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@see isPaidFor()} with every voucher's take left out: voucher money
     * alone short of the total is no payment, whatever the gateway's
     * attempt says. The money test behind the ledger's derive(): while it
     * holds, money decides the payment status, not the current attempt.
     *
     * @internal Read {@see isPaidFor()} or the payment status.
     *
     * @return bool
     */
    public function isPaidForBesidesVouchers(): bool
    {
        return $this->paidFor(false);
    }

    /**
     * The money test, counting voucher takes or not.
     *
     * @param bool $vouchers
     * @return bool
     */
    private function paidFor(bool $vouchers): bool
    {
        $paid = 0;
        $captured = false;

        foreach ($this->getCaptures() as $capture) {
            if (!$vouchers && $capture->isVoucherTake()) {
                continue;
            }

            $captured = true;
            $paid += $capture->getAmount();
        }

        if (!$captured) {
            return false;
        }

        // Paid less returned, not net: a credit is no refund, so an order
        // credited down to nothing is still one somebody paid for.
        return $paid <= 0 || $paid - $this->getReturned() > 0;
    }

    /**
     * Whether the shop may edit this order's lines and count its money again
     * ({@see addLines()}, {@see OrderItem::setQuantity()},
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::retotal()}): placed, not
     * canceled, and no payment of its total under way
     * ({@see hasPaymentUnderWay()}). A paid order may be edited. See
     * docs/orders.md#editing-a-placed-order.
     *
     * @return bool
     */
    public function isEditable(): bool
    {
        return $this->editRefusal() === null;
    }

    /**
     * Why {@see isEditable()} says no, as the exception an edit throws, or
     * null when it says yes.
     *
     * @return LogicException|null
     */
    public function editRefusal(): ?LogicException
    {
        return match (true) {
            $this->getState() === OrderState::Draft => NotPlaced::toEdit($this),
            $this->getState() === OrderState::Canceled
                => AlreadyCanceled::toEdit($this),
            $this->hasPaymentUnderWay() => PaymentUnderWay::toEdit($this),
            default => null,
        };
    }

    /**
     * Whether the order reads `pending` with a current attempt: it carries
     * one, and its payment status is pending. A supplement on a paid order reads
     * `paid`, so it is none; {@see hasPaymentUnderWay()} sees it.
     *
     * @return bool
     */
    public function hasLiveAttempt(): bool
    {
        return (string) $this->payment_id !== '' &&
            $this->getPaymentStatus() === PaymentStatus::Pending;
    }

    /**
     * Whether the current attempt can still bring money in, read from the
     * ledger rather than the status: the order carries one, it captured
     * nothing of its own, it was not abandoned, and its last report is
     * pending (or there is none yet). Unlike {@see hasLiveAttempt()} it
     * also sees an attempt on a paid order, a supplement, which leaves the
     * status `paid`.
     *
     * @return bool
     */
    public function hasPaymentUnderWay(): bool
    {
        return $this->getAttemptStatus() === PaymentStatus::Pending;
    }

    /**
     * What the current attempt says, read from the ledger rather than the
     * status: null when the order carries none or it captured money of its
     * own, not reversed since; `canceled` once it was abandoned; else its
     * last reported status, or `pending` before any report. The one reading of the current attempt
     * behind {@see hasPaymentUnderWay()} and the ledger's derive().
     *
     * @internal Read {@see hasPaymentUnderWay()} or the payment status.
     *
     * @return PaymentStatus|null
     */
    public function getAttemptStatus(): ?PaymentStatus
    {
        $current = (string) $this->payment_id;

        if ($current === '') {
            return null;
        }

        foreach ($this->getCaptures() as $capture) {
            if ($capture->payment_id === $current) {
                return null;
            }
        }

        $abandoned = false;
        $status = PaymentStatus::Pending;

        foreach ($this->getPaymentEntries() as $entry) {
            if ($entry->payment_id !== $current) {
                continue;
            }

            // Abandoned is final: no report after it revives the attempt;
            // only money arriving on it does.
            if ($entry->kind === EntryKind::AttemptAbandoned->value) {
                $abandoned = true;
                $status = PaymentStatus::Canceled;
            }

            if (
                !$abandoned &&
                $entry->kind === EntryKind::StatusReported->value
            ) {
                $status = $entry->getStatus() ?? PaymentStatus::Pending;
            }
        }

        return $status;
    }

    /**
     * Record that the order went out, once: `fulfilled_at` is set only while
     * the row holds none, so of two requests marking the same order only one
     * marks it. A draft or a canceled order is refused. No undo, no event.
     * See docs/orders.md#fulfilled.
     *
     * @param int|null $at Unix time; now when null.
     * @return bool Whether this call marked it
     */
    public function markFulfilled(?int $at = null): bool
    {
        if ($this->getState() !== OrderState::Placed) {
            return false;
        }

        $at ??= Clock::time();

        if (!$this->writeFulfilled($at)) {
            return false;
        }

        $this->fulfilled_at = $at;

        return true;
    }

    /**
     * The compare-and-set behind {@see markFulfilled()}: the column alone
     * rather than save(), so a copy loaded earlier puts nothing back; the
     * state test in the statement too, so a cancel since this copy loaded
     * still refuses. A test seam.
     *
     * @param int $at
     * @return bool Whether this call set it
     */
    protected function writeFulfilled(int $at): bool
    {
        return Connection::get()->update_query(
            'UPDATE `' .
                self::get_full_table_name() .
                '` SET fulfilled_at = ? WHERE id = ? AND fulfilled_at IS NULL' .
                " AND COALESCE(state, '') NOT IN (?, ?, ?)",
            $at,
            (int) $this->id,
            '',
            OrderState::Draft->value,
            OrderState::Canceled->value
        ) === 1;
    }

    /**
     * The payment ledger's entries for this order, oldest first, across
     * every attempt. Read once per instance and remembered; see
     * {@see forgetPaymentEntries()}.
     *
     * @return list<PaymentEntry>
     */
    public function getPaymentEntries(): array
    {
        return $this->paymentEntries ??= $this->fetchPaymentEntries();
    }

    /**
     * Drop the remembered entries, so the next read sees the table again.
     * The memo is this instance's own: a second instance of the same row in
     * the same request does not see what the first wrote, and entries
     * another request wrote show only after this. {@see
     * \Tnt\Ecommerce\Payment\PaymentLedger} calls it before every entry
     * point.
     *
     * @return void
     */
    public function forgetPaymentEntries(): void
    {
        $this->paymentEntries = null;
    }

    /**
     * The query behind {@see getPaymentEntries()}. A test seam: override it
     * to keep to memory. An order never saved has none.
     *
     * @return list<PaymentEntry>
     */
    protected function fetchPaymentEntries(): array
    {
        if ($this->id === null) {
            return [];
        }

        $entries = [];

        foreach (
            PaymentEntryRepository::create()->forOrder($this)->all()
            as $entry
        ) {
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Whether any attempt captured money — even €0 — that was not reversed
     * since.
     *
     * @return bool
     */
    public function hasCapture(): bool
    {
        return $this->getCaptures() !== [];
    }

    /**
     * The `captured` entries, on any attempt, oldest first, less those a
     * `capture_reversed` undid: a reversed capture reads as never captured.
     *
     * @return list<PaymentEntry>
     */
    public function getCaptures(): array
    {
        return PaymentEntry::unreversedCaptures($this->getPaymentEntries());
    }

    /**
     * How the order was paid: the method its latest capture was reported
     * with (`bancontact`, `creditcard`, …). {@see self::PAYMENT_METHOD_FREE}
     * when that capture is a €0 one with no method — a free order, settled
     * without a provider. Null when nothing was captured, or the capture
     * carries no method: a gateway that does not report one, or an order
     * paid before the ledger kept it. See docs/payment.md.
     *
     * @return string|null
     */
    public function getPaymentMethod(): ?string
    {
        $capture = $this->latestCapture();

        if ($capture === null) {
            return null;
        }

        return $capture->getMethod() ??
            ($capture->getAmount() === 0 ? self::PAYMENT_METHOD_FREE : null);
    }

    /**
     * The card's brand ("Mastercard") on the latest capture, when its
     * provider named one; else null.
     *
     * @return string|null
     */
    public function getPaymentCardLabel(): ?string
    {
        return $this->latestCapture()?->getCardLabel();
    }

    /**
     * The latest `captured` entry, on any attempt — what a late capture on a
     * superseded attempt can make other than the current one.
     *
     * @return PaymentEntry|null
     */
    private function latestCapture(): ?PaymentEntry
    {
        $captures = $this->getCaptures();

        return $captures === [] ? null : $captures[count($captures) - 1];
    }

    /**
     * The oldest `captured` entry, on any attempt, or null when nothing was
     * captured.
     *
     * @return PaymentEntry|null
     */
    public function getFirstCapture(): ?PaymentEntry
    {
        return $this->getCaptures()[0] ?? null;
    }

    /**
     * When money first arrived — {@see getFirstCapture()}'s `created` — or
     * null when nothing was captured.
     *
     * @return int|null
     */
    public function getPaidAt(): ?int
    {
        return $this->getFirstCapture()?->created;
    }

    /**
     * Cents captured, on any attempt, less the captures reversed since.
     *
     * @return int
     */
    public function getPaid(): int
    {
        $paid = 0;

        foreach ($this->getCaptures() as $capture) {
            $paid += $capture->getAmount();
        }

        return $paid;
    }

    /**
     * Cents that went back: refunds and chargebacks, less their reversals.
     *
     * @return int
     */
    public function getReturned(): int
    {
        return $this->sumOf([
            EntryKind::Refunded->value => 1,
            EntryKind::RefundReversed->value => -1,
            EntryKind::Chargeback->value => 1,
            EntryKind::ChargebackReversed->value => -1,
        ]);
    }

    /**
     * Cents given back other than by a refund ({@see EntryKind::Credited}).
     * Not part of {@see getReturned()}: a credit lowers what the shop kept,
     * but nobody refunded anything.
     *
     * @return int
     */
    public function getCredited(): int
    {
        return $this->sumOf([EntryKind::Credited->value => 1]);
    }

    /**
     * Cents the shop kept: paid less returned and credited.
     *
     * @return int
     */
    public function getNet(): int
    {
        return $this->getPaid() - $this->getReturned() - $this->getCredited();
    }

    /**
     * The frozen total less the money kept, in cents: above zero still owed,
     * below zero to give back. Read from the column
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger} writes, so a list can
     * filter on it and a label never disagrees with it. See
     * docs/payment.md#the-balance.
     *
     * @return int
     */
    public function getBalance(): int
    {
        return (int) $this->balance;
    }

    /**
     * The balance as the entries and the state say it, ignoring the stored
     * column: the frozen total less net, or nothing less net once canceled —
     * a canceled order owes nothing, so all it kept is to give back. What
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::rebalance()} and
     * {@see \Tnt\Ecommerce\Cart\Cart::place()} write.
     *
     * @return int
     */
    public function balanceFromEntries(): int
    {
        $owed =
            $this->getState() === OrderState::Canceled ? 0 : $this->getTotal();

        return $owed - $this->getNet();
    }

    /**
     * Cents still owed against the frozen total; never below zero.
     *
     * @return int
     */
    public function getOutstanding(): int
    {
        return max(0, $this->getBalance());
    }

    /**
     * Where the order's money stands for staff: canceled, else its payment
     * status, and for a paid order also its balance. Reads the stored balance, as
     * {@see \Tnt\Ecommerce\Repository\OrderRepository::withPaymentPosition()}
     * does, so a label and a filter never disagree. See
     * docs/payment.md#where-the-money-stands.
     *
     * @return PaymentPosition
     */
    public function getPaymentPosition(): PaymentPosition
    {
        return PaymentPosition::of(
            $this->getPaymentStatus(),
            (int) $this->balance,
            $this->getState()
        );
    }

    /**
     * Cents still to come in on a paid order whose total rose: the balance
     * while the {@see getPaymentPosition()} is BalanceDue, else 0 — a
     * canceled order owes nothing.
     *
     * @return int
     */
    public function getBalanceDue(): int
    {
        return $this->getPaymentPosition() === PaymentPosition::BalanceDue
            ? $this->getBalance()
            : 0;
    }

    /**
     * Cents to give back, as a positive figure: on a paid order whose total
     * came down ({@see getPaymentPosition()} ToGiveBack), and on a canceled
     * order still holding money; else 0.
     *
     * @return int
     */
    public function getToGiveBack(): int
    {
        return match ($this->getPaymentPosition()) {
            PaymentPosition::ToGiveBack, PaymentPosition::Canceled => max(
                0,
                -$this->getBalance()
            ),
            default => 0,
        };
    }

    /**
     * The signed sum of the entries of the given kinds.
     *
     * @param array<string, int> $signs kind => +1 or -1
     * @return int
     */
    private function sumOf(array $signs): int
    {
        $sum = 0;

        foreach ($this->getPaymentEntries() as $entry) {
            $sum += ($signs[$entry->kind] ?? 0) * $entry->getAmount();
        }

        return $sum;
    }

    /**
     * Delete every line off this order. Re-placement re-freezes the same row,
     * so the lines about to be copied fresh must not stack on the old ones.
     * A test seam like {@see newOrderItem()} — override to keep to memory.
     *
     * @return void
     */
    public function clearItems(): void
    {
        /** @var OrderItem $item */
        foreach ($this->items as $item) {
            $item->delete();
        }
    }

    /**
     * Where the money for this order stands, as {@see
     * \Tnt\Ecommerce\Payment\PaymentLedger} last derived it from the
     * entries. A column this package cannot read — legacy `''`, or an unknown word — reads as
     * {@see PaymentStatus::Pending}, the one status that claims nothing.
     *
     * @return PaymentStatus
     */
    public function getPaymentStatus(): PaymentStatus
    {
        return PaymentStatus::tryFrom((string) $this->payment_status) ??
            PaymentStatus::Pending;
    }
}
