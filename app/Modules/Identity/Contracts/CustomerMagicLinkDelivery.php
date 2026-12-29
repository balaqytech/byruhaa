<?php

namespace App\Modules\Identity\Contracts;

use Carbon\CarbonInterface;

interface CustomerMagicLinkDelivery
{
    public function available(): bool;

    public function send(string $phone, #[\SensitiveParameter] string $url, CarbonInterface $expiresAt, string $reference): bool;
}
