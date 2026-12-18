<?php

declare(strict_types=1);

/*
 * What the money columns are declared as.
 *
 * Money is an int number of cents, so the columns that store it have to be an
 * integer type wide enough for one. `bigint` is that type: `int` stops at
 * 2,147,483,647 cents, which is narrower than the `decimal(10,2)` it replaced,
 * and MySQL would truncate a large order rather than refuse it. That reasoning
 * only holds while the columns stay `bigint`, and nothing enforced it — the
 * type was checked by hand against the container once and then left to the
 * next reader to notice.
 *
 * These tests build the real revisions and read the statement they would run.
 * `DatabaseRevision::execute()` is the only step that needs a database, and
 * Tests\Support\CapturesRevisionSql replaces it, so this runs with the
 * container stopped like the rest of tests/Unit.
 *
 * What is therefore covered here is the declaration, not the round trip. That
 * MySQL 8.0.34 gives back the full signed 64-bit range through a bigint column
 * is a property of MySQL rather than of this package, and testing it needs a
 * booted Dry application and a live connection, which the suite does not have.
 */

use Tests\Support\CapturingAddBalanceToOrderTable;
use Tests\Support\CapturingAddBoxToAddresses;
use Tests\Support\CapturingAddCanceledAtToOrderTable;
use Tests\Support\CapturingAddCartLifecycleColumns;
use Tests\Support\CapturingAddCouponToPaymentEntry;
use Tests\Support\CapturingAddDeliveryVatAndDiscountPercentageToOrderTable;
use Tests\Support\CapturingAddFulfillmentAttributesToOrderTable;
use Tests\Support\CapturingAddFulfillmentReductionToOrderTable;
use Tests\Support\CapturingAddIndexesToEcommerceTables;
use Tests\Support\CapturingAddOptionsToLineTables;
use Tests\Support\CapturingAddOrderDetailColumns;
use Tests\Support\CapturingAddOrderLineIndexes;
use Tests\Support\CapturingAddOrderStateColumn;
use Tests\Support\CapturingAddParentToLineTables;
use Tests\Support\CapturingAddPaymentMethodToPaymentEntry;
use Tests\Support\CapturingAddReductionAndTitleToOrderItemTable;
use Tests\Support\CapturingAddUuidToOrderTable;
use Tests\Support\CapturingAddVariantToLineTables;
use Tests\Support\CapturingAddVatPercentageToOrderItem;
use Tests\Support\CapturingAddVoucherToCartTable;
use Tests\Support\CapturingCreateAddressTable;
use Tests\Support\CapturingDropAddressNameColumns;
use Tests\Support\CapturingCreateCouponRedemptionTable;
use Tests\Support\CapturingCreateCouponTable;
use Tests\Support\CapturingCreateCustomerTable;
use Tests\Support\CapturingCreateOrderItemTable;
use Tests\Support\CapturingCreateOrderLogTable;
use Tests\Support\CapturingCreateOrderTable;
use Tests\Support\CapturingCreateOrderSequenceTable;
use Tests\Support\CapturingCreatePaymentEntryTable;
use Tests\Support\CapturingMakeCustomerUserUnique;
use Tests\Support\CapturingMakeDiscountCodeUnique;
use Tests\Support\CapturingMakeOrderBalanceNotNull;
use Tests\Support\CapturingMakeOrderCustomerNullable;
use Tests\Support\CapturingMakeOrderPlacementColumnsNullable;
use Tests\Support\CapturingMakeOrderStateDefaultDraft;
use Tnt\Dbi\QueryBuilder;
use Tnt\Ecommerce\Address\AddressType;

/**
 * @return string
 */
function orderTableSql(): string
{
    $revision = new CapturingCreateOrderTable(new QueryBuilder());
    $revision->up();

    return $revision->sql;
}

/**
 * @return string
 */
function orderItemTableSql(): string
{
    $revision = new CapturingCreateOrderItemTable(new QueryBuilder());
    $revision->up();

    return $revision->sql;
}

/**
 * @return string
 */
function customerTableSql(): string
{
    $revision = new CapturingCreateCustomerTable(new QueryBuilder());
    $revision->up();

    return $revision->sql;
}

/**
 * @return string
 */
function addressTableSql(): string
{
    $revision = new CapturingCreateAddressTable(new QueryBuilder());
    $revision->up();

    return $revision->sql;
}

it('declares the customer account column as a nullable int', function (): void {
    // Nullable because guest checkout is a first-class path: a customer with no
    // account is the ordinary case, not a broken row.
    expect(customerTableSql())->toContain('`user` INT(11) NULL');
});

it('puts no foreign key on the customer account column', function (): void {
    // The one relation in this package with no database-level constraint behind
    // it, and the reason is that the table it would point at belongs to
    // dry-accounts — a supported pairing, not a dependency. A shop selling
    // without accounts has no such table, and MySQL refuses a constraint
    // against a table that is not there, so declaring one would break the
    // migrator on exactly the shops the nullable column exists to keep working.
    //
    // Asserted on the whole statement rather than on the column, because any
    // FOREIGN KEY appearing here at all would be the mistake.
    expect(customerTableSql())->not->toContain('FOREIGN KEY');
});

it('still constrains the relations it does own', function (): void {
    // The corollary, so the test above cannot be satisfied by dropping foreign
    // keys everywhere. An order's customer is this package's own table and
    // keeps a real key.
    expect(orderTableSql())->toContain('FOREIGN KEY');
    expect(orderTableSql())->toContain('REFERENCES `ecommerce_customer`');
});

it('declares every order money column as a bigint', function (
    string $column
): void {
    expect(orderTableSql())->toContain('`' . $column . '` BIGINT(20)');
})->with(['total', 'subtotal', 'reduction', 'fulfillment_cost', 'tax']);

it('keeps the business identity on the account', function (
    string $column
): void {
    // Company name and VAT number together, on the customer rather than on an
    // address: an account can be opened in the name of a business, and that is
    // one identity rather than two facts that travel together.
    expect(customerTableSql())->toContain('`' . $column . '` VARCHAR(255)');
})->with(['company', 'vat']);

it('marks which address a checkout takes by default', function (): void {
    // The mark lives on the address rather than as two columns on the
    // customer pointing back at it: one place to keep in step instead of two,
    // and no way for a customer to point at somebody else's address.
    expect(addressTableSql())->toContain('`is_default` INT(1)');
});

