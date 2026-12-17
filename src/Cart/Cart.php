<?php

namespace Tnt\Ecommerce\Cart;

use Closure;
use dry\db\FetchException;
use LogicException;
use Psr\Clock\ClockInterface;
use Throwable;
use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\AlreadyPaid;
use Tnt\Ecommerce\Clock\HeldClock;
use Tnt\Ecommerce\Contracts\BuyableInterface;
use Tnt\Ecommerce\Contracts\CartInterface;
use Tnt\Ecommerce\Contracts\CartItemInterface;
use Tnt\Ecommerce\Contracts\CartStorageInterface;
use Tnt\Ecommerce\Contracts\CouponInterface;
use Tnt\Ecommerce\Contracts\CustomerInterface;
use Tnt\Ecommerce\Contracts\FulfillmentInterface;
use Tnt\Ecommerce\Contracts\HasStockInterface;
use Tnt\Ecommerce\Contracts\HoldsVoucherInterface;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\OrderReferenceInterface;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Contracts\ReachesDeliveryInterface;
use Tnt\Ecommerce\Contracts\RedirectorInterface;
use Tnt\Ecommerce\Contracts\ShopInterface;
use Tnt\Ecommerce\Contracts\TaxableInterface;
use Tnt\Ecommerce\Contracts\TotalingInterface;
use Tnt\Ecommerce\Contracts\UserResolverInterface;
use Tnt\Ecommerce\Contracts\VariantInterface;
use Tnt\Ecommerce\Discount\CouponRefusal;
use Tnt\Ecommerce\Discount\CouponType;
use Tnt\Ecommerce\Discount\Reach;
use Tnt\Ecommerce\Discount\RefusedCode;
use Tnt\Ecommerce\Events\Order\Created;
use Tnt\Ecommerce\Events\OrderEvents;
use Tnt\Ecommerce\Facade\Container;
use Tnt\Ecommerce\Model\Coupon;
use Tnt\Ecommerce\Model\Customer;
use Tnt\Ecommerce\Model\DiscountCode;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Order\Placement;
use Tnt\Ecommerce\Order\RandomOrderReference;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Payment\PaymentSettled;
use Tnt\Ecommerce\Repository\DiscountCodeRepository;
use Tnt\Ecommerce\Tax\TaxPolicy;

/**
 * The shop's cart: what is in it, what it costs, and turning it into an order.
 *
 * All contents live in a {@see CartStorageInterface} (hand it
 * {@see InMemoryCartStorage} for tests). Stock and tax are capabilities checked
 * with `instanceof` ({@see HasStockInterface}, {@see TaxableInterface}).
 * See docs/cart.md.
 */
class Cart implements CartInterface, TotalingInterface
{
    /**
     * What {@see place()} freezes onto every order, and so the only columns
     * it writes besides the customer's: a project's own columns, and what a
     * webhook wrote meanwhile, stay as the row holds them.
     */
    private const PLACED_COLUMNS = [
        'total',
        'subtotal',
        'reduction',
        'fulfillment_reduction',
        'fulfillment_cost',
        'tax',
        'delivery_vat_percentage',
        'discount_percentage',
        'prices',
        'fulfillment_method',
        'fulfillment_attributes',
        'state',
        'payment_id',
        'payment_status',
        'balance',
        'discount',
    ];

    private ShopInterface $shop;

    private CartStorageInterface $storage;

    private PaymentInterface $payment;

    private UserResolverInterface $users;

    private PaymentLedger $ledger;

    private RedirectorInterface $redirector;

    private TaxPolicy $tax;

    private OrderReferenceInterface $references;

    private ClockInterface $clock;

    private OrderEvents $events;

