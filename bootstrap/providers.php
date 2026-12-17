<?php

use App\Modules\Affiliates\Providers\AffiliatesServiceProvider;
use App\Modules\Content\Providers\ContentServiceProvider;
use App\Modules\Events\Providers\EventsServiceProvider;
use App\Modules\Finance\Providers\FinanceServiceProvider;
use App\Modules\Identity\Providers\IdentityServiceProvider;
use App\Modules\Pos\Providers\PosServiceProvider;
use App\Modules\Store\Providers\StoreServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\StaffMcpServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    StaffMcpServiceProvider::class,
    IdentityServiceProvider::class,
    EventsServiceProvider::class,
    FinanceServiceProvider::class,
    AffiliatesServiceProvider::class,
    ContentServiceProvider::class,
    StoreServiceProvider::class,
    PosServiceProvider::class,
];
