<?php

namespace App\Modules\Store\Mcp;

use App\Modules\Identity\Mcp\StaffReadTool;

abstract class StoreReadTool extends StaffReadTool
{
    public function __construct(protected StoreMcpQueries $queries) {}

    public function shouldRegister(): bool
    {
        return (bool) config('staff-mcp.store_enabled');
    }
}