    /**
     * @param ShopInterface $shop
     * @param CartStorageInterface $storage
     * @param PaymentInterface $payment
     * @param UserResolverInterface $users
     * @param PaymentLedger $ledger Records what pay() did.
     * @param RedirectorInterface $redirector Sends the visitor to a
     *                                        provider's checkout.
     * @param TaxPolicy|null $tax How the shop taxes. Defaults to prices that
     *                            contain their tax and untaxed delivery, which
     *                            leaves an existing shop's totals unmoved.
     * @param OrderReferenceInterface|null $references Makes `order_id`.
     *                                                Defaults to
     *                                                {@see RandomOrderReference}.
     * @param ClockInterface|null $clock What now is for `created` and
     *                                   `updated`.
     * @param OrderEvents|null $events Sends {@see Created}. By default the
     *                                 booted app's (see
     *                                 {@see OrderEvents::shared()}), else
     *                                 one that only dispatches, at once,
     *                                 through oak's Dispatcher facade.
     */
    public function __construct(
        ShopInterface $shop,
        CartStorageInterface $storage,
        PaymentInterface $payment,
        UserResolverInterface $users,
        PaymentLedger $ledger,
        RedirectorInterface $redirector,
        ?TaxPolicy $tax = null,
        ?OrderReferenceInterface $references = null,
        ?ClockInterface $clock = null,
        ?OrderEvents $events = null
    ) {
        $this->shop = $shop;
        $this->storage = $storage;
        $this->payment = $payment;
        $this->users = $users;
        $this->ledger = $ledger;
        $this->redirector = $redirector;
        $this->tax = $tax ?? new TaxPolicy();
        $this->references = $references ?? new RandomOrderReference();
        $this->clock = $clock ?? new HeldClock();
        $this->events = $events ?? OrderEvents::shared();
    }

    /**
     * A cart of its own, kept in memory: the container's cart with an
     * {@see InMemoryCartStorage} for its lines, for a preview or a quote.
     * Never in the session or the database. It shares the app's shop, so
     * fulfillment attributes set on it land on the visitor's cart. See
     * docs/cart.md#a-cart-in-memory.
     *
     * @return self
     */
    public static function inMemory(): self
    {
        $cart = Container::instance()->getWith(CartInterface::class, [
            CartStorageInterface::class => new InMemoryCartStorage(),
        ]);

        // A shop binds CartInterface to this class or a subclass of it.
        assert($cart instanceof self);

        return $cart;
    }

    /**
     * Put a buyable in the cart, merging into the line with the same buyable,
     * variant *and* options (canonical form — see docs/options.md). Stock does not
     * veto an add; {@see canAdd()} is how a shop asks first.
     *
     * @param BuyableInterface $buyable
     * @param int $quantity
     * @param array<array-key, mixed> $options
     * @param CartItemInterface|null $parent
     * @param VariantInterface|null $variant
     * @return mixed|void
     */
    public function add(
        BuyableInterface $buyable,
        int $quantity = 1,
        array $options = [],
        ?CartItemInterface $parent = null,
        ?VariantInterface $variant = null
    ) {
        $this->storage->add(
            $buyable,
            $quantity,
            $options,
            $parent,
            Variants::resolve($buyable, $variant)?->getId()
        );
    }

    /**
     * The lines hanging off one line, oldest first, or [].
     *
     * @param CartItemInterface $parent
     * @return array<int, CartItemInterface>
     */
    public function childrenOf(CartItemInterface $parent): array
    {
        return $this->storage->childrenOf($parent);
    }

    /**
     * Whether the stock would cover what the cart would then hold of this
     * buyable — what is already on its lines plus $quantity. Always true for
     * an uncounted buyable. Reports only; {@see add()} adds regardless.
     *
     * @param BuyableInterface $buyable
     * @param int $quantity
     * @return bool
     */
    public function canAdd(BuyableInterface $buyable, int $quantity = 1): bool
    {
        if (!($buyable instanceof HasStockInterface)) {
            return true;
        }

        return $buyable
            ->getStockWorker()
            ->isAvailable(
                $buyable,
                $this->storage->quantityOf($buyable) + $quantity
            );
    }