it('records the convention an order was priced under', function (): void {
    // Not a money column, and not derivable from the money columns either:
    // whether a total is gross or net cannot be recovered from the figures.
    expect(orderTableSql())->toContain('`prices` VARCHAR(255)');
});

it('declares the order line price as a bigint', function (): void {
    expect(orderItemTableSql())->toContain('`price` BIGINT(20)');
});

it('leaves no decimal column on either money table', function (): void {
    // The type these columns were before cents. A money column that goes back
    // to decimal takes the fractional part of a cent with it, so it is worth
    // failing on the word itself rather than on one column name.
    expect(orderTableSql())->not->toContain('DECIMAL');
    expect(orderItemTableSql())->not->toContain('DECIMAL');
});

it('gives the address book a column for each field', function (
    string $column
): void {
    expect(addressTableSql())->toContain('`' . $column . '` VARCHAR(255)');
})->with(['type', 'street', 'number', 'postal_code', 'city', 'country']);

it('ties every address to the customer whose book it is', function (): void {
    // A real foreign key, unlike ecommerce_customer.user: the table it points
    // at is this package's own and is always there.
    expect(addressTableSql())->toContain('`customer` INT(11)');
    expect(addressTableSql())->toContain('REFERENCES `ecommerce_customer`');
});

it('has taken the address columns off the customer', function (
    string $column
): void {
    // Ten columns that fixed a customer at one billing and one shipping
    // address for ever. Their replacement is ecommerce_address, and leaving
    // these behind would leave two places to write an address to and no way to
    // tell which one a shop had used.
    expect(customerTableSql())->not->toContain('`' . $column . '`');
})->with([
    'address_street',
    'address_number',
    'address_postal_code',
    'address_city',
    'address_country',
    'shipping_first_name',
    'shipping_last_name',
    'shipping_street',
    'shipping_number',
    'shipping_postal_code',
    'shipping_city',
    'shipping_country',
]);

/**
 * Every statement the box revision would run, in order.
 *
 * @return array<int, string>
 */
function boxRevisionStatements(): array
{
    $revision = new CapturingAddBoxToAddresses(new QueryBuilder());
    $revision->up();

    return $revision->statements;
}

it('freezes an address onto the order as columns', function (
    string $column
): void {
    // Read off the enum that writes them, so this fails if the two ever stop
    // agreeing rather than passing against a hand-copied list.
    //
    // Against the CREATE *and* the appended ALTERs, because that is what the
    // schema is: `box` was added by revision 24 (sc-11448), and the pinned
    // CreateOrderTable above must never grow a column to match.
    $schema = implode(' ', [orderTableSql(), ...boxRevisionStatements()]);

    expect($schema)->toContain('`' . $column . '` VARCHAR(255)');
})->with(
    array_merge(
        AddressType::Billing->columns(),
        AddressType::Shipping->columns()
    )
);

it('leaves the pinned order table alone when a column is added', function (
    string $column
): void {
    // The other half of the rule: an appended revision is how the schema
    // grows, and revision 4 is history. If `box` ever turns up in the CREATE,
    // an existing shop runs an ALTER for a column it already has.
    expect(orderTableSql())->not->toContain($column);
})->with(['billing_box', 'shipping_box']);

it(
    'gives the address book and both frozen blocks a bus number',
    function (): void {
        // sc-11448: one ALTER per table, address book first, and the order gets
        // both its frozen copies in a single statement.
        $statements = boxRevisionStatements();

        expect($statements)->toHaveCount(2);
        expect($statements[0])->toContain('ALTER TABLE `ecommerce_address`');
        expect($statements[0])->toContain('ADD `box` VARCHAR(255)');
        expect($statements[1])->toContain('ALTER TABLE `ecommerce_order`');
        expect($statements[1])->toContain('ADD `billing_box` VARCHAR(255)');
        expect($statements[1])->toContain('ADD `shipping_box` VARCHAR(255)');
    }
);

it('hangs a line off another line on both line tables', function (): void {
    // sc-11448: the cart side had nowhere to put a deposit's parent, so a
    // host rebuilt the relationship from line options on every basket render.
    // Both tables, because the fact has to survive the freeze at checkout.
    $revision = new CapturingAddParentToLineTables(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(2);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_cart_item`'
    );
    expect($revision->statements[1])->toContain(
        'ALTER TABLE `ecommerce_order_item`'
    );

    foreach ($revision->statements as $statement) {
        expect($statement)->toContain('ADD `parent` INT(11) NULL');

        // The self reference, and SET NULL rather than CASCADE: InnoDB does
        // not run cascades on a self-referencing foreign key, so taking the
        // children out is the storage's job and the constraint only stops a
        // line pointing at a row that is gone.
        expect($statement)->toContain('FOREIGN KEY (`parent`)');
        expect($statement)->toContain('ON DELETE SET NULL');
    }
});

it('gives both line tables a variant column', function (): void {
    // The variant's id is a column of its own, beside the options rather
    // than inside their JSON; the order line adds the title it was sold
    // under. Binary collation: `variant` is half the cart's merge key.
    $revision = new CapturingAddVariantToLineTables(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(2);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_cart_item`'
    );
    expect($revision->statements[0])->toContain('ADD `variant` VARCHAR(64)');
    expect($revision->statements[0])->toContain('utf8mb4_bin');
    expect($revision->statements[0])->not->toContain('variant_title');

    expect($revision->statements[1])->toContain(
        'ALTER TABLE `ecommerce_order_item`'
    );
    expect($revision->statements[1])->toContain('ADD `variant` VARCHAR(64)');
    expect($revision->statements[1])->toContain(
        'ADD `variant_title` VARCHAR(255) NULL'
    );
});

it(
    'indexes the buyable on order lines, and the fulfillment method',
    function (): void {
        // sc-11448: "which orders contain this product" was a full scan, which a
        // 21-day availability calendar asks hundreds of times for one page.
        $revision = new CapturingAddOrderLineIndexes(new QueryBuilder());
        $revision->up();

        expect($revision->statements)->toHaveCount(2);
        expect($revision->statements[0])->toContain(
            'ADD INDEX `idx_item_class_item_id_order` ' .
                '(`item_class`, `item_id`, `order`)'
        );
        expect($revision->statements[1])->toContain(
            'ADD INDEX `idx_fulfillment_method` (`fulfillment_method`)'
        );
    }
);

