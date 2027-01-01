<?php

namespace App\Support\Mcp;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

final class StaffMcpWriteOperation
{
    public static function keyRequired(string $tool): bool
    {
        return in_array($tool, ['create_event_discount', 'create_event_price_tier', 'create_event_payment_plan'], true);
    }

    public static function supportsRevision(string $tool): bool
    {
        return str_starts_with($tool, 'update_') || in_array($tool, ['publish_store_product', 'set_store_default_option'], true);
    }

    /**
     * Run and persist a bounded success receipt in the same transaction as the existing domain action.
     *
     * @param  AccessToken<mixed>  $token
     * @param  array<string, mixed>  $arguments
     * @param  callable(User): bool  $allowed
     * @param  callable(User, array<string, mixed>, ?string): array<string, mixed>  $operation
     * @return array{result: array<string, mixed>, replayed: bool}
     */
    public function execute(User $staff, AccessToken $token, string $tool, array $arguments, callable $allowed, callable $operation): array
    {
        $metadata = Validator::make(Arr::only($arguments, ['request_key', 'expected_revision']), [
            'request_key' => [self::keyRequired($tool) ? 'required' : 'sometimes', 'string', 'regex:/\A[A-Za-z0-9._:-]{8,128}\z/'],
            'expected_revision' => ['sometimes', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();

        abort_if(isset($metadata['expected_revision']) && ! self::supportsRevision($tool), 422, 'This tool does not support an expected revision.');

        $data = Arr::except($arguments, ['request_key', 'expected_revision']);
        $keyHash = isset($metadata['request_key']) ? hash('sha256', $metadata['request_key']) : null;
        $requestHash = StaffMcpRevision::of(Arr::except($arguments, ['request_key']));
        $revision = $metadata['expected_revision'] ?? null;

        return DB::transaction(function () use ($staff, $token, $tool, $allowed, $operation, $data, $keyHash, $requestHash, $revision): array {
            $activeToken = Passport::token()->newQuery()->whereKey($token->oauth_access_token_id)
                ->where('user_id', $staff->getKey())->where('revoked', false)->where('expires_at', '>', now())
                ->lockForUpdate()->first();
            abort_if($activeToken === null, 410, 'The MCP connection has expired.');

            // Same staff can use different refreshed tokens; serialize keys at the stable actor identity.
            $actor = User::query()->whereKey($staff->getKey())->lockForUpdate()->first();
            abort_unless($actor instanceof User && $allowed($actor), 403, 'Staff permission required.');

            if ($keyHash !== null) {
                $receipt = DB::table('staff_mcp_operation_receipts')->where('staff_id', $actor->getKey())
                    ->where('request_key_hash', $keyHash)->first();

                if ($receipt !== null) {
                    abort_unless($receipt->tool === $tool && hash_equals($receipt->request_hash, $requestHash), 409, 'Request key has already been used for another operation or payload.');

                    return ['result' => json_decode($receipt->result, true, flags: JSON_THROW_ON_ERROR), 'replayed' => true];
                }
            }

            $result = $operation($actor, $data, $revision);
            if ($keyHash !== null) {
                DB::table('staff_mcp_operation_receipts')->insert([
                    'staff_id' => $actor->getKey(),
                    'request_key_hash' => $keyHash,
                    'request_hash' => $requestHash,
                    'tool' => $tool,
                    'result' => json_encode($result, JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }

            return ['result' => $result, 'replayed' => false];
        }, attempts: 3);
    }
}