    /**
     * Take a buyable out of the cart — every option-variant of it. One line is
     * what {@see removeItem()} is for.
     *
     * @param BuyableInterface $buyable
     * @return mixed|void
     */
    public function remove(BuyableInterface $buyable)
    {
        $this->storage->remove($buyable);
    }

    /**
     * Set one line to a quantity, by the line's own id. Zero or less removes
     * the line; an unknown id is a no-op.
     *
     * @param string $itemId
     * @param int $quantity
     * @return void
     */
    public function updateQuantity(string $itemId, int $quantity): void
    {
        $this->storage->updateQuantity($itemId, $quantity);
    }

    /**
     * Take one line out of the cart, by the line's own id. An unknown id is a
     * no-op — a stale basket form is ordinary, not an error.
     *
     * @param string $itemId
     * @return void
     */
    public function removeItem(string $itemId): void
    {
        $this->storage->removeItem($itemId);
    }

    /**
     * @return array<int, \Tnt\Ecommerce\Contracts\CartItemInterface>
     */
    public function items(): array
    {
        return $this->storage->items();
    }

    /**
     * @return mixed|void
     */
    public function clear()
    {
        $this->storage->clear();
    }

    /**
     * @param FulfillmentInterface $fulfillment
     * @return mixed|void
     */
    public function setFulfillment(FulfillmentInterface $fulfillment)
    {
        if (!$this->shop->hasFulfillment($fulfillment->getId())) {
            return;
        }

        $this->storage->setFulfillmentId($fulfillment->getId());
    }

    /**
     * @return null|FulfillmentInterface
     */
    public function getFulfillment(): ?FulfillmentInterface
    {
        $id = $this->storage->getFulfillmentId();

        if (!$id || !$this->shop->hasFulfillment($id)) {
            return null;
        }

        return $this->shop->getFulfillment($id);
    }

    /**
     * @return int
     */
    public function getFulfillmentCost(): int
    {
        $fulfill = $this->getFulfillment();

        if ($fulfill) {
            return $fulfill->getCost($this);
        }

        return 0;
    }

    /**
     * Put a code row already in hand on the cart, when nothing refuses it.
     * A voucher's code goes to the voucher's slot, as {@see applyCode()}
     * puts it.
     *
     * @param DiscountCode $discount
     * @return mixed|void
     *
     * @throws LogicException For a voucher's code, when the cart's storage
     *                        has no slot for a voucher.
     */
    public function addDiscount(DiscountCode $discount)
    {
        $coupon = $discount->coupon;

        if ($coupon instanceof Coupon && $coupon->isVoucher()) {
            $slot = $this->voucherSlot();

            if ($this->voucherRefusal($coupon) === null) {
                $slot->setVoucher($discount);
            }

            return;
        }

        if ($coupon && $coupon->isRedeemable($this)) {
            $this->storage->setDiscount($discount);
        }
    }

    /**
     * Put a typed code on the cart, or say why not. One code per cart, and
     * one voucher beside it: a voucher's code goes to the voucher's slot
     * ({@see HoldsVoucherInterface}). A code that applies replaces the one in
     * force in its slot, a refused one leaves it, and the code in force
     * typed again changes nothing. See docs/discounts.md#applying-one.
     *
     * @param string $typed As posted — any case, spaces around it allowed.
     * @return RefusedCode|null Null when the code is on the cart.
     *
     * @throws LogicException For a voucher's code, when the cart's storage
     *                        has no slot for a voucher.
     */
    public function applyCode(string $typed): ?RefusedCode
    {
        $normal = DiscountCode::normalise($typed);

        if ($normal === '') {
            return new RefusedCode(CouponRefusal::Missing);
        }

        // A stored code is normalised already — DiscountCode::save().
        if (
            $this->getDiscount()?->code === $normal ||
            $this->getVoucher()?->code === $normal
        ) {
            return null;
        }

        $code = $this->findCode($normal);
        $refused = RefusedCode::of($code, $this);
        $coupon = $code?->coupon;

        if ($coupon instanceof Coupon && $coupon->isVoucher()) {
            $slot = $this->voucherSlot();

            // What it took toward the linked order counts as its own again.
            if ($this->voucherRefusal($coupon) === null) {
                $refused = null;
                $slot->setVoucher($code);
            }

            return $refused;
        }

        if ($refused === null && $code !== null) {
            $this->storage->setDiscount($code);
        }

        return $refused;
    }

