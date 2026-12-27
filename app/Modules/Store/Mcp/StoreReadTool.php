<?php

namespace App\Modules\Store\Mcp;

use App\Modules\Identity\Mcp\StaffReadTool;
use App\Modules\Identity\Models\User;

abstract class StoreReadTool extends StaffReadTool
{
    public function __construct(protected StoreMcpQueries $queries) {}

    public function shouldRegister(): bool
    {
        return (bool) config('staff-mcp.store_enabled');
    }

    protected function canRead(User $staff): bool
    {
        if (! config('staff-mcp.store_enabled')) {
            return false;
        }

        if (in_array($this->permission, ['View:BaristaBoard', 'View:PickupBoard'], true)) {
            return $staff->can($this->permission);
        }

        return parent::canRead($staff);
    }
}
