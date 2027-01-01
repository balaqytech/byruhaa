<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Services\McpEventManagement;
use App\Modules\Identity\Models\User;
use App\Support\Mcp\StaffWriteTool;
use Laravel\Passport\AccessToken;

abstract class ManagementWriteTool extends StaffWriteTool
{
    public function __construct(private McpEventManagement $management) {}

    protected function allowed(User $staff): bool
    {
        return $this->management->allowed($staff, $this->name());
    }

    /** @param AccessToken<mixed> $token */
    protected function perform(User $staff, AccessToken $token, array $arguments, ?string $revision): array
    {
        $data = $this->management->validate($this->name(), $arguments);
        $before = $this->management->snapshot($this->name(), $data);

        return $this->management->execute($staff, $this->name(), $data, $before, $revision);
    }
}