    /**
     * The storage's slot for a voucher.
     *
     * @return HoldsVoucherInterface
     *
     * @throws LogicException When the storage has none.
     */
    private function voucherSlot(): HoldsVoucherInterface
    {
        if (!($this->storage instanceof HoldsVoucherInterface)) {
            throw new LogicException(
                sprintf(
                    'The cart cannot hold a voucher: its storage, %s, does not implement %s.',
                    get_class($this->storage),
                    HoldsVoucherInterface::class
                )
            );
        }

        return $this->storage;
    }

    /**
     * The code row a code names, or null. A test seam beside
     * {@see newOrder()}: override it to look codes up in memory.
     *
     * @param string $code Normalised already — {@see DiscountCode::normalise()}.
     * @return DiscountCode|null
     */
    protected function findCode(string $code): ?DiscountCode
    {
        return DiscountCodeRepository::create()->byCode($code)->firstOrNull();
    }

    /**
     * Take the applied code off the cart. A no-op without one.
     *
     * @return void
     */
    public function removeDiscount(): void
    {
        $this->storage->setDiscount(null);
    }

    /**
     * The coupon actually in force, or null.
     *
     * A code can be applied and then stop being redeemable — it expires, it
     * runs out, the cart drops below its threshold — so the stored code is
     * re-checked on every read rather than trusted.
     *
     * @return CouponInterface|null
     */
    private function getCoupon(): ?CouponInterface
    {
        $discount = $this->storage->getDiscount();

        if ($discount === null) {
            return null;
        }

        $coupon = $discount->coupon;

        if ($coupon === null || !$coupon->isRedeemable($this)) {
            return null;
        }

        return $coupon;
    }

    /**
     * @return null|DiscountCode
     */
    public function getDiscount(): ?DiscountCode
    {
        if ($this->getCoupon() === null) {
            return null;
        }

        return $this->storage->getDiscount();
    }

    /**
     * The voucher in force, with what it can pay this cart
     * ({@see voucherBalance()}), or null: re-checked on every read like the
     * coupon, so an emptied or expired voucher pays nothing.
     *
     * @return array{Coupon, int}|null
     */
    private function voucherInForce(): ?array
    {
        if (!($this->storage instanceof HoldsVoucherInterface)) {
            return null;
        }

        $coupon = $this->storage->getVoucher()?->coupon;

        if (!($coupon instanceof Coupon) || !$coupon->isVoucher()) {
            return null;
        }

        $balance = $this->voucherBalance($coupon);

        return $this->voucherRefusal($coupon, $balance) === null
            ? [$coupon, $balance]
            : null;
    }

    /**
     * Why a voucher would not pay this cart, as {@see Coupon::refusal()}
     * says, judged on {@see voucherBalance()} rather than its balance alone.
     *
     * @param Coupon $voucher
     * @param int|null $balance Its {@see voucherBalance()}, if known.
     * @return CouponRefusal|null
     */
    private function voucherRefusal(
        Coupon $voucher,
        ?int $balance = null
    ): ?CouponRefusal {
        $judged = clone $voucher;
        $judged->balance = $balance ?? $this->voucherBalance($voucher);

        return $judged->refusal($this);
    }

    /**
     * What a voucher can pay this cart with: its balance, plus what it took
     * toward the cart's linked order while that order is still re-placeable
     * — the visitor back from the gateway — since re-placing it with
     * place() gives that back before it takes again; checkout() places a new
     * order and gives nothing back. See docs/discounts.md#vouchers.
     *
     * @param Coupon $voucher
     * @return int Cents.
     */
    private function voucherBalance(Coupon $voucher): int
    {
        $balance = $voucher->getBalance();
        $id = $this->storage->getOrderId();
        $order = $id === null ? null : $this->linkedOrder($id);

        if ($order === null || !$order->isRePlaceable()) {
            return $balance;
        }

        foreach ($order->getCaptures() as $capture) {
            if (
                $capture->isVoucherTake() &&
                $capture->getCouponId() === (int) $voucher->id
            ) {
                $balance += $capture->getAmount();
            }
        }

        return $balance;
    }