it('keeps the order foreign key its own index', function (): void {
    // Why the composite leads on `item_class` and not on `order`: InnoDB
    // silently drops the implicit index behind a foreign key once another
    // index leads with the same column, and AddIndexesToEcommerceTables had
    // to hand it back by name on the way down. Leading elsewhere means this
    // revision never takes it in the first place.
    $revision = new CapturingAddOrderLineIndexes(new QueryBuilder());
    $revision->down();

    foreach ($revision->statements as $statement) {
        expect($statement)->not->toContain('fk_ecommerce_order_item');
    }
});

it('records the identity the order was placed with', function (
    string $column
): void {
    expect(orderTableSql())->toContain('`' . $column . '` VARCHAR(255)');
})->with(['first_name', 'last_name', 'email', 'company', 'vat']);

it('has taken the recipient name off the address concept', function (): void {
    // sc-11257: an address is purely a where. Who placed the order is frozen
    // once, on the order itself — the name columns on the address book and on
    // the frozen blocks said it twice more, for a recipient concept no shop
    // shipping today uses. One ALTER per table, address book first.
    $revision = new CapturingDropAddressNameColumns(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(2);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_address`'
    );
    expect($revision->statements[0])->toContain('DROP COLUMN `first_name`');
    expect($revision->statements[0])->toContain('DROP COLUMN `last_name`');

    expect($revision->statements[1])->toContain(
        'ALTER TABLE `ecommerce_order`'
    );

    foreach (
        [
            'billing_first_name',
            'billing_last_name',
            'shipping_first_name',
            'shipping_last_name',
        ]
        as $column
    ) {
        expect($revision->statements[1])->toContain(
            'DROP COLUMN `' . $column . '`'
        );
    }
});

it('still creates the name columns the drop relies on', function (
    string $column
): void {
    // Pinned history: the create-table revisions run before the drop on a
    // fresh install, so they must keep building the table as it stood when
    // shops first ran them — or the drop finds nothing to drop and the
    // migrator halts.
    expect(addressTableSql())->toContain('`' . $column . '` VARCHAR(255)');
    expect(orderTableSql())->toContain(
        '`billing_' . $column . '` VARCHAR(255)'
    );
    expect(orderTableSql())->toContain(
        '`shipping_' . $column . '` VARCHAR(255)'
    );
})->with(['first_name', 'last_name']);

it('never points an order at the address book', function (): void {
    // The whole of sc-11172 in one assertion. A foreign key here would make
    // the order read through to a row the customer can edit and delete, and an
    // invoice cannot be backed by a mutable row.
    expect(orderTableSql())->not->toContain('`ecommerce_address`');
});

it(
    'adds the fulfillment attributes as a nullable text column',
    function (): void {
        // An appended revision, so it alters the existing table rather than being
        // folded into CreateOrderTable: Oak's migrator counts revisions, and a
        // shop that has already run the create must reach this schema through an
        // ALTER at the end of the list. Nullable text, because which attributes a
        // method requires is the method's own business — the schema cannot hold
        // columns it has never heard of, and an order whose method asked nothing
        // has nothing to hold.
        $revision = new CapturingAddFulfillmentAttributesToOrderTable(
            new QueryBuilder()
        );
        $revision->up();

        expect($revision->sql)->toContain('ALTER TABLE `ecommerce_order`');
        expect($revision->sql)->toContain('`fulfillment_attributes` TEXT NULL');
    }
);

it('adds the options column to both line tables', function (): void {
    // One revision, two ALTERs, because the column means the same thing on
    // both tables and neither is any use without the other: the cart line
    // carries the selection, checkout copies it onto the order line. Nullable
    // text like fulfillment_attributes, and for the same reason — which
    // options a shop offers is its own business, and NULL is what every
    // pre-options line already holds, so old lines and new no-options lines
    // read the same.
    $revision = new CapturingAddOptionsToLineTables(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(2);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_cart_item`'
    );
    expect($revision->statements[1])->toContain(
        'ALTER TABLE `ecommerce_order_item`'
    );

    foreach ($revision->statements as $statement) {
        expect($statement)->toContain(
            '`options` TEXT COLLATE utf8mb4_bin NULL'
        );
    }
});

it('compares the options column exactly, not by collation', function (): void {
    // The column is half the merge key: CartItemRepository::forBuyable() finds
    // a line by comparing it to the canonical string. dry-dbi builds tables
    // COLLATE utf8mb4_0900_ai_ci, under which MySQL reads `No Goat` = `no goat`
    // and `crème` = `creme` — so a second selection would merge into the first
    // line and be silently discarded, keeping the first line's stored JSON.
    // Verified against MySQL 8.0.34: ai_ci answers 1 to both comparisons,
    // utf8mb4_bin answers 0.
    //
    // Asserted on the collation alone rather than the whole column, so this
    // fails on it going missing however the rest of the declaration is spelled.
    $revision = new CapturingAddOptionsToLineTables(new QueryBuilder());
    $revision->up();

    foreach ($revision->statements as $statement) {
        expect($statement)->toContain('COLLATE utf8mb4_bin');
    }
});

it(
    'makes the order customer column nullable and keeps the key',
    function (): void {
        // sc-11260: a guest order has no customer row — null is the guest, not a
        // throwaway row. One CHANGE, and deliberately no touch on the foreign
        // key: a non-null value must still name a real customer.
        $revision = new CapturingMakeOrderCustomerNullable(new QueryBuilder());
        $revision->up();

        expect($revision->sql)->toContain('ALTER TABLE `ecommerce_order`');
        expect($revision->sql)->toContain(
            'CHANGE `customer` `customer` INT(11) NULL'
        );
        expect($revision->sql)->not->toContain('FOREIGN KEY');
    }
);

