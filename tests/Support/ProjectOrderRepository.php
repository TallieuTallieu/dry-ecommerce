<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Repository\OrderRepository;

/**
 * A project's order repository, typed to its own order. Run by nothing:
 * PHPStan reads it, to hold that the template types the results.
 *
 * @extends OrderRepository<ProjectOrder>
 */
final class ProjectOrderRepository extends OrderRepository
{
    /**
     * @return ProjectOrder|null
     */
    public function testOrder(): ?ProjectOrder
    {
        return $this->byOrderId('TEST')->firstOrNull();
    }
}