    /**
     * The order the cart is linked to, or null. A test seam beside
     * {@see newOrder()}.
     *
     * @param int $id What the storage's {@see CartStorageInterface::getOrderId()} says.
     * @return Order|null
     */
    protected function linkedOrder(int $id): ?Order
    {
        try {
            return Order::load($id);
        } catch (FetchException) {
            return null;
        }
    }

    /**
     * The voucher's code in force, or null. See docs/discounts.md#vouchers.
     *
     * @return DiscountCode|null
     */
    public function getVoucher(): ?DiscountCode
    {
        if (
            $this->voucherInForce() === null ||
            !($this->storage instanceof HoldsVoucherInterface)
        ) {
            return null;
        }

        return $this->storage->getVoucher();
    }

    /**
     * Take the voucher off the cart. A no-op without one, or without a slot
     * for it.
     *
     * @return void
     */
    public function removeVoucher(): void
    {
        if ($this->storage instanceof HoldsVoucherInterface) {
            $this->storage->setVoucher(null);
        }
    }

    /**
     * What the voucher in force would pay of the total, in cents: its
     * balance, up to the total. Taken off the voucher only at placing; the
     * total and the tax stay as they are. Back from the gateway, what it
     * took toward the cart's order still counts: re-placing gives that back
     * and takes it again.
     *
     * @return int
     */
    public function getVoucherPayment(): int
    {
        $voucher = $this->voucherInForce();

        if ($voucher === null) {
            return 0;
        }

        return min($voucher[1], max(0, $this->getTotal()));
    }

    /**
     * What is left to pay once the voucher has: the total less
     * {@see getVoucherPayment()}, in cents.
     *
     * @return int
     */
    public function getAmountDue(): int
    {
        return $this->getTotal() - $this->getVoucherPayment();
    }

    /**
     * The sum of the line totals, in cents.
     *
     * @return int
     */
    public function getSubTotal(): int
    {
        $cost = 0;

        foreach ($this->items() as $item) {
            $cost += $item->getPrice();
        }

        return $cost;
    }

    /**
     * @return int
     */
    public function getTotal(): int
    {
        $total =
            $this->getSubTotal() +
            $this->getFulfillmentCost() -
            $this->getReduction();

        // Only under exclusive pricing — inclusive prices already contain
        // their tax, and adding it here would charge it twice.
        if ($this->tax->addsTaxToTheTotal()) {
            $total += $this->getTax();
        }

        return $total;
    }

    /**
     * The tax on the lines that carry a rate, in cents — per line, on what is
     * left of the line after its share of the discount, rounded per line —
     * plus delivery's, on what is left of delivery after its share. Whether
     * it is in the total or on top of it is the shop's
     * {@see \Tnt\Ecommerce\Tax\PriceConvention}. See docs/tax.md.
     *
     * @see \Tnt\Ecommerce\Money
     * @return int
     */
    public function getTax(): int
    {
        $items = $this->items();

        // Shared by every line the coupon reaches, untaxed ones included —
        // the loop below skips those, but a share of the discount belongs to
        // them too, or the taxable lines would be taxed on less than the
        // customer paid. See Reach::split().
        $split = $this->reductionSplit();

        $tax = 0;

        foreach ($items as $index => $item) {
            $buyable = $item->getBuyable();

            if (!($buyable instanceof TaxableInterface)) {
                continue;
            }

            $tax += $this->tax->taxOn(
                $item->getPrice() - ($split['lines'][$index] ?? 0),
                $buyable->getTaxRate()
            );
        }

        return $tax +
            $this->tax->taxOnDelivery(
                $this->getFulfillmentCost() - $split['delivery']
            );
    }