it(
    'adds the state column and backfills existing orders placed',
    function (): void {
        // Two statements through two seams: the ALTER through the builder, the
        // backfill as raw SQL — the builder speaks DDL, not UPDATE. The default
        // '' is what rows written by pre-state code get, and '' reads as placed,
        // which is true of every order such code writes.
        $revision = new CapturingAddOrderStateColumn(new QueryBuilder());
        $revision->up();

        expect($revision->statements)->toHaveCount(2);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_order`'
        );
        expect($revision->statements[0])->toContain(
            "`state` VARCHAR(255) NOT NULL DEFAULT ''"
        );
        expect($revision->statements[1])->toBe(
            "UPDATE `ecommerce_order` SET `state` = 'placed'"
        );
    }
);

it('makes every column placement writes nullable', function (
    string $column,
    string $type
): void {
    // NULL is "not filled in yet" — a draft is written progressively, a guest
    // freezes no identity, and until this revision a partial insert leaned on
    // MySQL's loose sql_mode inventing ''. The readers cast, so NULL and ''
    // answer the same.
    $revision = new CapturingMakeOrderPlacementColumnsNullable(
        new QueryBuilder()
    );
    $revision->up();

    expect($revision->sql)->toContain('ALTER TABLE `ecommerce_order`');
    expect($revision->sql)->toContain(
        sprintf('CHANGE `%s` `%s` %s NULL', $column, $column, $type)
    );
})->with([
    ['order_id', 'VARCHAR(255)'],
    ['payment_id', 'VARCHAR(255)'],
    ['prices', 'VARCHAR(255)'],
    ['payment_status', 'VARCHAR(255)'],
    ['first_name', 'VARCHAR(255)'],
    ['email', 'VARCHAR(255)'],
    ['vat', 'VARCHAR(255)'],
    ['billing_street', 'VARCHAR(255)'],
    ['billing_country', 'VARCHAR(255)'],
    ['shipping_street', 'VARCHAR(255)'],
    ['shipping_country', 'VARCHAR(255)'],
    ['total', 'BIGINT(20)'],
    ['subtotal', 'BIGINT(20)'],
    ['reduction', 'BIGINT(20)'],
    ['fulfillment_cost', 'BIGINT(20)'],
    ['tax', 'BIGINT(20)'],
]);

it('leaves the lifecycle columns out of the nullable pass', function (): void {
    // created/updated are always written, state has its '' default, and the
    // already-nullable columns have their own revisions. Widening any of them
    // here would be search-and-replace, not a decision.
    $revision = new CapturingMakeOrderPlacementColumnsNullable(
        new QueryBuilder()
    );
    $revision->up();

    expect($revision->sql)->not->toContain('`created`');
    expect($revision->sql)->not->toContain('`updated`');
    expect($revision->sql)->not->toContain('`state`');
    expect($revision->sql)->not->toContain('`customer`');
});

it('gives the cart its afterlife columns', function (): void {
    // One revision, four columns that only mean something together: the
    // order link (provenance), the token (what the cookie holds), the
    // soft-delete mark, and the attribute bag that moved off the session.
    $revision = new CapturingAddCartLifecycleColumns(new QueryBuilder());
    $revision->up();

    expect($revision->sql)->toContain('ALTER TABLE `ecommerce_cart`');
    expect($revision->sql)->toContain('ADD `order` INT(11) NULL');
    expect($revision->sql)->toContain('ADD `token` VARCHAR(64) NULL');
    expect($revision->sql)->toContain('ADD `deleted` INT(11) NULL');
    expect($revision->sql)->toContain('ADD `fulfillment_attributes` TEXT NULL');
});

it('lets a reaped order leave its cart standing', function (): void {
    // ON DELETE SET NULL, not CASCADE: deleting an order (the draft reaper)
    // must not take a living basket with it — and not RESTRICT either, or
    // the reaper could never delete a linked draft at all.
    $revision = new CapturingAddCartLifecycleColumns(new QueryBuilder());
    $revision->up();

    expect($revision->sql)->toContain('REFERENCES `ecommerce_order`');
    expect($revision->sql)->toContain('ON DELETE SET NULL');
});

it('lets a token name at most one cart', function (): void {
    // Unique, because the token is the cart's whole identity to a cookie;
    // nullable stays possible — every pre-revision cart has none, and MySQL
    // uniques ignore NULLs.
    $revision = new CapturingAddCartLifecycleColumns(new QueryBuilder());
    $revision->up();

    expect($revision->sql)->toContain('UNIQUE (`token`)');
});

it('indexes the columns the repositories filter on', function (): void {
    // sc-11263: the package defined no indexes at all, so every repository
    // filter below was a full table scan. One ALTER per table, hottest
    // first. The composite column orders are load-bearing — each leading
    // column is the one the query equality-matches first, and the trailing
    // `created` serves the ORDER BY created DESC that init() adds.
    $revision = new CapturingAddIndexesToEcommerceTables(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(5);

    // StockItemRepository::forBuyable(): the FK index on `stock` alone is
    // nearly worthless (one or two stocks per shop); the buyable columns
    // are the selective part, and the `stock` prefix keeps forStock() served.
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_stock_item`'
    );
    expect($revision->statements[0])->toContain(
        'ADD INDEX `idx_stock_item_class_item_id` ' .
            '(`stock`, `item_class`, `item_id`)'
    );

    // byPaymentId() (the webhook), byOrderId() (the public reference),
    // placed()/drafts() with the created sort, forCustomer() with the same
    // sort, and the admin's frozen-email lookup.
    expect($revision->statements[1])->toContain(
        'ALTER TABLE `ecommerce_order`'
    );
    expect($revision->statements[1])->toContain(
        'ADD INDEX `idx_payment_id` (`payment_id`)'
    );
    expect($revision->statements[1])->toContain(
        'ADD INDEX `idx_order_id` (`order_id`)'
    );
    expect($revision->statements[1])->toContain(
        'ADD INDEX `idx_state_created` (`state`, `created`)'
    );
    expect($revision->statements[1])->toContain(
        'ADD INDEX `idx_customer_created` (`customer`, `created`)'
    );
    expect($revision->statements[1])->toContain(
        'ADD INDEX `idx_email` (`email`)'
    );

    // DiscountCodeRepository::byCode() — every coupon submission.
    expect($revision->statements[2])->toContain(
        'ALTER TABLE `ecommerce_discount_code`'
    );
    expect($revision->statements[2])->toContain(
        'ADD INDEX `idx_code` (`code`)'
    );

    // CustomerRepository::byUser() — the address-book lookup, plus its
    // sort — and byEmail(), how an admin finds a customer's orders.
    expect($revision->statements[3])->toContain(
        'ALTER TABLE `ecommerce_customer`'
    );
    expect($revision->statements[3])->toContain(
        'ADD INDEX `idx_user_created` (`user`, `created`)'
    );
    expect($revision->statements[3])->toContain(
        'ADD INDEX `idx_email` (`email`)'
    );

    expect($revision->statements[4])->toContain(
        'ALTER TABLE `ecommerce_stock`'
    );
});

