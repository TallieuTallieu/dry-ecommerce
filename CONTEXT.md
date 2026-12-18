# dry-ecommerce

The e-commerce building blocks a DRY shop orders, pays and gives money back
with.

## Money on an order

**Payment status**:
What happened to the customer's payment, as the payment provider and the
refunds report it. Editing an order's total never changes it.
_Avoid_: Order status, payment state

**Net**:
The money the shop kept on an order: paid, less what was refunded and credited.
_Avoid_: Received, amount paid

**Balance**:
An order's total less its net; a canceled order's is 0 less its net. Above
zero is money still to come in, below zero is money to give back. It does not
know why: a refund on an unchanged total raises it too.
_Avoid_: Outstanding (that is the balance floored at zero), difference, coupon
balance

**Refund**:
Money returned to the customer through the payment provider. It changes the
payment status.
_Avoid_: Credit, give-back

**Credit**:
Money given back to the customer in another way, such as a discount code or
a new voucher. It
lowers net and the balance, and never counts as a refund.
_Avoid_: Refund, difference credited

**Payment position**:
Where an order's money stands for staff: canceled, else its payment status,
and for a paid order also its balance. A partially refunded order does not
read the balance.
_Avoid_: Settlement, payment standing

**Balance due**:
The payment position of a paid order whose balance is above zero: the total
rose after payment.
_Avoid_: Owing (the balance filter for any order above zero)

**To give back**:
The payment position of a paid order whose balance is below zero: the total
came down after payment, and nothing was refunded or credited for it yet. As
an amount it also counts a canceled order's money: its balance below zero,
though its position reads canceled.
_Avoid_: To refund

**Canceled order**:
An order the shop ended after it was placed. It owes nothing, so all the
money it kept is to give back, including money that arrives after the
cancel; its payment status still says what the payment did, but it is never
bought: money arriving does not make it an order to fulfil.
Its payment position reads "Canceled by shop".
_Avoid_: Canceled payment (the payment status `canceled`, an attempt
withdrawn by the shop or backed out of by the customer, which reads
"Payment canceled")

**Abandoned attempt**:
A live payment attempt the shop ended, through the gateway when it can
withdraw it. It reads canceled from then on, whatever is reported, but money
that still arrives on it counts.
_Avoid_: Withdrawn link, canceled attempt

**Supplement**:
A payment for the balance due, beside the order's first payment. Started by
`startSupplement()`, as one more attempt on the order: the order keeps
reading paid, and one is live at a time.
_Avoid_: Top-up

## Discounts

**Coupon balance**:
What is left to spend on a fixed coupon or a voucher. It belongs to the
coupon, never to an order: a voucher's takes lower it; its give-backs, and
a take credited back onto it when a paid order is canceled, raise it again.
_Avoid_: Balance (that is an order's), credit, remaining value

**Voucher**:
A coupon worth money: its code pays an order at placing, from its coupon
balance, and takes nothing off the total or the VAT base.
_Avoid_: Fixed coupon (a reduction), credit, gift card (one use of it)

**Take**:
What a voucher paid toward an order at placing: a capture under the provider
`voucher` with the method `store_voucher`, its coupon balance lowered by as
much.
_Avoid_: Redemption (a reduction coupon's), voucher payment (the cart's
figure before placing)

**Give-back**:
A take undone: a `capture_reversed` under the take's reference, the money
back on the coupon balance. It reads as if the take never happened; it is
no refund and no credit.
_Avoid_: Refund, credit, to give back (an order's payment position)
