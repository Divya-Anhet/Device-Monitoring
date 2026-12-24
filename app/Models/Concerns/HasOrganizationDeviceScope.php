<?php

namespace App\Models\Concerns;

use App\Models\Scopes\OrganizationDeviceScope;

trait HasOrganizationDeviceScope
{
    protected static function bootHasOrganizationDeviceScope(): void
    {
        static::addGlobalScope(new OrganizationDeviceScope);
    }
}