    /**
     * What the coupon in force takes off, in cents — never more than it may
     * reach: the lines that take a discount, plus delivery for a coupon that
     * {@see ReachesDeliveryInterface reaches it}. Every coupon is held to
     * that, a shop's own too ({@see Reach::clamp()}). See
     * docs/discounts.md#what-a-coupon-reaches.
     *
     * @return int
     */
    public function getReduction(): int
    {
        $coupon = $this->getCoupon();

        if ($coupon === null) {
            return 0;
        }

        return Reach::of($this, $coupon)->clamp($coupon, $this);
    }

    /**
     * The reduction spread over what it reaches — a share per line, keyed
     * as {@see items()} is, and delivery's.
     *
     * @return array{lines: array<int, int>, delivery: int}
     */
    private function reductionSplit(): array
    {
        $coupon = $this->getCoupon();

        // Most carts carry no coupon: answer their nothing without reading
        // every line for it.
        if ($coupon === null) {
            return ['lines' => [], 'delivery' => 0];
        }

        $reach = Reach::of($this, $coupon);

        return $reach->splitFor($reach->clamp($coupon, $this), $coupon);
    }

    /**
     * Turn the cart into a placed order, in one go. Guest (null) and account
     * checkout are the same call; the order freezes its own copy of the money,
     * the identity, the addresses and the fulfillment attributes. See
     * docs/orders.md.
     *
     * @param CustomerInterface|null $customer
     * @param (Closure(OrderInterface): void)|null $callback
     * @return OrderInterface
     */
    public function checkout(
        ?CustomerInterface $customer = null,
        ?Closure $callback = null
    ): OrderInterface {
        $order = $this->newOrder();
        $order->created = $this->clock->now()->getTimestamp();

        return $this->place($order, $customer, $callback);
    }

    /**
     * Place an order from this cart, as {@see placeWithoutRedirect()} does,
     * and send the visitor to the provider's checkout when pay() asked for
     * that. The shipped redirector exits.
     *
     * @param Order $order
     * @param CustomerInterface|null $customer
     * @param (Closure(OrderInterface): void)|null $callback
     * @return OrderInterface
     *
     * @throws AlreadyPaid If money already arrived for this order.
     * @throws AlreadyCanceled If the shop canceled it.
     */
    public function place(
        Order $order,
        ?CustomerInterface $customer = null,
        ?Closure $callback = null
    ): OrderInterface {
        $placement = $this->placeWithoutRedirect($order, $customer, $callback);
        $url = $placement->redirectUrl();

        if ($url !== null) {
            $this->redirector->redirect($url);
        }

        return $placement->order;
    }

