<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $customer_id
 * @property string $reference
 * @property string $token_hash
 * @property string $phone_number
 * @property string|null $requested_name
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 */
#[Fillable(['customer_id', 'reference', 'token_hash', 'phone_number', 'requested_name', 'expires_at', 'consumed_at'])]
class CustomerMagicLink extends Model
{
    use MassPrunable;

    protected $hidden = ['token_hash', 'phone_number', 'requested_name'];

    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'phone_number' => 'encrypted',
            'requested_name' => 'encrypted',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /** @return Builder<CustomerMagicLink> */
    public function prunable(): Builder
    {
        return self::query()->where('expires_at', '<=', now()->subDay());
    }
}
