<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\Customer;
use App\Services\Webhooks\ByruhaaWebhookSender;
use Illuminate\Support\Facades\DB;

class CreateCustomerAccount
{
    public function __construct(private ByruhaaWebhookSender $sender) {}

    public function createPasswordless(string $name, string $phone): Customer
    {
        return DB::transaction(function () use ($name, $phone): Customer {
            $customer = new Customer([
                'name' => $name,
                'phone_number' => $phone,
                'password' => bin2hex(random_bytes(32)),
            ]);
            $customer->forceFill([
                'phone_verified_at' => now(),
                'passwordless_only' => true,
                'passwordless_consented_at' => now(),
                'passwordless_consent_version' => 'customer-passwordless-v1',
            ])->save();
            $this->sender->sendCustomerRegistered($customer);

            return $customer;
        });
    }

    /** @param array<string, mixed> $data */
    public function execute(array $data): Customer
    {
        return DB::transaction(function () use ($data): Customer {
            $customer = Customer::create(collect($data)->except('password_confirmation')->all());
            $this->sender->sendCustomerRegistered($customer);

            return $customer;
        });
    }
}
