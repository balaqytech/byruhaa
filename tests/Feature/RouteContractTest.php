<?php

use App\Http\Middleware\AuthenticateAdminIntegration;
use App\Http\Middleware\AuthenticateUchat;
use App\Http\Middleware\ResolveUchatIdentity;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

test('the API route contract separates public, customer UChat, and private administrative endpoints', function (): void {
    /** @var array<string, array{methods: list<string>, uri: string}> $contract */
    $contract = [
        'api.v1.events.index' => ['methods' => ['GET', 'HEAD'], 'uri' => 'api/v1/events'],
        'api.v1.events.show' => ['methods' => ['GET', 'HEAD'], 'uri' => 'api/v1/events/{event}'],
        'api.webhooks.thawani' => ['methods' => ['POST'], 'uri' => 'api/webhooks/thawani'],
    ];

    $apiRoutes = collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/'))
        ->keyBy(fn (Route $route): ?string => $route->getName());

    $uchatRoutes = $apiRoutes->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/v1/integrations/uchat/'));
    $adminRoutes = $apiRoutes->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/v1/integrations/admin/'));
    $legacyApiRoutes = $apiRoutes->diffKeys($uchatRoutes)->diffKeys($adminRoutes);

    expect($legacyApiRoutes)->toHaveCount(count($contract));

    foreach ($contract as $name => $expected) {
        $route = $legacyApiRoutes->get($name);

        expect($route)->toBeInstanceOf(Route::class)
            ->and($route->uri())->toBe($expected['uri'])
            ->and($route->methods())->toBe($expected['methods'])
            ->and($route->gatherMiddleware())->toContain('api');
    }

    expect($legacyApiRoutes->filter(fn (Route $route): bool => str_contains($route->uri(), 'store'))->all())
        ->toBeEmpty();
    expect($uchatRoutes)->not->toBeEmpty();
    foreach ($uchatRoutes as $route) {
        expect($route->gatherMiddleware())->toContain(AuthenticateUchat::class, ResolveUchatIdentity::class)
            ->not->toContain(AuthenticateAdminIntegration::class);
    }
    $adminContract = [
        'bookings.index' => ['GET', 'bookings'],
        'bookings.approve' => ['POST', 'bookings/{reference}/approve'],
        'bookings.reject' => ['POST', 'bookings/{reference}/reject'],
        'bookings.cancel' => ['POST', 'bookings/{reference}/cancel'],
        'payments.index' => ['GET', 'payments'],
        'refunds.index' => ['GET', 'refunds'],
        'store.orders.index' => ['GET', 'store/orders'],
        'store.refunds.index' => ['GET', 'store/refunds'],
        'customers.index' => ['GET', 'customers'],
        'customers.show' => ['GET', 'customers/{id}'],
    ];

    expect($adminRoutes)->toHaveCount(count($adminContract));
    foreach ($adminContract as $name => [$method, $uri]) {
        $route = $adminRoutes->get('api.v1.integrations.admin.'.$name);
        expect($route)->toBeInstanceOf(Route::class)
            ->and($route->uri())->toBe('api/v1/integrations/admin/'.$uri)
            ->and($route->methods())->toBe($method === 'GET' ? ['GET', 'HEAD'] : ['POST'])
            ->and($route->gatherMiddleware())->toContain('api', 'throttle:30,1', AuthenticateAdminIntegration::class)
            ->not->toContain(AuthenticateUchat::class)
            ->not->toContain(ResolveUchatIdentity::class);
    }

    expect(RouteFacade::has('api.v1.customers.index'))->toBeFalse();
    expect(RouteFacade::has('api.v1.integrations.uchat.bookings.store'))->toBeTrue();

});

test('Postman requests target existing routes and use the credential for their own boundary', function (): void {
    $collection = json_decode(file_get_contents(base_path('byruha_api_v1.postman_collection.json')), true, flags: JSON_THROW_ON_ERROR);
    expect($collection['auth']['type'])->toBe('bearer');
    $adminPostmanRoutes = [];
    $publicPostmanRoutes = [];
    foreach ($collection['item'] as $group) {
        foreach ($group['item'] as $item) {
            $request = $item['request'];
            $url = str_replace('{{base_url}}', 'http://localhost', $request['url']);
            $url = preg_replace('/\{\{[^}]+\}\}/', '1', $url);
            $route = RouteFacade::getRoutes()->match(Request::create($url, $request['method']));
            $headers = collect($request['header'])->pluck('key')->all();
            $auth = $request['auth'] ?? $group['auth'] ?? $collection['auth'];

            if (in_array($route->getName(), ['api.v1.events.index', 'api.v1.events.show'], true)) {
                expect($request['method'])->toBe('GET')
                    ->and($auth['type'])->toBe('noauth')
                    ->and($headers)->not->toContain('Authorization', 'X-WhatsApp-Phone');
                $publicPostmanRoutes[] = $route->getName();

                continue;
            }

            expect($auth['type'])->toBe('bearer');
            $token = collect($auth['bearer'])->firstWhere('key', 'token')['value'];

            if (str_starts_with($route->uri(), 'api/v1/integrations/admin/')) {
                expect($token)->toBe('{{admin_integration_token}}')
                    ->and($headers)->not->toContain('X-WhatsApp-Phone');
                $adminPostmanRoutes[] = $route->getName();

                continue;
            }

            expect($route->uri())->toStartWith('api/v1/integrations/uchat/')
                ->and($token)->toBe('{{uchat_api_token}}')
                ->and($headers)->toContain('X-WhatsApp-Phone');
        }
    }

    $adminRouteNames = collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/v1/integrations/admin/'))
        ->map(fn (Route $route): ?string => $route->getName())
        ->values()
        ->all();

    expect($adminPostmanRoutes)->toEqualCanonicalizing($adminRouteNames);
    expect($publicPostmanRoutes)->toEqualCanonicalizing(['api.v1.events.index', 'api.v1.events.show']);
});