it('constrains only the stock hid unique', function (): void {
    // The one UNIQUE in the revision, and it is integrity rather than speed:
    // hid is how StockWorker addresses a stock, so a duplicate already makes
    // byHid() ambiguous, and the table holds a handful of hand-made rows.
    // Everywhere else plain indexes on purpose — order_id ('' on every
    // unplaced draft), payment_id ('' before payment), code and the stock
    // lines (existing shop data may hold duplicates, and the migration must
    // not be the thing that finds out).
    $revision = new CapturingAddIndexesToEcommerceTables(new QueryBuilder());
    $revision->up();

    expect($revision->statements[4])->toContain(
        'ADD CONSTRAINT `uq_hid` UNIQUE (`hid`)'
    );

    foreach ($revision->statements as $i => $statement) {
        if ($i !== 4) {
            expect($statement)->not->toContain('UNIQUE');
        }
    }
});

it('drops on the way down exactly what it added', function (): void {
    // down() names the same identifiers up() created, reverse table order,
    // so migrating down and up again is clean — verified against the compose
    // MySQL 8.0.34, which is also where the FK re-adds below come from.
    $revision = new CapturingAddIndexesToEcommerceTables(new QueryBuilder());
    $revision->down();

    expect($revision->statements)->toHaveCount(5);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_stock`'
    );
    expect($revision->statements[0])->toContain('DROP INDEX `uq_hid`');
    expect($revision->statements[1])->toContain('DROP INDEX `idx_email`');
    expect($revision->statements[1])->toContain(
        'DROP INDEX `idx_user_created`'
    );
    expect($revision->statements[2])->toContain('DROP INDEX `idx_code`');

    foreach (
        [
            'idx_email',
            'idx_customer_created',
            'idx_state_created',
            'idx_order_id',
            'idx_payment_id',
        ]
        as $identifier
    ) {
        expect($revision->statements[3])->toContain(
            'DROP INDEX `' . $identifier . '`'
        );
    }

    expect($revision->statements[4])->toContain(
        'DROP INDEX `idx_stock_item_class_item_id`'
    );
});

it('hands each foreign key its index back on the way down', function (): void {
    // Adding an index whose leftmost column is a foreign key's column makes
    // InnoDB silently drop the implicit index behind the constraint as
    // redundant — so down() cannot just drop what up() added: MySQL refuses
    // ("needed in a foreign key constraint") unless the same statement gives
    // the constraint an index again, under the implicit index's own name.
    $revision = new CapturingAddIndexesToEcommerceTables(new QueryBuilder());
    $revision->down();

    expect($revision->statements[3])->toContain(
        'ADD INDEX `fk_ecommerce_order_customer_ecommerce_customer_id` ' .
            '(`customer`)'
    );
    expect($revision->statements[4])->toContain(
        'ADD INDEX `fk_ecommerce_stock_item_stock_ecommerce_stock_id` ' .
            '(`stock`)'
    );
});

it('holds every account to one customer row', function (): void {
    // sc-11258: UNIQUE on ecommerce_customer.user — the schema now enforces
    // what was convention, and it is the lock Customer::forUser() leans on
    // when two requests race the same insert. The column stays nullable and
    // MySQL uniques ignore NULLs, so every guest-era row is untouched.
    $revision = new CapturingMakeCustomerUserUnique(new QueryBuilder());
    $revision->up();

    expect($revision->sql)->toContain('ALTER TABLE `ecommerce_customer`');
    expect($revision->sql)->toContain(
        'ADD CONSTRAINT `uq_user` UNIQUE (`user`)'
    );
});

it('drops the composite the unique makes redundant', function (): void {
    // The judgement call, recorded: revision 17's idx_user_created existed to
    // serve byUser() plus its created DESC sort, but under UNIQUE(user) at
    // most one row matches any user, so the sort suffix orders nothing and
    // the unique serves the equality by itself. Safe because `user` carries
    // no foreign key (by design — the target table belongs to dry-accounts),
    // so no constraint is leaning on either index; verified against the
    // compose MySQL 8.0.34, both directions.
    $revision = new CapturingMakeCustomerUserUnique(new QueryBuilder());
    $revision->up();

    expect($revision->sql)->toContain('DROP INDEX `idx_user_created`');
});

it('reverses the unique exactly on the way down', function (): void {
    // down() restores idx_user_created under its own name, so revision 17's
    // down() still finds what it expects to drop.
    $revision = new CapturingMakeCustomerUserUnique(new QueryBuilder());
    $revision->down();

    expect($revision->sql)->toContain('ALTER TABLE `ecommerce_customer`');
    expect($revision->sql)->toContain('DROP INDEX `uq_user`');
    expect($revision->sql)->toContain(
        'ADD INDEX `idx_user_created` (`user`, `created`)'
    );
    expect($revision->sql)->not->toContain('UNIQUE');
});

it('keeps the non-money columns as they were', function (): void {
    // The reason for bigint is the size of an amount in cents, so it applies to
    // money and to nothing else. A row id or a quantity widening along with it
    // would mean the change was made by search and replace.
    expect(orderTableSql())->toContain('`id` INT(11)');
    expect(orderTableSql())->toContain('`created` INT(11)');
    expect(orderItemTableSql())->toContain('`quantity` INT(11)');
    expect(orderItemTableSql())->toContain('`item_id` INT(11)');
});

/**
 * @return string
 */
function paymentEntryTableSql(): string
{
    $revision = new CapturingCreatePaymentEntryTable(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(1);

    return $revision->statements[0];
}

it('creates the payment ledger with a column per entry field', function (
    string $column
): void {
    // sc-11458: hardcoded, never derived from EntryKind or PaymentStatus —
    // a revision is a statement about the past. No `updated`: nothing
    // updates an entry.
    expect(paymentEntryTableSql())->toContain($column);
})->with([
    '`id` INT(11)',
    '`created` INT(11)',
    '`order` INT(11) NULL',
    '`provider` VARCHAR(64)',
    '`payment_id` VARCHAR(255)',
    '`kind` VARCHAR(32)',
    '`status` VARCHAR(32) NULL',
    '`amount` BIGINT(20) NULL',
    '`reference` VARCHAR(255) NULL',
]);

it('keeps the payment ledger append-only in shape', function (): void {
    $sql = paymentEntryTableSql();

    expect($sql)->toContain('CREATE TABLE `ecommerce_payment_entry`');
    expect($sql)->not->toContain('`updated`');
    expect($sql)->toContain('REFERENCES `ecommerce_order` (`id`)');

    // D2: a replayed report writes nothing because this refuses it.
    expect($sql)->toContain('UNIQUE (`provider`, `kind`, `reference`)');
    expect($sql)->toContain('INDEX `idx_order_id` (`order`, `id`)');
    expect($sql)->toContain(
        'INDEX `idx_provider_payment_id` (`provider`, `payment_id`)'
    );
});

it('drops the payment ledger on the way down', function (): void {
    // The index leading with `order` stood in for the foreign key's own;
    // dropping the table takes both, so down() needs no re-add dance.
    $revision = new CapturingCreatePaymentEntryTable(new QueryBuilder());
    $revision->down();

    expect($revision->statements)->toBe([
        'DROP TABLE `ecommerce_payment_entry`',
    ]);
});

it('gives the order line the tax rate it was sold at', function (): void {
    // Four decimals of a percent, as TaxRateInterface honours; NULL for an
    // untaxed buyable and for every line placed before this revision.
    $revision = new CapturingAddVatPercentageToOrderItem(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_order_item`'
    );
    expect($revision->statements[0])->toContain(
        'ADD `vat_percentage` DECIMAL(7,4) NULL'
    );

    $revision = new CapturingAddVatPercentageToOrderItem(new QueryBuilder());
    $revision->down();

    expect($revision->statements[0])->toContain('DROP COLUMN `vat_percentage`');
});