    /**
     * Place an order from this cart — a fresh one ({@see checkout()}), a
     * draft a project filled in progressively, or a placed-but-unpaid order
     * being re-placed. Placement copies the lines, freezes the money, the
     * convention and the fulfillment method with its attributes, freezes the
     * identity IF a customer is given (a draft's own identity columns are
     * left standing otherwise), makes the reference if there is none yet,
     * sets the state placed, links the cart to the order, dispatches
     * {@see Created}, calls pay() and records its outcome in the payment
     * ledger. Never redirects: the {@see Placement} says where the visitor
     * goes, so the caller can commit first. It writes only the columns it
     * freezes: save a project's own columns before, and save what $callback
     * or a Created listener sets yourself. See docs/orders.md and
     * docs/payment.md.
     *
     * @param Order $order
     * @param CustomerInterface|null $customer
     * @param (Closure(OrderInterface): void)|null $callback
     * @return Placement
     *
     * @throws AlreadyPaid If money already arrived for this order —
     *                     re-freezing it would rewrite what was paid for.
     * @throws AlreadyCanceled If the shop canceled it: a new basket is a new
     *                         order.
     */
    public function placeWithoutRedirect(
        Order $order,
        ?CustomerInterface $customer = null,
        ?Closure $callback = null
    ): Placement {
        // One source of truth: a draft may always be placed (its money never
        // arrived — pay() only runs after placement), anything already placed
        // only while Order::isRePlaceable() says so. Loud rather than a
        // silent no-op — a shop about to re-freeze a paid order is about to
        // lose an invoice. A canceled order has its own refusal: a caller
        // that catches AlreadyPaid shows the paid order, never a canceled one.
        if ($order->getState() === OrderState::Canceled) {
            throw AlreadyCanceled::order($order);
        }

        $rePlaced = $order->getState() !== OrderState::Draft;

        if ($rePlaced && !$order->isRePlaceable()) {
            throw AlreadyPaid::order($order);
        }

        // A voucher paid toward the payment under way: abandon that payment,
        // which gives the voucher back, before the order is frozen again and
        // the basket's voucher pays anew.
        if ($rePlaced && self::voucherTook($order)) {
            $this->ledger->abandon($order);

            if (!$order->isRePlaceable()) {
                throw AlreadyPaid::order($order);
            }
        }

        if ($customer instanceof Customer) {
            $customer->linkTo($this->users->getCurrentUserId());
        }

        $fulfillment = $this->getFulfillment();

        // Re-placement re-freezes the SAME row: its old lines go first, or
        // the copy below would stack a second basket on the first.
        if ($order->id !== null) {
            $order->clearItems();
        }

        $order->updated = $this->clock->now()->getTimestamp();
        $order->total = $this->getTotal();
        $order->subtotal = $this->getSubTotal();
        $order->reduction = $this->getReduction();

        // What of it came off delivery — delivery's tax was worked out on
        // the rest, and a breakdown of the order needs to know. The lines'
        // shares are frozen onto them below, from the same split.
        $split = $this->reductionSplit();
        $order->fulfillment_reduction = $split['delivery'];
        $order->fulfillment_cost = $this->getFulfillmentCost();
        $order->tax = $this->getTax();
        $order->delivery_vat_percentage = $this->tax->deliveryRate();

        // Only the shipped percentage coupon: what an edit scales the lines'
        // shares by. A fixed coupon, or a shop's own, leaves it NULL.
        $coupon = $this->getCoupon();
        $order->discount_percentage =
            $coupon instanceof Coupon &&
            $coupon->getType() === CouponType::Percentage
                ? $coupon->getPercentage()
                : null;

        // The convention travels with the order — "was this total gross or
        // net" is not recoverable from the numbers alone.
        $order->prices = $this->tax->convention()->value;
        $order->fulfillment_method = $fulfillment?->getId();

        // The order's own copy: the cart holding these dies long before
        // anybody fulfills the order.
        $order->fulfillment_attributes = self::frozenFulfillmentAttributes(
            $fulfillment
        );

        $order->state = OrderState::Placed->value;

        // No current attempt until pay() starts one — earlier attempts keep
        // their entries, and their money still counts. With none current the
        // status is pending, or whatever money already on the ledger says.
        $order->payment_id = null;
        $order->payment_status = $this->ledger->derive($order)->value;

        // Set here so a new row never inserts a NULL balance; the ledger
        // rewrites it when the money moves.
        $order->balance = $order->balanceFromEntries();

        $order->discount = $this->getDiscount();

        $columns = self::PLACED_COLUMNS;

        if ($customer !== null) {
            // The foreign key answers "whose account"; freezeCustomer() takes
            // the order's own copy of who placed it and where it went, the
            // only thing safe to print. With no customer both stay as the
            // draft wrote them — a guest draft already carries its identity.
            $order->customer = $customer;
            $order->freezeCustomer($customer);
            $columns = [
                ...$columns,
                'customer',
                ...Order::frozenIdentityColumns(),
            ];
        }

        // Inserts a new order whole.
        $order->saveColumns(...$columns);

        // The reference is made once and kept: a re-placed order stays the
        // order the customer was quoted.
        if ((string) $order->order_id === '') {
            $order->order_id = $this->references->reference($order);
            $order->saveColumns('order_id');
        }

        // Copy every cart line onto the order. Read the lines once: the
        // second pass below walks the same list, and a storage answers items()
        // with a query.
        $cartItems = $this->items();

        /** @var array<string, \Tnt\Ecommerce\Model\OrderItem> $frozen */
        $frozen = [];

        foreach ($cartItems as $index => $item) {
            $line = $order->add($item);

            // Its share of the reduction, keyed as items() is: the shares
            // add up to the reduction less what came off delivery.
            $line->reduction = $split['lines'][$index] ?? 0;
            $line->save();

            $frozen[$item->getId()] = $line;
        }

        // Then the parent/child links, once every line has a row — a deposit
        // may well be copied before the crate it hangs off. A link whose
        // parent is not on this order is dropped rather than half-written.
        foreach ($cartItems as $item) {
            $parent = $item->getParent();

            if ($parent === null) {
                continue;
            }

            $line = $frozen[$item->getId()] ?? null;
            $parentLine = $frozen[$parent->getId()] ?? null;

            if ($line === null || $parentLine === null) {
                continue;
            }

            $line->setParent($parentLine);
        }

        // The cart→order link — what the Paid reaction follows back to
        // soft-delete this cart once the money arrives.
        $this->storage->setOrderId((int) $order->id);

        // Created means placement — a re-placed order announces itself again,
        // so a listener on it must be idempotent per order id. It stands for
        // the new balance too: placing dispatches no BalanceChanged.
        $this->events->dispatch(new Created($order, $rePlaced));

        if ($callback) {
            call_user_func($callback, $order);
        }

        // The voucher pays first; the gateway charges what is still due.
        $voucher = $this->voucherInForce();
        $took =
            $voucher === null
                ? null
                : $this->ledger->takeVoucher($order, $voucher[0]);

        // Paid in full by the voucher: no gateway, no attempt.
        if ($took !== null && $order->getOutstanding() === 0) {
            return new Placement($order, new PaymentSettled($took));
        }

        try {
            $outcome = $this->payment->pay($order);
        } catch (Throwable $thrown) {
            if ($took !== null) {
                $this->ledger->giveBackVouchers($order);
            }

            throw $thrown;
        }

        // Recorded before the redirect — the shipped redirector exits.
        $this->ledger->start($order, $this->payment->provider(), $outcome);

        return new Placement($order, $outcome);
    }

