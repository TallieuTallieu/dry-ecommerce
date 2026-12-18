<?php

declare(strict_types=1);

/*
 * `ecommerce.models`: the provider hands the map to Models while it
 * registers, and every place the package builds or loads an order, an
 * order line, a customer or an address takes the configured class. The
 * places that need a connection are read one step short of it.
 */

use dry\orm\relationship\HasMany;
use Oak\Config\Repository as Config;
use Oak\Contracts\Config\RepositoryInterface;
use Tests\Support\CapturingOrderRepository;
use Tests\Support\ForUserCustomer;
use Tests\Support\InMemoryOrder;
use Tests\Support\ProjectAddress;
use Tests\Support\ProjectCustomer;
use Tests\Support\ProjectOrder;
use Tests\Support\ProjectOrderItem;
use Tests\Support\QueriedCustomer;
use Tests\Support\RecordingOrderLock;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Model\Address;
use Tnt\Ecommerce\Model\Customer;
use Tnt\Ecommerce\Model\Models;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;
use Tnt\Ecommerce\Repository\AddressRepository;
use Tnt\Ecommerce\Repository\CustomerRepository;
use Tnt\Ecommerce\Repository\OrderItemRepository;
use Tnt\Ecommerce\Repository\OrderRepository;
use Tnt\Ecommerce\Repository\Repository;
use Tnt\Ecommerce\UnsupportedModel;

afterEach(function (): void {
    Models::reset();
    Clock::setTimezone(null);
    ForUserCustomer::reset();
    QueriedCustomer::reset();
});

/**
 * Register the provider against one shop's `ecommerce` configuration.
 *
 * @param array<string, mixed> $ecommerce
 * @return void
 */
function registerWithModels(array $ecommerce): void
{
    $app = new WebContainer();
    $app->instance(
        RepositoryInterface::class,
        new Config(['ecommerce' => $ecommerce])
    );

    (new EcommerceServiceProvider())->register($app);
}

/**
 * The model a repository reads.
 *
 * @param Repository<Tnt\Ecommerce\Model\Order>|Repository<Tnt\Ecommerce\Model\OrderItem>|Repository<Tnt\Ecommerce\Model\Customer>|Repository<Tnt\Ecommerce\Model\Address> $repository
 * @return string
 */
function repositoryModel(Repository $repository): string
{
    $model = (new ReflectionProperty($repository, 'model'))->getValue(
        $repository
    );
    assert(is_string($model));

    return $model;
}

it('registers without a map and changes nothing', function (): void {
    registerWithModels([]);

    expect(Models::order())->toBe(Order::class);
    expect(Order::$special_fields['customer'])->toBe(Customer::class);
});

it('registers the configured classes', function (): void {
    registerWithModels([
        'models' => [
            'order' => ProjectOrder::class,
            'customer' => ProjectCustomer::class,
        ],
    ]);

    expect(Models::order())->toBe(ProjectOrder::class);
    expect(Models::customer())->toBe(ProjectCustomer::class);
    expect(OrderItem::$special_fields['order'])->toBe(ProjectOrder::class);
});

it('takes the map of the last registration', function (): void {
    registerWithModels(['models' => ['order' => ProjectOrder::class]]);
    registerWithModels(['models' => ['address' => ProjectAddress::class]]);

    expect(Models::order())->toBe(Order::class);
    expect(Models::address())->toBe(ProjectAddress::class);
    expect(OrderItem::$special_fields['order'])->toBe(Order::class);
});

it('fails to register with a map it cannot use', function (): void {
    expect(
        fn() => registerWithModels([
            'models' => ['order' => ProjectCustomer::class],
        ])
    )->toThrow(UnsupportedModel::class);
    expect(Models::order())->toBe(Order::class);
});

it('points the repositories at the configured classes', function (): void {
    Models::use([
        'order' => ProjectOrder::class,
        'order_item' => ProjectOrderItem::class,
        'customer' => ProjectCustomer::class,
        'address' => ProjectAddress::class,
    ]);

    expect(repositoryModel(OrderRepository::create()))->toBe(
        ProjectOrder::class
    );
    expect(repositoryModel(OrderItemRepository::create()))->toBe(
        ProjectOrderItem::class
    );
    expect(repositoryModel(CustomerRepository::create()))->toBe(
        ProjectCustomer::class
    );
    expect(repositoryModel(AddressRepository::create()))->toBe(
        ProjectAddress::class
    );
});

it(
    'keeps the package\'s classes in the repositories without a map',
    function (): void {
        expect(repositoryModel(OrderRepository::create()))->toBe(Order::class);
        expect(repositoryModel(new CustomerRepository()))->toBe(
            Customer::class
        );
    }
);

it('leaves a project repository\'s own model alone', function (): void {
    Models::use(['order' => ProjectOrder::class]);

    $repository = new class extends OrderRepository {
        protected string $model = InMemoryOrder::class;
    };

    expect(repositoryModel($repository))->toBe(InMemoryOrder::class);
});

it('checks out into the configured order', function (): void {
    Models::use(['order' => ProjectOrder::class]);
    [$cart] = makeCart();

    expect(
        (new ReflectionMethod($cart, 'newOrder'))->invoke($cart)
    )->toBeInstanceOf(ProjectOrder::class);
});

it('adds the configured order line', function (): void {
    Models::use(['order_item' => ProjectOrderItem::class]);
    $order = new Order();

    expect(
        (new ReflectionMethod($order, 'newOrderItem'))->invoke($order)
    )->toBeInstanceOf(ProjectOrderItem::class);
});