it('gives a ledger entry how its money was paid', function (): void {
    // Nullable both: only a capture carries a method, and every entry
    // written before this revision keeps none.
    $revision = new CapturingAddPaymentMethodToPaymentEntry(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_payment_entry`'
    );
    expect($revision->statements[0])->toContain(
        'ADD `method` VARCHAR(255) NULL'
    );
    expect($revision->statements[0])->toContain(
        'ADD `card_label` VARCHAR(255) NULL'
    );

    $revision = new CapturingAddPaymentMethodToPaymentEntry(new QueryBuilder());
    $revision->down();

    expect($revision->statements[0])->toContain('DROP COLUMN `method`');
    expect($revision->statements[0])->toContain('DROP COLUMN `card_label`');
});

it('adds an empty, unique uuid to the order table', function (): void {
    // No fill: existing rows get theirs from ecommerce:fill-order-uuids, and
    // MySQL's unique lets every one of them stay NULL until then.
    $revision = new CapturingAddUuidToOrderTable(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_order`'
    );
    expect($revision->statements[0])->toContain('ADD `uuid` CHAR(36) NULL');
    expect($revision->statements[0])->toContain('UNIQUE');
    expect($revision->statements[0])->toContain('`uq_uuid`');
    expect($revision->statements[0])->not->toContain('UPDATE');

    $revision = new CapturingAddUuidToOrderTable(new QueryBuilder());
    $revision->down();

    // The same name up() gave the unique, or the drop misses it.
    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain('`uq_uuid`');
    expect($revision->statements[0])->toContain('DROP COLUMN `uuid`');
});

it('creates the order sequence keyed by year', function (): void {
    $revision = new CapturingCreateOrderSequenceTable(new QueryBuilder());
    $revision->up();

    // The year is the key the upsert collides on: an AUTO_INCREMENT would
    // make every claim a new row instead of the year's next number.
    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain(
        'CREATE TABLE `ecommerce_order_sequence`'
    );
    expect($revision->statements[0])->toContain(
        '`year` INT(4) NOT NULL PRIMARY KEY'
    );
    expect($revision->statements[0])->not->toContain('AUTO_INCREMENT');
    expect($revision->statements[0])->toContain('`last` INT(11)');

    $revision = new CapturingCreateOrderSequenceTable(new QueryBuilder());
    $revision->down();

    expect($revision->statements[0])->toContain(
        'DROP TABLE `ecommerce_order_sequence`'
    );
});

