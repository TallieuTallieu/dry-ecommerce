<?php

declare(strict_types=1);

/*
 * SessionAttributeStorage reads its key through `static::`, as the session
 * cart storage does, so a subclass keeps its bag under a key of its own.
 */

use Oak\Session\Session;
use Tnt\Ecommerce\Fulfillment\SessionAttributeStorage;

it('keeps a subclass bag under its own key', function (): void {
    $session = new Session('test', new SessionHandler());
    $session->set(SessionAttributeStorage::SESSION_KEY, ['slot' => 'morning']);

    $till = new class ($session) extends SessionAttributeStorage {
        public const SESSION_KEY = 'till_fulfillment_attributes';
    };

    expect($till->has('slot'))->toBeFalse();

    $till->set('slot', 'evening');

    expect($till->get('slot'))->toBe('evening');
    expect($session->get('till_fulfillment_attributes'))->toBe([
        'slot' => 'evening',
    ]);
    expect($session->get(SessionAttributeStorage::SESSION_KEY))->toBe([
        'slot' => 'morning',
    ]);
});