    /**
     * Whether a voucher's take on the order stands, not given back.
     *
     * @param Order $order
     * @return bool
     */
    private static function voucherTook(Order $order): bool
    {
        foreach ($order->getCaptures() as $capture) {
            if ($capture->isVoucherTake()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The method's *required* attributes, as the JSON object the order will
     * carry; null when no method was chosen or it requires nothing. See
     * docs/fulfillment.md.
     *
     * @param FulfillmentInterface|null $fulfillment
     * @return string|null
     *
     * @throws \Tnt\Ecommerce\Fulfillment\MissingAttribute If a required
     *                                                     attribute was never
     *                                                     set.
     * @throws \JsonException If an attribute holds a value JSON cannot carry.
     */
    private static function frozenFulfillmentAttributes(
        ?FulfillmentInterface $fulfillment
    ): ?string {
        if ($fulfillment === null) {
            return null;
        }

        $required = $fulfillment->requireAttributes();

        if ($required === []) {
            return null;
        }

        $attributes = [];

        foreach ($required as $name) {
            $attributes[$name] = $fulfillment->getAttribute($name);
        }

        // The same canonical encoding the line options use — one JSON
        // convention per package, not two that disagree about escaping.
        return LineOptions::canonical($attributes);
    }

    /**
     * The empty order {@see checkout()} is about to fill in. A test seam:
     * override with an Order whose save() and add() keep to memory, and the
     * whole of checkout() runs without a database.
     *
     * @return Order
     */
    protected function newOrder(): Order
    {
        return new Order();
    }
}