it('creates the coupon table with its money as bigint', function (
    string $column
): void {
    $revision = new CapturingCreateCouponTable(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain(
        'CREATE TABLE `ecommerce_coupon`'
    );
    expect($revision->statements[0])->toContain($column);
})->with([
    '`type` VARCHAR(16)',
    '`value` BIGINT(20)',
    '`balance` BIGINT(20) NULL',
    '`starts` INT(11) NULL',
    '`ends` INT(11) NULL',
    '`minimum` BIGINT(20) NULL',
    '`max_uses` INT(11) NULL',
    '`uses` INT(11)',
    '`note` TEXT NULL',
]);

it('keeps the code off the coupon table', function (): void {
    // D1: the code lives in ecommerce_discount_code alone.
    $revision = new CapturingCreateCouponTable(new QueryBuilder());
    $revision->up();

    expect($revision->statements[0])->not->toContain('`code`');

    $revision = new CapturingCreateCouponTable(new QueryBuilder());
    $revision->down();

    expect($revision->statements)->toBe(['DROP TABLE `ecommerce_coupon`']);
});

it('lets an order redeem a coupon once', function (): void {
    $revision = new CapturingCreateCouponRedemptionTable(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(1);

    $sql = $revision->statements[0];

    expect($sql)->toContain('CREATE TABLE `ecommerce_coupon_redemption`');
    expect($sql)->toContain('`amount` BIGINT(20)');
    expect($sql)->toContain('`shortfall` BIGINT(20) NULL');
    expect($sql)->toContain('REFERENCES `ecommerce_coupon` (`id`)');
    expect($sql)->toContain('REFERENCES `ecommerce_order` (`id`)');
    expect($sql)->toContain('UNIQUE (`order`)');
    expect($sql)->toContain('INDEX `idx_coupon_id` (`coupon`, `id`)');

    $revision = new CapturingCreateCouponRedemptionTable(new QueryBuilder());
    $revision->down();

    expect($revision->statements)->toBe([
        'DROP TABLE `ecommerce_coupon_redemption`',
    ]);
});

it(
    'uppercases the existing codes before making them unique',
    function (): void {
        $revision = new CapturingMakeDiscountCodeUnique(new QueryBuilder());
        $revision->up();

        expect($revision->statements)->toHaveCount(2);
        expect($revision->statements[0])->toBe(
            'UPDATE `ecommerce_discount_code` SET `code` = UPPER(TRIM(`code`))'
        );
        expect($revision->statements[1])->toContain(
            'ALTER TABLE `ecommerce_discount_code`'
        );
        expect($revision->statements[1])->toContain('DROP INDEX `idx_code`');
        expect($revision->statements[1])->toContain(
            'ADD CONSTRAINT `uq_code` UNIQUE (`code`)'
        );
        expect($revision->statements[1])->toContain(
            'ADD INDEX `idx_coupon_class_coupon_id` (`coupon_class`, `coupon_id`)'
        );

        $revision = new CapturingMakeDiscountCodeUnique(new QueryBuilder());
        $revision->down();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain('DROP INDEX `uq_code`');
        expect($revision->statements[0])->toContain(
            'DROP INDEX `idx_coupon_class_coupon_id`'
        );
        // Under its own name, so revision 17's down() still finds it.
        expect($revision->statements[0])->toContain(
            'ADD INDEX `idx_code` (`code`)'
        );
    }
);

it(
    'gives the order the part of its reduction that came off delivery',
    function (): void {
        $revision = new CapturingAddFulfillmentReductionToOrderTable(
            new QueryBuilder()
        );
        $revision->up();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_order`'
        );
        expect($revision->statements[0])->toContain(
            'ADD `fulfillment_reduction` BIGINT(20) NULL'
        );

        $revision = new CapturingAddFulfillmentReductionToOrderTable(
            new QueryBuilder()
        );
        $revision->down();

        expect($revision->statements[0])->toContain(
            'DROP COLUMN `fulfillment_reduction`'
        );
    }
);

it('adds an indexed, signed balance to the order table', function (): void {
    $revision = new CapturingAddBalanceToOrderTable(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(2);
    expect($revision->statements[0])->toContain(
        'ALTER TABLE `ecommerce_order`'
    );
    expect($revision->statements[0])->toContain(
        'ADD `balance` BIGINT(20) NULL'
    );
    expect($revision->statements[0])->not->toContain('UNSIGNED');
    expect($revision->statements[0])->toContain(
        'ADD INDEX `idx_balance_state` (`balance`, `state`)'
    );
});

it('fills every order\'s balance from its ledger entries', function (): void {
    // Total less net, each kind signed the way Order::getNet() reads it; an
    // order with no entries owes its total, a draft's NULL total counts 0.
    $revision = new CapturingAddBalanceToOrderTable(new QueryBuilder());
    $revision->up();

    expect($revision->statements[1])->toBe(
        'UPDATE `ecommerce_order` o' .
            ' LEFT JOIN (SELECT `order`, SUM(CASE `kind`' .
            " WHEN 'captured' THEN `amount`" .
            " WHEN 'refunded' THEN -`amount`" .
            " WHEN 'refund_reversed' THEN `amount`" .
            " WHEN 'chargeback' THEN -`amount`" .
            " WHEN 'chargeback_reversed' THEN `amount`" .
            " WHEN 'credited' THEN -`amount`" .
            ' ELSE 0 END) AS `net`' .
            ' FROM `ecommerce_payment_entry`' .
            ' WHERE `order` IS NOT NULL GROUP BY `order`) e' .
            ' ON e.`order` = o.`id`' .
            ' SET o.`balance` = COALESCE(o.`total`, 0) - COALESCE(e.`net`, 0)'
    );
});

it('drops the balance and its index on the way down', function (): void {
    $revision = new CapturingAddBalanceToOrderTable(new QueryBuilder());
    $revision->down();

    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain(
        'DROP INDEX `idx_balance_state`'
    );
    expect($revision->statements[0])->toContain('DROP COLUMN `balance`');
});

it(
    'makes a new order row a draft by default, the schema only',
    function (): void {
        // An empty state reads as a draft; no UPDATE touches existing rows.
        $revision = new CapturingMakeOrderStateDefaultDraft(new QueryBuilder());
        $revision->up();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_order`'
        );
        expect($revision->statements[0])->toContain(
            "CHANGE `state` `state` VARCHAR(255) NOT NULL DEFAULT 'draft'"
        );
    }
);

it('puts the state default back to \'\' on the way down', function (): void {
    $revision = new CapturingMakeOrderStateDefaultDraft(new QueryBuilder());
    $revision->down();

    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain(
        "CHANGE `state` `state` VARCHAR(255) NOT NULL DEFAULT ''"
    );
});

it(
    'makes the balance NOT NULL, 0 by default, the schema only',
    function (): void {
        // A row still holding NULL is the project's to fill first; no UPDATE.
        $revision = new CapturingMakeOrderBalanceNotNull(new QueryBuilder());
        $revision->up();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_order`'
        );
        expect($revision->statements[0])->toContain(
            'CHANGE `balance` `balance` BIGINT(20) NOT NULL DEFAULT 0'
        );
        expect($revision->statements[0])->not->toContain('UNSIGNED');
    }
);

it('makes the balance nullable again on the way down', function (): void {
    $revision = new CapturingMakeOrderBalanceNotNull(new QueryBuilder());
    $revision->down();

    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->toContain(
        'CHANGE `balance` `balance` BIGINT(20) NULL'
    );
    expect($revision->statements[0])->not->toContain('DEFAULT');
});

it(
    'gives the order its remark, telephone, channel and fulfilled time',
    function (): void {
        $revision = new CapturingAddOrderDetailColumns(new QueryBuilder());
        $revision->up();

        // Schema only: every existing row keeps NULL.
        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_order`'
        );
        expect($revision->statements[0])->toContain('ADD `remark` TEXT NULL');
        expect($revision->statements[0])->toContain(
            'ADD `telephone` VARCHAR(255) NULL'
        );
        expect($revision->statements[0])->toContain(
            'ADD `channel` VARCHAR(64) NULL'
        );
        expect($revision->statements[0])->toContain('ADD `fulfilled_at` INT');
        expect($revision->statements[0])->not->toContain('UPDATE');

        $revision = new CapturingAddOrderDetailColumns(new QueryBuilder());
        $revision->down();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain('DROP COLUMN `remark`');
        expect($revision->statements[0])->toContain('DROP COLUMN `telephone`');
        expect($revision->statements[0])->toContain('DROP COLUMN `channel`');
        expect($revision->statements[0])->toContain(
            'DROP COLUMN `fulfilled_at`'
        );
    }
);

