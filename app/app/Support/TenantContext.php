<?php

namespace App\Support;

use App\Models\Organization;
use LogicException;

final class TenantContext
{
    private ?Organization $organization = null;

    public function set(Organization $organization): void
    {
        if ($this->organization && $this->organization->id !== $organization->id) {
            throw new LogicException('Cannot switch tenant inside an active operation.');
        }$this->organization = $organization;
    }

    public function get(): Organization
    {
        return $this->organization ?? throw new LogicException('No authorized tenant context.');
    }

    public function clear(): void
    {
        $this->organization = null;
    }

    /**
     * @template T
     *
     * @param  callable():T  $operation
     * @return T
     */
    public function run(Organization $organization, callable $operation): mixed
    {
        try {
            $this->set($organization);

            return $operation();
        } finally {
            $this->clear();
        }
    }
}