it('builds a draft of the configured class', function (): void {
    Models::use(['order' => ProjectOrder::class]);

    expect(Order::newDraft())->toBeInstanceOf(ProjectOrder::class);
    expect(ProjectOrder::newDraft())->toBeInstanceOf(ProjectOrder::class);
    expect(InMemoryOrder::newDraft())->toBeInstanceOf(InMemoryOrder::class);
});

it('builds a draft of the package\'s class without a map', function (): void {
    expect(Order::newDraft()::class)->toBe(Order::class);
});

it('finds or creates the configured customer', function (): void {
    Models::use(['customer' => ForUserCustomer::class]);

    $customer = Customer::forUser(7, 'ada@example.com');

    expect($customer)->toBeInstanceOf(ForUserCustomer::class);
    expect(ForUserCustomer::$rows[7])->toBe($customer);
});

it(
    'finds or creates the configured customer called on itself',
    function (): void {
        Models::use(['customer' => ForUserCustomer::class]);

        expect(ForUserCustomer::forUser(7))->toBeInstanceOf(
            ForUserCustomer::class
        );
    }
);

/**
 * Run the package's protected find on a class.
 *
 * @param class-string<Customer> $class
 * @return Customer|null
 */
function findByUser(string $class, int $userId): ?Customer
{
    $found = (new ReflectionMethod($class, 'findByUser'))->invoke(
        null,
        $userId
    );
    assert($found === null || $found instanceof Customer);

    return $found;
}

it(
    'reads an account\'s customer as the class it is called on, mapped or not',
    function (?string $configured): void {
        Models::use($configured === null ? [] : ['customer' => $configured]);
        QueriedCustomer::$row = $row = new QueriedCustomer();

        expect(findByUser(QueriedCustomer::class, 7))->toBe($row);
        expect(QueriedCustomer::$queries)->toHaveCount(1);
        expect(QueriedCustomer::$queries[0])->toContain(7);
    }
)->with([
    'without a map' => [null],
    'with another class in the map' => [ProjectCustomer::class],
]);

it(
    'reads an account\'s customer as the configured class, called on the package\'s',
    function (): void {
        Models::use(['customer' => QueriedCustomer::class]);
        QueriedCustomer::$row = $row = new QueriedCustomer();

        expect(findByUser(Customer::class, 7))->toBe($row);
        expect(QueriedCustomer::$queries)->toHaveCount(1);
    }
);

it(
    'finds the customer of a class not in the map, as that class',
    function (): void {
        Models::use(['customer' => ProjectCustomer::class]);
        $row = new QueriedCustomer();
        $row->user = 7;
        QueriedCustomer::$row = $row;

        $customer = QueriedCustomer::forUser(7);

        expect($customer)->toBe($row);
        expect(QueriedCustomer::$saveCalls)->toBe(0);
    }
);

it(
    'creates the customer of a class not in the map, as that class',
    function (): void {
        Models::use(['customer' => ProjectCustomer::class]);

        $customer = QueriedCustomer::forUser(7, 'ada@example.com');

        expect($customer)->toBeInstanceOf(QueriedCustomer::class);
        expect($customer->getUserId())->toBe(7);
        expect(QueriedCustomer::$queries)->toHaveCount(1);
        expect(QueriedCustomer::$saveCalls)->toBe(1);
    }
);

it('locks an order by id as the configured class', function (): void {
    Models::use(['order' => ProjectOrder::class]);

    $repository = new CapturingOrderRepository();
    $repository->lock(12);
    $repository->lock(12, InMemoryOrder::class);

    $lock = new RecordingOrderLock();
    $lock->orders[12] = new ProjectOrder();
    $lock->run(12, static fn(Order $order): null => null);

    expect($repository->classes)->toBe([
        ProjectOrder::class,
        InMemoryOrder::class,
    ]);
    expect($lock->classes)->toBe([ProjectOrder::class]);
});

it('reads an order\'s lines as the configured class', function (): void {
    Models::use(['order_item' => ProjectOrderItem::class]);

    $order = new class extends Order {
        /**
         * @var list<string>
         */
        public array $asked = [];

        public function has_many(
            $model_class,
            $foreign_key,
            $query = '',
            ...$params
        ) {
            $this->asked[] = $model_class . ' by ' . $foreign_key;

            return new HasMany(
                $this,
                $model_class,
                $foreign_key,
                $query,
                $params
            );
        }
    };

    $order->get_items();

    expect($order->asked)->toBe([ProjectOrderItem::class . ' by order']);
});

it('reads a customer\'s addresses as the configured class', function (): void {
    Models::use(['address' => ProjectAddress::class]);

    $customer = new class extends Customer {
        /**
         * @var list<string>
         */
        public array $asked = [];

        public function has_many(
            $model_class,
            $foreign_key,
            $query = '',
            ...$params
        ) {
            $this->asked[] = $model_class . ' by ' . $foreign_key;

            return new HasMany(
                $this,
                $model_class,
                $foreign_key,
                $query,
                $params
            );
        }
    };

    $customer->get_addresses();

    expect($customer->asked)->toBe([ProjectAddress::class . ' by customer']);
});

it('keeps the package\'s relation targets without a map', function (): void {
    expect(Address::$special_fields['customer'])->toBe(Customer::class);
    expect(OrderItem::$special_fields['order'])->toBe(Order::class);
});