it('leaves a detail column the shop already has alone', function (): void {
    $revision = new CapturingAddOrderDetailColumns(new QueryBuilder());
    $revision->existingColumns = ['remark', 'telephone'];
    $revision->up();

    expect($revision->statements)->toHaveCount(1);
    expect($revision->statements[0])->not->toContain('`remark`');
    expect($revision->statements[0])->not->toContain('`telephone`');
    expect($revision->statements[0])->toContain(
        'ADD `channel` VARCHAR(64) NULL'
    );
    expect($revision->statements[0])->toContain('ADD `fulfilled_at` INT');
});

it(
    'runs nothing when the shop already has every detail column',
    function (): void {
        $revision = new CapturingAddOrderDetailColumns(new QueryBuilder());
        $revision->existingColumns = [
            'remark',
            'telephone',
            'channel',
            'fulfilled_at',
        ];
        $revision->up();

        expect($revision->statements)->toBe([]);
    }
);

it(
    'adds canceled_at to the order table, without a backfill',
    function (): void {
        $revision = new CapturingAddCanceledAtToOrderTable(new QueryBuilder());
        $revision->up();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_order`'
        );
        expect($revision->statements[0])->toContain('ADD `canceled_at` INT');
        expect($revision->statements[0])->not->toContain('NOT NULL');

        $revision = new CapturingAddCanceledAtToOrderTable(new QueryBuilder());
        $revision->down();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'DROP COLUMN `canceled_at`'
        );
    }
);

it(
    'gives each order line its share of the reduction and its title',
    function (): void {
        $revision = new CapturingAddReductionAndTitleToOrderItemTable(
            new QueryBuilder()
        );
        $revision->up();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_order_item`'
        );
        expect($revision->statements[0])->toContain(
            'ADD `reduction` BIGINT(20) NULL'
        );
        expect($revision->statements[0])->toContain(
            'ADD `title` VARCHAR(255) NULL'
        );

        $revision = new CapturingAddReductionAndTitleToOrderItemTable(
            new QueryBuilder()
        );
        $revision->down();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain('DROP COLUMN `reduction`');
        expect($revision->statements[0])->toContain('DROP COLUMN `title`');
    }
);

it(
    'gives the order its delivery rate and its coupon\'s percentage',
    function (): void {
        $revision = new CapturingAddDeliveryVatAndDiscountPercentageToOrderTable(
            new QueryBuilder()
        );
        $revision->up();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_order`'
        );
        expect($revision->statements[0])->toContain(
            'ADD `delivery_vat_percentage` DECIMAL(7,4) NULL'
        );
        expect($revision->statements[0])->toContain(
            'ADD `discount_percentage` DECIMAL(5,2) NULL'
        );

        $revision = new CapturingAddDeliveryVatAndDiscountPercentageToOrderTable(
            new QueryBuilder()
        );
        $revision->down();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'DROP COLUMN `delivery_vat_percentage`'
        );
        expect($revision->statements[0])->toContain(
            'DROP COLUMN `discount_percentage`'
        );
    }
);

it(
    'gives the cart a voucher slot that empties when its code is deleted',
    function (): void {
        $revision = new CapturingAddVoucherToCartTable(new QueryBuilder());
        $revision->up();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_cart`'
        );
        expect($revision->statements[0])->toContain(
            'ADD `voucher` INT(11) NULL'
        );
        expect($revision->statements[0])->toContain(
            'FOREIGN KEY (`voucher`) REFERENCES `ecommerce_discount_code` (`id`)' .
                ' ON DELETE SET NULL'
        );

        $revision = new CapturingAddVoucherToCartTable(new QueryBuilder());
        $revision->down();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'DROP FOREIGN KEY `fk_ecommerce_cart_voucher_ecommerce_discount_code_id`'
        );
        expect($revision->statements[0])->toContain('DROP COLUMN `voucher`');
    }
);

it(
    'files every voucher entry under its coupon, indexed in ledger order',
    function (): void {
        $revision = new CapturingAddCouponToPaymentEntry(new QueryBuilder());
        $revision->up();

        expect($revision->statements)->toHaveCount(1);
        expect($revision->statements[0])->toContain(
            'ALTER TABLE `ecommerce_payment_entry`'
        );
        expect($revision->statements[0])->toContain(
            'ADD `coupon` INT(11) NULL'
        );
        expect($revision->statements[0])->toContain(
            'FOREIGN KEY (`coupon`) REFERENCES `ecommerce_coupon` (`id`)'
        );
        expect($revision->statements[0])->toContain(
            'ADD INDEX `idx_coupon_id` (`coupon`, `id`)'
        );

        $revision = new CapturingAddCouponToPaymentEntry(new QueryBuilder());
        $revision->down();

        expect($revision->statements)->toBe([
            'ALTER TABLE `ecommerce_payment_entry`' .
            ' DROP FOREIGN KEY `fk_ecommerce_payment_entry_coupon_ecommerce_coupon_id`,' .
            ' DROP INDEX `idx_coupon_id`,' .
            ' DROP COLUMN `coupon`',
        ]);
    }
);

it('creates the order log, which goes with its order', function (): void {
    $revision = new CapturingCreateOrderLogTable(new QueryBuilder());
    $revision->up();

    expect($revision->statements)->toHaveCount(1);

    $sql = $revision->statements[0];

    expect($sql)->toContain('CREATE TABLE `ecommerce_order_log`');
    expect($sql)->toContain('`created` INT(11)');
    expect($sql)->toContain('`order` INT(11)');
    expect($sql)->toContain('`kind` VARCHAR(64)');
    expect($sql)->toContain('`amount` BIGINT(20) NULL');
    expect($sql)->toContain('`entry` INT(11) NULL');
    expect($sql)->toContain('`text` TEXT NULL');
    expect($sql)->toContain('`reason` TEXT NULL');
    expect($sql)->toContain('`by` VARCHAR(255) NULL');
    expect($sql)->toContain('`data` TEXT NULL');
    expect($sql)->toContain(
        'REFERENCES `ecommerce_order` (`id`) ON DELETE CASCADE'
    );
    expect($sql)->toContain('REFERENCES `ecommerce_payment_entry` (`id`)');
    expect($sql)->toContain('INDEX `idx_order_id` (`order`, `id`)');

    $revision = new CapturingCreateOrderLogTable(new QueryBuilder());
    $revision->down();

    expect($revision->statements)->toBe(['DROP TABLE `ecommerce_order_log`']);
});
