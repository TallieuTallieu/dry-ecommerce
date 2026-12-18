<?php

namespace Tnt\Ecommerce\Repository;

use Tnt\Dbi\Criteria\Equals;
use Tnt\Dbi\Criteria\OrderBy;
use Tnt\Ecommerce\Model\Customer;
use Tnt\Ecommerce\Model\Models;

/**
 * Reads `ecommerce_customer`, as the class `ecommerce.models` names.
 *
 * {@see byEmail()} exists so an admin can find the orders placed from an
 * address. It is deliberately not used by checkout: an email address is not an
 * identity claim, and matching on one would let anyone check out as someone
 * else.
 *
 * @template TModel of Customer = Customer
 * @extends Repository<TModel>
 */
class CustomerRepository extends Repository
{
    protected string $model = Customer::class;

    /**
     * Most recently created customer first.
     */
    protected function init(): void
    {
        $this->addCriteria(new OrderBy('created', 'DESC'));
    }

    /**
     * Read the rows as this class: a project's subclass reads as itself,
     * configured or not; the package's class as the one `ecommerce.models`
     * names. What {@see \Tnt\Ecommerce\Model\Customer::forUser()} reads
     * with, so a subclass gets back its own class.
     *
     * @internal
     * @param class-string<Customer> $class
     * @return static
     */
    public function readAs(string $class): static
    {
        $this->model = Models::resolve($class);

        return $this;
    }

    /**
     * Filter by the account the customer belongs to — the lookup that makes
     * an address book a book, and the find behind
     * {@see \Tnt\Ecommerce\Model\Customer::forUser()}. At most one row
     * matches (UNIQUE on `user`). Safe in a way {@see byEmail()} is not: an
     * account has been proved, an email has only been typed.
     *
     * @param int $userId
     * @return static
     */
    public function byUser(int $userId): static
    {
        $this->addCriteria(new Equals('user', $userId));

        return $this;
    }

    /**
     * Filter by email address.
     *
     * @param string $email
     * @return static
     */
    public function byEmail(string $email): static
    {
        $this->addCriteria(new Equals('email', trim($email)));

        return $this;
    }
}
