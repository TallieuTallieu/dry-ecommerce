<?php

declare(strict_types=1);

/*
 * Locking an order: the statement OrderRepository::lock() sends, and the
 * transaction OrderLock::run() wraps around a change, read off subclasses
 * one step short of the connection. Whether MySQL then makes a second
 * request wait needs a live database this suite does not have. The
 * transaction starts in one call on dry 6 and in two before; RecordingOrderLock
 * plays dry 4/5 unless told otherwise.
 */

use Composer\InstalledVersions;
use Oak\Config\Repository;
use Oak\Contracts\Config\RepositoryInterface;
use Tests\Support\CapturingOrderRepository;
use Tests\Support\InMemoryOrder;
use Tests\Support\RecordingOrderLock;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderLock;
use Tnt\Ecommerce\UnknownOrder;

/**
 * A lock whose "table" holds order 12.
 *
 * @return RecordingOrderLock
 */
function lockWithOrder(): RecordingOrderLock
{
    $order = new InMemoryOrder();
    $order->id = 12;

    $lock = new RecordingOrderLock();
    $lock->orders[12] = $order;

    return $lock;
}

/**
 * As {@see lockWithOrder()}, on dry 6's connection.
 *
 * @return RecordingOrderLock
 */
function dry6LockWithOrder(): RecordingOrderLock
{
    $lock = lockWithOrder();
    $lock->dry6 = true;

    return $lock;
}

it('reads the order row and locks it in one statement', function (): void {
    $order = new InMemoryOrder();
    $repository = new CapturingOrderRepository();
    $repository->row = $order;

    expect($repository->lock(12))->toBe($order);
    expect($repository->statements)->toBe([
        ['SELECT * FROM `ecommerce_order` WHERE `id` = ? FOR UPDATE', 12],
    ]);
});

it('reads the locked row as the class asked for', function (): void {
    $repository = new CapturingOrderRepository();

    $repository->lock(12);
    $repository->lock(12, InMemoryOrder::class);

    expect($repository->classes)->toBe([Order::class, InMemoryOrder::class]);
});

it('reads the locked copy as the order\'s own class', function (): void {
    $lock = lockWithOrder();
    $stale = new InMemoryOrder();
    $stale->id = 12;

    $lock->run(12, static fn(Order $order): null => null);
    $lock->run($stale, static fn(Order $order): null => null);

    expect($lock->classes)->toBe([Order::class, InMemoryOrder::class]);
});

it('answers null when there is no row to lock', function (): void {
    expect((new CapturingOrderRepository())->lock(12))->toBeNull();
});

it(
    'runs the change at read committed in a transaction, and commits, before dry 6',
    function (): void {
        $lock = lockWithOrder();

        $lock->run(12, function (Order $order) use ($lock): void {
            $lock->note('change ' . $order->id);
        });

        expect($lock->calls)->toBe([
            'isolate',
            'begin',
            'lock 12',
            'change 12',
            'commit',
        ]);
    }
);

it('hands the change the order read under the lock', function (): void {
    $lock = lockWithOrder();
    $stale = new InMemoryOrder();
    $stale->id = 12;

    $seen = $lock->run($stale, static fn(Order $order): Order => $order);

    expect($seen)->toBe($lock->orders[12]);
    expect($seen)->not->toBe($stale);
});

it('returns what the change returned', function (): void {
    expect(
        lockWithOrder()->run(12, static fn(Order $order): string => 'done')
    )->toBe('done');
});

it('rolls back and rethrows when the change throws', function (): void {
    $lock = lockWithOrder();
    $error = new RuntimeException('refused');

    expect(
        fn() => $lock->run(12, static function () use ($error): void {
            throw $error;
        })
    )->toThrow($error);

    expect($lock->calls)->toBe(['isolate', 'begin', 'lock 12', 'rollback']);
});

it('rolls back and throws for an order that is not there', function (): void {
    $lock = new RecordingOrderLock();
    $called = false;

    expect(
        fn() => $lock->run(99, function () use (&$called): void {
            $called = true;
        })
    )->toThrow(UnknownOrder::class, 'No order #99 to lock.');

    expect($called)->toBeFalse();
    expect($lock->calls)->toBe(['isolate', 'begin', 'lock 99', 'rollback']);
});

it(
    'neither opens nor closes a transaction when nested in another run',
    function (): void {
        $lock = lockWithOrder();

        $inner = $lock->run(12, function () use ($lock): string {
            return $lock->run(12, function () use ($lock): string {
                $lock->note('inner change');

                return 'inner';
            });
        });

        expect($inner)->toBe('inner');
        expect($lock->calls)->toBe([
            'isolate',
            'begin',
            'lock 12',
            'lock 12',
            'inner change',
            'commit',
        ]);
    }
);

it('leaves a nested failure to the outer run to roll back', function (): void {
    $lock = lockWithOrder();

    expect(
        fn() => $lock->run(
            12,
            fn() => $lock->run(12, static function (): never {
                throw new RuntimeException('inner refused');
            })
        )
    )->toThrow(RuntimeException::class, 'inner refused');

    expect($lock->calls)->toBe([
        'isolate',
        'begin',
        'lock 12',
        'lock 12',
        'rollback',
    ]);
});

it('opens a new transaction after a run has ended', function (): void {
    $lock = lockWithOrder();

    try {
        $lock->run(12, static function (): void {
            throw new RuntimeException('refused');
        });
    } catch (RuntimeException) {
    }

    $lock->calls = [];
    $lock->run(12, static fn(): null => null);

    expect($lock->calls)->toBe(['isolate', 'begin', 'lock 12', 'commit']);
});

it(
    'starts the transaction at read committed in one call on dry 6',
    function (): void {
        $lock = dry6LockWithOrder();

        $lock->run(12, function (Order $order) use ($lock): void {
            $lock->note('change ' . $order->id);
        });

        expect($lock->calls)->toBe([
            'start READ COMMITTED',
            'lock 12',
            'change 12',
            'commit',
        ]);
    }
);

it('starts and commits once when nested on dry 6', function (): void {
    $lock = dry6LockWithOrder();

    $lock->run(
        12,
        fn() => $lock->run(12, function () use ($lock): void {
            $lock->note('inner change');
        })
    );

    expect($lock->calls)->toBe([
        'start READ COMMITTED',
        'lock 12',
        'lock 12',
        'inner change',
        'commit',
    ]);
});

it('rolls back once when nested on dry 6', function (): void {
    $lock = dry6LockWithOrder();

    expect(
        fn() => $lock->run(
            12,
            fn() => $lock->run(12, static function (): never {
                throw new RuntimeException('inner refused');
            })
        )
    )->toThrow(RuntimeException::class, 'inner refused');

    expect($lock->calls)->toBe([
        'start READ COMMITTED',
        'lock 12',
        'lock 12',
        'rollback',
    ]);
});

it('tells dry 6 by its start_transaction() taking a level', function (): void {
    $lock = new class extends OrderLock {
        public function dry6(): bool
        {
            return $this->startsIsolated();
        }
    };
    $installed = (string) InstalledVersions::getVersion('tallieutallieu/dry');

    expect($lock->dry6())->toBe(version_compare($installed, '6', '>='));
});

it('is bound as one shared instance', function (): void {
    $app = new WebContainer();
    $app->instance(RepositoryInterface::class, new Repository([]));

    (new EcommerceServiceProvider())->register($app);

    expect($app->get(OrderLock::class))
        ->toBeInstanceOf(OrderLock::class)
        ->toBe($app->get(OrderLock::class));
});
