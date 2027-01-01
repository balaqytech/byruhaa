<?php

namespace App\Modules\Store\Mcp;

use App\Modules\Identity\Models\User;
use App\Support\Mcp\StaffWriteTool;
use Illuminate\Support\Facades\Validator;
use Laravel\Passport\AccessToken;

abstract class StoreWriteTool extends StaffWriteTool
{
    /** @var list<string> */
    protected array $permissions;

    public function __construct(private StoreMcpManagement $management) {}

    /** @return array<string,list<mixed>> */
    abstract protected function rules(): array;

    protected function allowed(User $staff): bool
    {
        return $this->management->allowed($staff, $this->permissions);
    }

    /** @param AccessToken<mixed> $token */
    protected function perform(User $staff, AccessToken $token, array $arguments, ?string $revision): array
    {
        $rules = $this->rules();
        abort_if(array_diff(array_keys($arguments), array_keys($rules)) !== [], 422, 'Unknown or unsupported field.');
        $data = Validator::make($arguments, $rules)->validate();

        return $this->management->execute($staff, $this->name(), $data, $revision);
    }
}
