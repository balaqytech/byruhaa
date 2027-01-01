<?php

use App\Enums\EventStatus;
use App\Models\WebhookDelivery;
use App\Modules\Events\Mcp\StaffEventsServer;
use App\Modules\Events\Mcp\Tools\GetEvent;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\McpBookingApproval;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Events\States\Booking\PendingReview;
use App\Modules\Identity\Mcp\StaffMcpClient;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Store\Actions\ReserveInventory;
use App\Modules\Store\Models\InventoryMovement;
use App\Modules\Store\Models\Order;
use App\Modules\Store\Models\OrderItem;
use App\Modules\Store\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

beforeEach(function (): void {
    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'app.url' => 'https://byruha-staff.test',
        'staff-mcp.enabled' => true,
        ...staffMcpSigningKeys(),
    ]);

    $this->withoutVite();
    app('url')->forceScheme('https');
    $this->artisan('mcp:register-claude')->assertSuccessful();
});

test('the public discovery contract advertises the single staff resource and a pre-registered PKCE client', function (): void {
    $client = app(StaffMcpClient::class);
    $this->getJson(StaffMcpClient::METADATA_PATH)
        ->assertExactJson([
            'resource' => $client->resource(),
            'authorization_servers' => [$client->issuer()],
            'scopes_supported' => [StaffMcpClient::SCOPE],
        ]);

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('issuer', $client->issuer())
        ->assertJsonPath('authorization_endpoint', $client->issuer().StaffMcpClient::AUTHORIZE_PATH)
        ->assertJsonPath('token_endpoint', $client->issuer().StaffMcpClient::TOKEN_PATH)
        ->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('token_endpoint_auth_methods_supported', ['none'])
        ->assertJsonMissingPath('registration_endpoint');

    $this->artisan('mcp:register-claude')->assertSuccessful();
    expect($client->query()->count())->toBe(1)
        ->and(staffMcpClient()->redirect_uris)->toBe([StaffMcpClient::CLAUDE_CALLBACK])
        ->and(staffMcpClient()->provider)->toBe('users');

    staffMcpRequest($this, 'tools/list')
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://byruha-staff.test/.well-known/oauth-protected-resource/mcp/staff", scope="mcp:use"');

    $this->postJson('/oauth/register')->assertNotFound();
    $this->postJson('/oauth/token')->assertNotFound();
    config(['staff-mcp.enabled' => false]);
    $this->getJson(StaffMcpClient::METADATA_PATH)->assertNotFound();
    staffMcpRequest($this, 'tools/list')->assertNotFound();
});

test('a customer session is sent to the Filament employee login and cannot approve or read MCP data', function (): void {
    $this->actingAs(Customer::factory()->create(), 'customer');

    $url = staffMcpAuthorizeUrl(staffMcpClient());
    $this->get($url)
        ->assertRedirect(route('filament.admin.auth.login'))
        ->assertSessionHas('url.intended', function (string $intended) use ($url): bool {
            parse_str((string) parse_url($intended, PHP_URL_QUERY), $actual);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $expected);

            return parse_url($intended, PHP_URL_PATH) === StaffMcpClient::AUTHORIZE_PATH && $actual == $expected;
        });
    $this->post(StaffMcpClient::AUTHORIZE_PATH, ['auth_token' => 'customer'])
        ->assertRedirect(route('filament.admin.auth.login'));
    $this->delete('/admin/mcp/connection')->assertRedirect(route('filament.admin.auth.login'));
    $this->assertGuest('web');
    $this->postJson(StaffMcpClient::RESOURCE_PATH, staffMcpMessage('tools/list'))->assertUnauthorized();
});

test('staff consent is bound to the signed-in employee and can be denied', function (): void {
    $first = staffMcpEmployee('View:Event');
    $second = staffMcpEmployee('View:Event');

    $this->actingAs($first, 'web')->get(staffMcpAuthorizeUrl(staffMcpClient()))->assertOk();
    $authToken = session('authToken');
    $this->actingAs($second, 'web')
        ->post(StaffMcpClient::AUTHORIZE_PATH, ['auth_token' => $authToken])
        ->assertForbidden();

    $this->get(staffMcpAuthorizeUrl(staffMcpClient()))->assertOk();
    $denied = $this->delete(StaffMcpClient::AUTHORIZE_PATH, ['auth_token' => session('authToken')]);
    expect($denied->headers->get('Location'))->toStartWith(StaffMcpClient::CLAUDE_CALLBACK.'?')
        ->toContain('error=access_denied');
});

test('Passport validates PKCE and binds code exchange and refresh to the staff MCP resource', function (): void {
    $staff = staffMcpEmployee('ViewAny:Event');
    $client = staffMcpClient();
    $this->actingAs($staff, 'web')->get(staffMcpAuthorizeUrl($client, [
        'resource' => 'https://other.test/mcp',
    ]))->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    $this->get(staffMcpAuthorizeUrl($client, ['code_challenge_method' => 'plain']))
        ->assertBadRequest()->assertJsonPath('error', 'invalid_request');

    $code = staffMcpAuthorizationCode($this, $staff, $client);
    $this->post(StaffMcpClient::TOKEN_PATH, staffMcpExchange($client, $code, [
        'resource' => 'https://other.test/mcp',
    ]))->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    $this->post(StaffMcpClient::TOKEN_PATH, staffMcpExchange($client, $code, [
        'code_verifier' => str_repeat('w', 64),
    ]))->assertBadRequest()->assertJsonPath('error', 'invalid_grant');

    $original = $this->post(StaffMcpClient::TOKEN_PATH, staffMcpExchange($client, $code))
        ->assertOk()->assertJsonPath('token_type', 'Bearer')->json();
    $this->post(StaffMcpClient::TOKEN_PATH, staffMcpExchange($client, $code))
        ->assertBadRequest()->assertJsonPath('error', 'invalid_grant');

    $refresh = [
        'grant_type' => 'refresh_token',
        'client_id' => $client->getKey(),
        'refresh_token' => $original['refresh_token'],
        'resource' => app(StaffMcpClient::class)->resource(),
    ];
    $this->post(StaffMcpClient::TOKEN_PATH, [...$refresh, 'resource' => 'https://other.test/mcp'])
        ->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    $replacement = $this->post(StaffMcpClient::TOKEN_PATH, $refresh)->assertOk()->json();

    staffMcpRequest($this, 'tools/list', token: $original['access_token'])->assertUnauthorized();
    staffMcpRequest($this, 'tools/list', token: $replacement['access_token'])->assertOk()
        ->assertJsonCount(1, 'result.tools');
    $this->post(StaffMcpClient::TOKEN_PATH, $refresh)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
});

test('a signed bearer bound to a different resource is refused', function (): void {
    $staff = staffMcpEmployee('ViewAny:Event');
    $originalUrl = config('app.url');
    config(['app.url' => 'https://other.test']);
    $this->artisan('mcp:register-claude')->assertSuccessful();
    $foreign = staffMcpTokens($this, $staff);
    config(['app.url' => $originalUrl]);

    staffMcpRequest($this, 'tools/list', token: $foreign['access_token'])->assertUnauthorized();
});

test('an expired Passport access token is refused', function (): void {
    $expiry = new DateInterval('PT5M');
    $expiry->invert = 1;
    Passport::tokensExpireIn($expiry);

    $staff = staffMcpEmployee('ViewAny:Event');
    $tokens = staffMcpTokens($this, $staff);

    staffMcpRequest($this, 'tools/list', token: $tokens['access_token'])->assertUnauthorized();
});

test('four tools enforce independent current permissions and booking totals and fields respect the passed filters', function (): void {
    $staff = staffMcpEmployee('ViewAny:Event', 'View:Event', 'ViewAny:Booking', 'View:Booking');
    $eventsOnly = staffMcpEmployee('ViewAny:Event', 'View:Event');
    $tokens = staffMcpTokens($this, $staff);
    $token = $tokens['access_token'];
    $eventsToken = staffMcpTokens($this, $eventsOnly)['access_token'];
    $initialEventCount = Event::query()->count();
    $event = Event::factory()->draft()->create(['name' => 'Rabbaniyeen camp']);
    $booking = Booking::factory()->for($event)->create();
    BookingFamilyMember::factory()->for($booking)->create();
    Booking::factory()->for($event)->create();
    Booking::factory()->for($event)->create(['state' => Approved::$name]);
    Booking::factory()->create();

    Log::spy();
    staffMcpRequest($this, 'tools/list', token: $token)
        ->assertOk()->assertJsonPath('result.tools.0.annotations.readOnlyHint', true)
        ->assertJsonPath('result.tools.0.name', 'list_events')
        ->assertJsonPath('result.tools.1.name', 'get_event')
        ->assertJsonPath('result.tools.2.name', 'list_bookings')
        ->assertJsonPath('result.tools.3.name', 'get_booking');
    staffMcpCall($this, $eventsToken, 'list_events', ['per_page' => 1])
        ->assertJsonCount(1, 'result.structuredContent.items')
        ->assertJsonPath('result.structuredContent.total', $initialEventCount + 2);
    staffMcpCall($this, $eventsToken, 'get_event', ['slug' => $event->slug])
        ->assertJsonPath('result.structuredContent.name', 'Rabbaniyeen camp')
        ->assertJsonPath('result.structuredContent.status', 'draft')
        ->assertJsonMissingPath('result.structuredContent.contract_terms_html');

    $filtered = ['event_slug' => $event->slug, 'state' => 'pending_review', 'per_page' => 1];
    staffMcpCall($this, $token, 'list_bookings', $filtered)
        ->assertJsonCount(1, 'result.structuredContent.items')
        ->assertJsonPath('result.structuredContent.total', 2)
        ->assertJsonPath('result.structuredContent.items.0.state', 'pending_review');

    $detail = staffMcpCall($this, $token, 'get_booking', ['reference' => $booking->reference])
        ->assertJsonPath('result.structuredContent.participant_count', 1)
        ->assertJsonPath('result.structuredContent.reference', $booking->reference);
    expect(array_keys($detail->json('result.structuredContent')))->toBe(['reference', 'state', 'contract_status', 'participant_count', 'event']);
    expect(array_keys($detail->json('result.structuredContent.event')))->toBe(['slug', 'name', 'starts_at', 'ends_at', 'status', 'enrollment_status', 'requires_contract', 'priority', 'event_date']);

    staffMcpRequest($this, 'tools/call', ['name' => 'list_bookings', 'arguments' => $filtered], $eventsToken)->assertBadRequest();
    staffMcpRequest($this, 'tools/call', ['name' => 'get_booking', 'arguments' => ['reference' => $booking->reference]], $eventsToken)->assertBadRequest();

    $staff->revokePermissionTo('ViewAny:Booking');
    staffMcpRequest($this, 'tools/call', ['name' => 'list_bookings', 'arguments' => $filtered], $token)->assertBadRequest();
    staffMcpCall($this, $token, 'get_booking', ['reference' => $booking->reference])
        ->assertJsonPath('result.structuredContent.reference', $booking->reference);

    $staff->revokePermissionTo('View:Booking');
    staffMcpRequest($this, 'tools/call', ['name' => 'get_booking', 'arguments' => ['reference' => $booking->reference]], $token)->assertBadRequest();
    $staff->revokePermissionTo('View:Event');
    staffMcpRequest($this, 'tools/call', ['name' => 'get_event', 'arguments' => ['slug' => $event->slug]], $token)->assertBadRequest();
    $staff->revokePermissionTo('ViewAny:Event');
    staffMcpRequest($this, 'tools/call', ['name' => 'list_events', 'arguments' => []], $token)->assertBadRequest();

    Log::shouldHaveReceived('info')->with('staff_mcp.tool_call', Mockery::on(fn (array $context): bool => $context['staff_id'] === $staff->getKey() && $context['tool'] === 'list_bookings' && $context['outcome'] === 'success'
        && is_string($context['correlation_id']) && is_int($context['duration_ms']) && ! isset($context['arguments'], $context['target'])
    ))->once();
});

test('the server negotiates legacy Streamable HTTP and supports MCP discovery with the current protocol', function (): void {
    $token = staffMcpTokens($this, staffMcpEmployee('ViewAny:Event'))['access_token'];

    staffMcpRequest($this, 'initialize', [
        'protocolVersion' => '2025-11-25',
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'Byruha test', 'version' => '1.0'],
    ], $token)->assertOk()->assertJsonPath('result.protocolVersion', '2025-11-25');

    app('auth')->forgetGuards();
    $this->postJson(StaffMcpClient::RESOURCE_PATH, staffMcpMessage('server/discover', [
        '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ],
    ]), [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => 'Bearer '.$token,
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => 'server/discover',
    ])->assertOk()->assertJsonPath('result.supportedVersions.0', '2026-07-28');
});

test('invalid tool arguments and unknown records have no structured results', function (): void {
    $staff = staffMcpEmployee('ViewAny:Booking', 'View:Booking');
    $token = staffMcpTokens($this, $staff)['access_token'];

    staffMcpCall($this, $token, 'list_bookings', ['state' => 'unknown'])
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
    staffMcpCall($this, $token, 'get_booking', ['reference' => 'missing-reference'])
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
});

test('a Filament panel administrator has the same resource access in the tool adapter', function (): void {
    $staff = User::factory()->admin()->create();
    $event = Event::factory()->create();

    StaffEventsServer::actingAs($staff)->tool(GetEvent::class, ['slug' => $event->slug])
        ->assertOk()->assertSee($event->slug);
});

test('disconnect revokes all grants for that employee and preserves another employee connection', function (): void {
    $first = staffMcpEmployee('ViewAny:Event');
    $second = staffMcpEmployee('ViewAny:Event');
    $original = staffMcpTokens($this, $first);
    $other = staffMcpTokens($this, $second);
    $pending = staffMcpAuthorizationCode($this, $first, staffMcpClient());

    $this->actingAs($first, 'web')->get('/admin/mcp/connection')
        ->assertOk()->assertViewHas('connected', true);
    $this->delete('/admin/mcp/connection')->assertRedirect(route('staff-mcp.connection'));
    $this->get('/admin/mcp/connection')->assertViewHas('connected', false);
    staffMcpRequest($this, 'tools/list', token: $original['access_token'])->assertUnauthorized();
    staffMcpRequest($this, 'tools/list', token: $other['access_token'])->assertOk();

    $this->post(StaffMcpClient::TOKEN_PATH, [
        'grant_type' => 'refresh_token',
        'client_id' => staffMcpClient()->getKey(),
        'refresh_token' => $original['refresh_token'],
    ])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    $this->post(StaffMcpClient::TOKEN_PATH, staffMcpExchange(staffMcpClient(), $pending))
        ->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
});

test('booking approval requires an explicit permission even for staff who can list or update bookings', function (): void {
    $staff = staffMcpEmployee('ViewAny:Booking', 'View:Booking', 'Update:Booking');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $booking = Booking::factory()->create();

    expect(Permission::findByName(McpBookingApproval::PERMISSION, 'web'))->toBeInstanceOf(Permission::class)
        ->and($staff->checkPermissionTo(McpBookingApproval::PERMISSION, 'web'))->toBeFalse();

    staffMcpRequest($this, 'tools/list', token: $token)->assertOk()->assertJsonCount(4, 'result.tools');
    staffMcpRequest($this, 'tools/call', [
        'name' => 'approve_booking',
        'arguments' => ['reference' => $booking->reference],
    ], $token)->assertBadRequest()->assertJsonPath('error.code', -32602);
    expect($booking->refresh()->state)->toBeInstanceOf(PendingReview::class);
});

test('an authorized employee can approve one booking directly through MCP', function (): void {
    config([
        'byruhaa.uchat.webhook_url' => 'https://partner.test/webhooks/booking-approved',
        'byruhaa.uchat.webhook_signing_secret' => 'secret',
        'byruhaa.uchat.webhook_bearer_token' => 'outbound-test',
    ]);
    Queue::fake();

    $staff = staffMcpEmployee(McpBookingApproval::PERMISSION);
    $token = staffMcpTokens($this, $staff)['access_token'];
    $booking = Booking::factory()->create();
    $attendee = BookingFamilyMember::factory()->for($booking)->create();
    $otherBooking = Booking::factory()->create();

    staffMcpRequest($this, 'tools/list', token: $token)->assertOk()
        ->assertJsonPath('result.tools.0.name', 'approve_booking')
        ->assertJsonPath('result.tools.0.annotations.destructiveHint', true)
        ->assertJsonPath('result.tools.0.annotations.readOnlyHint', false);

    $arguments = ['reference' => $booking->reference];

    for ($attempt = 0; $attempt < 2; $attempt++) {
        staffMcpCall($this, $token, 'approve_booking', $arguments)
            ->assertJsonPath('result.structuredContent.status', 'approved')
            ->assertJsonPath('result.structuredContent.reference', $booking->reference);
    }

    expect($booking->refresh()->state)->toBeInstanceOf(Approved::class)
        ->and($booking->reviewed_by_user_id)->toBe($staff->getKey())
        ->and($otherBooking->refresh()->state)->toBeInstanceOf(PendingReview::class)
        ->and($attendee->contract()->count())->toBe(1)
        ->and(WebhookDelivery::query()->whereMorphedTo('webhookable', $booking)->where('event', 'booking.approved')->count())->toBe(1);
});

test('revoking approval permission blocks direct approval with the same token', function (): void {
    $staff = staffMcpEmployee(McpBookingApproval::PERMISSION, 'ViewAny:Booking');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $booking = Booking::factory()->create();
    BookingFamilyMember::factory()->for($booking)->create();

    $staff->revokePermissionTo(McpBookingApproval::PERMISSION);
    staffMcpRequest($this, 'tools/call', [
        'name' => 'approve_booking',
        'arguments' => ['reference' => $booking->reference],
    ], $token)->assertBadRequest()->assertJsonPath('error.code', -32602);

    expect($booking->refresh()->state)->toBeInstanceOf(PendingReview::class);
});

test('direct approval rejects a pending booking on a cancelled event', function (): void {
    $staff = staffMcpEmployee(McpBookingApproval::PERMISSION);
    $token = staffMcpTokens($this, $staff)['access_token'];
    $booking = Booking::factory()->create();
    $attendee = BookingFamilyMember::factory()->for($booking)->create();
    $booking->event->update(['status' => EventStatus::Cancelled]);

    staffMcpCall($this, $token, 'approve_booking', ['reference' => $booking->reference])
        ->assertJsonPath('result.isError', true);

    expect($booking->refresh()->state)->toBeInstanceOf(PendingReview::class)
        ->and($attendee->contract()->count())->toBe(0);
});

/** @return array{passport.private_key: string, passport.public_key: string} */
function staffMcpSigningKeys(): array
{
    static $keys;

    if ($keys === null) {
        $pair = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($pair, $private);
        $keys = ['passport.private_key' => $private, 'passport.public_key' => openssl_pkey_get_details($pair)['key']];
    }

    return $keys;
}

function staffMcpClient(): Client
{
    return app(StaffMcpClient::class)->query()->firstOrFail();
}

function staffMcpEmployee(string ...$permissions): User
{
    $staff = User::factory()->create();
    $staff->syncRoles([]);

    foreach ($permissions as $permission) {
        $staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $staff;
}

/** @param array<string, string> $overrides */
function staffMcpAuthorizeUrl(Client $client, array $overrides = []): string
{
    $challenge = rtrim(strtr(base64_encode(hash('sha256', staffMcpVerifier(), true)), '+/', '-_'), '=');

    return StaffMcpClient::AUTHORIZE_PATH.'?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client->getKey(),
        'redirect_uri' => StaffMcpClient::CLAUDE_CALLBACK,
        'scope' => StaffMcpClient::SCOPE,
        'state' => 'byruha-oauth-state',
        'resource' => app(StaffMcpClient::class)->resource(),
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'prompt' => 'consent',
        ...$overrides,
    ]);
}

function staffMcpAuthorizationCode(TestCase $test, User $staff, Client $client): string
{
    $test->actingAs($staff, 'web')->get(staffMcpAuthorizeUrl($client))
        ->assertOk()->assertViewIs('staff-mcp.authorize')->assertSessionHas('authToken');

    $response = $test->post(StaffMcpClient::AUTHORIZE_PATH, ['auth_token' => session('authToken')]);
    $response->assertRedirect();
    $callback = $response->headers->get('Location');
    expect($callback)->toStartWith(StaffMcpClient::CLAUDE_CALLBACK.'?');
    parse_str(parse_url($callback, PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('byruha-oauth-state');

    return $query['code'];
}

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function staffMcpExchange(Client $client, string $code, array $overrides = []): array
{
    return [
        'grant_type' => 'authorization_code',
        'client_id' => $client->getKey(),
        'redirect_uri' => StaffMcpClient::CLAUDE_CALLBACK,
        'code' => $code,
        'code_verifier' => staffMcpVerifier(),
        'resource' => app(StaffMcpClient::class)->resource(),
        ...$overrides,
    ];
}

function staffMcpVerifier(): string
{
    return str_repeat('v', 64);
}

/** @return array{access_token: string, refresh_token: string} */
function staffMcpTokens(TestCase $test, User $staff): array
{
    $client = staffMcpClient();
    $code = staffMcpAuthorizationCode($test, $staff, $client);

    return $test->post(StaffMcpClient::TOKEN_PATH, staffMcpExchange($client, $code))->assertOk()->json();
}

/** @return array<string, mixed> */
function staffMcpMessage(string $method, array $params = []): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params];
}

function staffMcpRequest(TestCase $test, string $method, array $params = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();
    $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-11-25'];

    if ($token !== null) {
        $headers['Authorization'] = 'Bearer '.$token;
    }

    return $test->postJson(StaffMcpClient::RESOURCE_PATH, staffMcpMessage($method, $params), $headers);
}

function staffMcpCall(TestCase $test, string $token, string $tool, array $arguments = []): TestResponse
{
    return staffMcpRequest($test, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $token)->assertOk();
}

test('direct management uses current Shield permissions and destructive tool hints with no browser confirmation', function (): void {
    $staff = staffMcpEmployee('Update:Event', 'View:Event');
    $viewer = staffMcpEmployee('View:Event');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $viewerToken = staffMcpTokens($this, $viewer)['access_token'];
    $event = Event::factory()->create(['price_baisa' => 5000]);

    $tools = staffMcpRequest($this, 'tools/list', token: $token)->assertOk()->json('result.tools');
    $update = collect($tools)->firstWhere('name', 'update_event');
    expect($update['annotations']['destructiveHint'])->toBeTrue()->and($update['annotations']['readOnlyHint'])->toBeFalse();
    staffMcpRequest($this, 'tools/call', ['name' => 'update_event', 'arguments' => ['slug' => $event->slug, 'price_baisa' => 6500]], token: $viewerToken)->assertBadRequest();
    expect($event->refresh()->price_baisa)->toBe(5000);
    $this->get('/admin/mcp/management/'.Str::uuid())->assertNotFound();
    staffMcpCall($this, $token, 'update_event', ['slug' => $event->slug, 'price_baisa' => 6500])
        ->assertJsonPath('result.structuredContent.slug', $event->slug)
        ->assertJsonMissingPath('result.structuredContent.confirmation_url');
    expect($event->refresh()->price_baisa)->toBe(6500);
    staffMcpCall($this, $token, 'get_event_details', ['slug' => $event->slug])->assertJsonPath('result.structuredContent.price_baisa', 6500);
    $staff->revokePermissionTo('Update:Event');
    staffMcpRequest($this, 'tools/call', ['name' => 'update_event', 'arguments' => ['slug' => $event->slug, 'price_baisa' => 7500]], token: $token)->assertBadRequest();
    expect($event->refresh()->price_baisa)->toBe(6500);
});

test('direct creation leaves a draft and confirmed operation emits its ordinary event update webhook', function (): void {
    config([
        'byruhaa.admin_integration.outbound_events_enabled' => true,
        'byruhaa.uchat.webhook_url' => 'https://partner.test/webhooks/event-update',
        'byruhaa.uchat.webhook_signing_secret' => 'secret',
        'byruhaa.uchat.webhook_bearer_token' => 'outbound-test',
    ]);
    Queue::fake();
    $staff = staffMcpEmployee('Create:Event', 'Update:Event', 'View:Event');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $permissions = $staff->getAllPermissions()->pluck('name')->sort()->values()->all();
    staffMcpCall($this, $token, 'create_event', [
        'slug' => 'draft-mcp-test', 'name' => 'Test event', 'type' => 'camp', 'minimum_age' => 9, 'maximum_age' => 15, 'seat_capacity' => 20, 'price_baisa' => 5000,
    ])->assertJsonPath('result.structuredContent.status', 'draft');
    $event = Event::query()->where('slug', 'draft-mcp-test')->firstOrFail();
    expect($event->enrollment_status->value)->toBe('booking_closed');
    staffMcpCall($this, $token, 'update_event', ['slug' => $event->slug, 'price_baisa' => 9000])->assertJsonPath('result.structuredContent.slug', $event->slug);
    staffMcpCall($this, $token, 'update_event', ['slug' => $event->slug, 'price_baisa' => 9000])->assertJsonPath('result.structuredContent.slug', $event->slug);
    expect($event->refresh()->price_baisa)->toBe(9000)
        ->and(WebhookDelivery::query()->whereMorphedTo('webhookable', $event)->where('event', 'event.updated')->count())->toBe(1)
        ->and($staff->getAllPermissions()->pluck('name')->sort()->values()->all())->toBe($permissions);
    staffMcpCall($this, $token, 'update_event', ['slug' => $event->slug, 'price_baisa' => -1])->assertJsonPath('result.isError', true);
    expect($event->refresh()->price_baisa)->toBe(9000);
});

test('event discount changes preserve ownership, permission and existing booking amounts', function (): void {
    $staff = staffMcpEmployee('Create:Discount', 'Update:Discount', 'ViewAny:Discount');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    $booking = Booking::factory()->for($event)->create(['total_baisa' => 5000]);
    staffMcpCall($this, $token, 'create_event_discount', ['slug' => $event->slug, 'name' => 'Family', 'amount_baisa' => 1000, 'request_key' => (string) Str::uuid()])->assertJsonPath('result.structuredContent.amount_baisa', 1000);
    $discount = $event->discounts()->firstOrFail();
    staffMcpCall($this, $token, 'update_event_discount', ['slug' => $other->slug, 'discount_id' => $discount->id, 'amount_baisa' => 2000])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'update_event_discount', ['slug' => $event->slug, 'discount_id' => $discount->id, 'is_active' => false])->assertJsonPath('result.structuredContent.is_active', false);
    expect($booking->refresh()->total_baisa)->toBe(5000);
    staffMcpCall($this, $token, 'list_event_discounts', ['slug' => $event->slug])->assertJsonPath('result.structuredContent.data.0.id', $discount->id);
});

test('reject and cancel use the existing booking workflow and same Shield permissions', function (): void {
    $staff = staffMcpEmployee('Update:Booking', 'Cancel:Booking', 'View:Booking');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $booking = Booking::factory()->create();
    staffMcpCall($this, $token, 'reject_booking', ['reference' => $booking->reference, 'reason' => 'Duplicate'])->assertJsonPath('result.structuredContent.status', 'rejected');
    expect($booking->refresh()->state->getValue())->toBe('rejected');
    $approved = Booking::factory()->create(['state' => Approved::$name]);
    staffMcpCall($this, $token, 'cancel_booking', ['reference' => $approved->reference, 'reason' => 'Withdrawal'])->assertJsonPath('result.structuredContent.status', 'cancelled');
    expect($approved->refresh()->refund_review_required)->toBeFalse();
    staffMcpCall($this, $token, 'get_booking_details', ['reference' => $approved->reference])->assertJsonPath('result.structuredContent.state', 'cancelled');
});

test('price tiers coupons and payment plans use existing resource permissions and direct writes', function (): void {
    $staff = staffMcpEmployee('Update:Event', 'Create:Coupon', 'Update:Coupon', 'ViewAny:Coupon', 'Create:EventPaymentPlan', 'Update:EventPaymentPlan', 'ViewAny:EventPaymentPlan');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $event = Event::factory()->create(['price_baisa' => 10000]);
    staffMcpRequest($this, 'tools/list', token: $token)->assertOk();
    staffMcpCall($this, $token, 'create_event_price_tier', ['slug' => $event->slug, 'name' => 'Early', 'position' => 1, 'seat_capacity' => 10, 'price_baisa' => 8000, 'request_key' => (string) Str::uuid()])->assertJsonPath('result.structuredContent.price_baisa', 8000);
    $tier = $event->priceTiers()->firstOrFail();
    staffMcpCall($this, $token, 'update_event_price_tier', ['slug' => $event->slug, 'tier_id' => $tier->id, 'price_baisa' => 9000])->assertJsonPath('result.structuredContent.price_baisa', 9000);
    staffMcpCall($this, $token, 'update_event_price_tier', ['slug' => $event->slug, 'tier_id' => $tier->id, 'price_baisa' => 11000])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'create_event_coupon', ['slug' => $event->slug, 'code' => 'FAMILY-TEST', 'name' => 'Family', 'type' => 'percentage_per_member', 'percentage_basis_points' => 1000, 'expires_at' => '2027-12-01'])->assertJsonPath('result.structuredContent.code', 'FAMILY-TEST');
    $coupon = $event->coupons()->firstOrFail();
    expect($coupon->percentage_basis_points)->toBe(1000);
    staffMcpCall($this, $token, 'update_event_coupon', ['slug' => $event->slug, 'coupon_id' => $coupon->id, 'is_active' => false])->assertJsonPath('result.structuredContent.is_active', false);
    staffMcpCall($this, $token, 'list_event_coupons', ['slug' => $event->slug])->assertJsonPath('result.structuredContent.data.0.id', $coupon->id);

    $installments = [
        ['sequence' => 1, 'percentage' => 50, 'due_date' => '2027-01-01'],
        ['sequence' => 2, 'percentage' => 50, 'due_date' => '2027-02-01'],
    ];
    staffMcpCall($this, $token, 'create_event_payment_plan', ['slug' => $event->slug, 'name' => 'Invalid', 'installments' => [$installments[0]], 'request_key' => (string) Str::uuid()])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'create_event_payment_plan', ['slug' => $event->slug, 'name' => 'Two payments', 'installments' => $installments, 'request_key' => (string) Str::uuid()])->assertJsonStructure(['result' => ['structuredContent' => ['plan_id']]]);
    $plan = $event->paymentPlans()->firstOrFail();
    expect($plan->percentageTotal())->toBe(100);
    staffMcpCall($this, $token, 'update_event_payment_plan', ['slug' => $event->slug, 'plan_id' => $plan->id, 'is_active' => false])->assertJsonPath('result.structuredContent.is_active', false);
    staffMcpCall($this, $token, 'list_event_payment_plans', ['slug' => $event->slug])->assertJsonPath('result.structuredContent.data.0.id', $plan->id)->assertJsonCount(2, 'result.structuredContent.data.0.installments');
});

test('direct MCP event write audit identifies the bearer staff rather than a browser account', function (): void {
    config(['audit.console' => true]);
    $staff = staffMcpEmployee('Update:Event');
    $browser = User::factory()->admin()->create();
    $token = staffMcpTokens($this, $staff)['access_token'];
    $event = Event::factory()->create(['price_baisa' => 5000]);
    $this->actingAs($browser, 'web');
    staffMcpCall($this, $token, 'update_event', ['slug' => $event->slug, 'price_baisa' => 5500])
        ->assertJsonPath('result.structuredContent.slug', $event->slug);
    $audit = $event->audits()->where('event', 'updated')->latest('id')->firstOrFail();
    expect((int) $audit->user_id)->toBe($staff->id)->and($audit->new_values['price_baisa'])->toBe(5500);
});

test('one MCP switch enables tools with existing employee permissions and disables all authenticated operations', function (): void {
    $staff = staffMcpEmployee('ViewAny:Category', 'View:Product', 'ViewAny:Product', 'ViewAny:Order', 'View:Order', 'Create:Category', 'Update:Category', 'Create:Product', 'Update:Product', 'Adjust:ProductStock', 'Update:Order', 'View:BaristaBoard', 'Prepare:BaristaOrders', 'View:PickupBoard', 'Complete:PickupOrders');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $reader = staffMcpEmployee('View:Event', 'View:Product');
    $readerToken = staffMcpTokens($this, $reader)['access_token'];
    $all = fn () => collect(staffMcpRequest($this, 'tools/list', ['per_page' => 50], $token)->assertOk()->json('result.tools'));
    $tools = $all();
    $names = $tools->pluck('name')->all();
    expect($names)->toContain(
        'list_store_categories', 'list_store_products', 'get_store_product', 'list_store_orders', 'get_store_order', 'get_store_sales_summary', 'list_barista_orders', 'list_pickup_orders',
        'create_store_category', 'update_store_category', 'create_store_product', 'update_store_product', 'publish_store_product', 'create_store_product_option', 'update_store_product_option', 'set_store_default_option', 'adjust_store_stock', 'change_store_order_status', 'change_barista_order_status', 'complete_pickup_order'
    );
    expect($tools->firstWhere('name', 'adjust_store_stock')['annotations']['destructiveHint'])->toBeTrue();
    expect($tools->firstWhere('name', 'get_store_product')['annotations']['readOnlyHint'])->toBeTrue();
    $staff->revokePermissionTo('Adjust:ProductStock');
    expect($all()->pluck('name')->all())->not->toContain('adjust_store_stock');
    $readTools = collect(staffMcpRequest($this, 'tools/list', ['per_page' => 50], $readerToken)->assertOk()->json('result.tools'));
    expect($readTools->every(fn ($tool) => $tool['annotations']['readOnlyHint']))->toBeTrue();
    staffMcpCall($this, $readerToken, 'get_event_details', ['slug' => Event::factory()->create()->slug])->assertJsonStructure(['result' => ['structuredContent' => ['slug']]]);
    staffMcpCall($this, $readerToken, 'get_store_product', ['slug' => Product::factory()->create()->slug])->assertJsonStructure(['result' => ['structuredContent' => ['slug']]]);
    staffMcpRequest($this, 'tools/call', ['name' => 'create_store_product', 'arguments' => []], $readerToken)->assertBadRequest();
    config(['staff-mcp.enabled' => false]);
    $this->getJson(StaffMcpClient::METADATA_PATH)->assertNotFound();
    staffMcpRequest($this, 'tools/list', token: $token)->assertNotFound();
    staffMcpRequest($this, 'tools/call', ['name' => 'get_store_product', 'arguments' => ['slug' => 'test']], $readerToken)->assertNotFound();
    staffMcpRequest($this, 'tools/call', ['name' => 'create_store_product', 'arguments' => []], $token)->assertNotFound();
    staffMcpRequest($this, 'tools/call', ['name' => 'approve_booking', 'arguments' => ['reference' => 'test']], $token)->assertNotFound();
    config(['staff-mcp.enabled' => true]);
    staffMcpRequest($this, 'tools/list', token: $token)->assertOk();
});

test('store MCP catalog publication, option ownership and audited stock use current domain safeguards', function (): void {
    config(['audit.console' => true]);
    $staff = staffMcpEmployee('ViewAny:Category', 'View:Product', 'ViewAny:Product', 'Create:Category', 'Update:Category', 'Create:Product', 'Update:Product', 'Adjust:ProductStock');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $viewer = staffMcpEmployee('View:Product');
    $viewerToken = staffMcpTokens($this, $viewer)['access_token'];

    $category = staffMcpCall($this, $token, 'create_store_category', ['slug' => 'mcp-coffee', 'name' => 'Coffee'])->assertJsonPath('result.structuredContent.slug', 'mcp-coffee')->json('result.structuredContent.id');
    staffMcpCall($this, $token, 'update_store_category', ['category_id' => $category, 'is_active' => false])->assertJsonPath('result.structuredContent.is_active', false);
    staffMcpCall($this, $token, 'list_store_categories', ['search' => 'Coffee'])->assertJsonPath('result.structuredContent.data.0.id', $category);
    $product = staffMcpCall($this, $token, 'create_store_product', ['slug' => 'mcp-latte', 'name' => 'Latte', 'category_id' => $category, 'option_name' => 'Regular', 'sku' => 'MCP-LATTE', 'price_baisa' => 1500, 'tracks_inventory' => true])->assertJsonPath('result.structuredContent.status', 'draft')->json('result.structuredContent');
    $optionId = $product['option_id'];
    staffMcpCall($this, $token, 'publish_store_product', ['slug' => 'mcp-latte'])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'update_store_category', ['category_id' => $category, 'is_active' => true])->assertJsonPath('result.structuredContent.is_active', true);
    staffMcpCall($this, $token, 'update_store_product', ['slug' => 'mcp-latte', 'description' => 'Coffee with milk'])->assertJsonPath('result.structuredContent.slug', 'mcp-latte');
    staffMcpCall($this, $token, 'publish_store_product', ['slug' => 'mcp-latte'])->assertJsonPath('result.structuredContent.status', 'active');
    staffMcpCall($this, $token, 'list_store_products', ['search' => 'Latte', 'status' => 'active'])->assertJsonPath('result.structuredContent.data.0.slug', 'mcp-latte');
    $second = staffMcpCall($this, $token, 'create_store_product_option', ['slug' => 'mcp-latte', 'name' => 'Large', 'sku' => 'MCP-LATTE-L', 'price_baisa' => 2000])->assertJsonPath('result.structuredContent.price_baisa', 2000)->json('result.structuredContent.id');
    staffMcpCall($this, $token, 'update_store_product_option', ['slug' => 'mcp-latte', 'option_id' => $second, 'member_price_baisa' => 2100])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'update_store_product_option', ['slug' => 'mcp-latte', 'option_id' => $second, 'price_baisa' => 2200, 'member_price_baisa' => 1900])->assertJsonPath('result.structuredContent.price_baisa', 2200);
    $other = Product::factory()->create();
    staffMcpCall($this, $token, 'update_store_product_option', ['slug' => $other->slug, 'option_id' => $second, 'price_baisa' => 1])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'set_store_default_option', ['slug' => 'mcp-latte', 'option_id' => $second])->assertJsonPath('result.structuredContent.is_default', true);
    $stock = ['slug' => 'mcp-latte', 'option_id' => $optionId, 'expected_stock_on_hand' => 0, 'quantity_change' => 10, 'reason' => 'Fixture opening count'];
    staffMcpCall($this, $token, 'adjust_store_stock', $stock)->assertJsonPath('result.structuredContent.stock_after', 10);
    staffMcpCall($this, $token, 'adjust_store_stock', $stock)->assertJsonPath('result.isError', true);
    app(ReserveInventory::class)->execute([$optionId => 6]);
    staffMcpCall($this, $token, 'adjust_store_stock', [...$stock, 'expected_stock_on_hand' => 10, 'quantity_change' => -5])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'get_store_product', ['slug' => 'mcp-latte'])->assertJsonPath('result.structuredContent.options.0.stock_on_hand', 10)->assertJsonPath('result.structuredContent.options.0.available_quantity', 4);
    expect(InventoryMovement::query()->where('product_option_id', $optionId)->count())->toBe(1);
    expect(InventoryMovement::query()->where('product_option_id', $optionId)->value('actor_user_id'))->toBe($staff->id);
    staffMcpRequest($this, 'tools/call', ['name' => 'adjust_store_stock', 'arguments' => [...$stock, 'expected_stock_on_hand' => 10]], $viewerToken)->assertBadRequest();
});

test('store MCP orders and sales use minimized data, current permissions and actual store state workflow', function (): void {
    Queue::fake();
    $staff = staffMcpEmployee('ViewAny:Order', 'View:Order', 'Update:Order');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $reader = staffMcpEmployee('View:Product');
    $readerToken = staffMcpTokens($this, $reader)['access_token'];

    $order = Order::factory()->create(['status' => 'confirmed', 'payment_method' => 'thawani', 'paid_at' => '2027-01-01 08:00:00', 'total_baisa' => 1050, 'subtotal_baisa' => 1000, 'vat_baisa' => 50]);
    $other = Order::factory()->create(['status' => 'pending_payment', 'payment_method' => 'thawani']);
    OrderItem::factory()->for($order)->create(['product_name' => 'Coffee', 'quantity' => 2]);
    staffMcpCall($this, $token, 'list_store_orders', ['status' => 'confirmed'])->assertJsonPath('result.structuredContent.data.0.reference', $order->reference);
    staffMcpCall($this, $token, 'get_store_order', ['reference' => $order->reference])->assertJsonPath('result.structuredContent.items.0.product_name', 'Coffee')
        ->assertJsonMissingPath('result.structuredContent.customer_phone')->assertJsonMissingPath('result.structuredContent.customer_email')->assertJsonMissingPath('result.structuredContent.payment_token');
    staffMcpCall($this, $token, 'get_store_sales_summary', ['from' => '2027-01-01', 'to' => '2027-01-01'])->assertJsonPath('result.structuredContent.totals.0.gross_baisa', 1050);
    staffMcpCall($this, $token, 'change_store_order_status', ['reference' => $order->reference, 'expected_status' => 'confirmed', 'status' => 'cancelled', 'note' => 'Paid order cannot be cancelled'])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'change_store_order_status', ['reference' => $other->reference, 'expected_status' => 'pending_payment', 'status' => 'confirmed'])->assertJsonPath('result.isError', true);
    staffMcpCall($this, $token, 'change_store_order_status', ['reference' => $order->reference, 'expected_status' => 'confirmed', 'status' => 'preparing'])->assertJsonPath('result.structuredContent.status', 'preparing');
    staffMcpCall($this, $token, 'change_store_order_status', ['reference' => $order->reference, 'expected_status' => 'confirmed', 'status' => 'ready_for_pickup'])->assertJsonPath('result.isError', true);
    expect($order->refresh()->status->getValue())->toBe('preparing')->and((int) $order->statusHistory()->firstOrFail()->actor_user_id)->toBe($staff->id);
    staffMcpRequest($this, 'tools/call', ['name' => 'get_store_order', 'arguments' => ['reference' => $order->reference]], $readerToken)->assertBadRequest();
});

test('store MCP requires explicit workspace board permissions even for panel administrators', function (): void {
    $staff = staffMcpEmployee();
    $staff->assignRole(Role::findOrCreate('super_admin', 'web'));
    $token = staffMcpTokens($this, $staff)['access_token'];

    staffMcpCall($this, $token, 'list_store_products', [])->assertJsonPath('result.structuredContent.total', 0);
    staffMcpRequest($this, 'tools/call', ['name' => 'list_barista_orders', 'arguments' => []], $token)->assertBadRequest();
    staffMcpRequest($this, 'tools/call', ['name' => 'list_pickup_orders', 'arguments' => []], $token)->assertBadRequest();

    $staff->givePermissionTo(Permission::findOrCreate('View:BaristaBoard', 'web'));
    staffMcpCall($this, $token, 'list_barista_orders', [])->assertJsonPath('result.structuredContent.total', 0);
    staffMcpRequest($this, 'tools/call', ['name' => 'list_pickup_orders', 'arguments' => []], $token)->assertBadRequest();
    $staff->revokePermissionTo('View:BaristaBoard');
    staffMcpRequest($this, 'tools/call', ['name' => 'list_barista_orders', 'arguments' => []], $token)->assertBadRequest();
});

test('barista and pickup staff MCP tools respect existing workflow permissions and schedule', function (): void {
    Queue::fake();
    $barista = staffMcpEmployee('View:Product', 'View:BaristaBoard', 'Prepare:BaristaOrders');
    $baristaToken = staffMcpTokens($this, $barista)['access_token'];
    $pickup = staffMcpEmployee('View:Product', 'View:PickupBoard', 'Complete:PickupOrders');
    $pickupToken = staffMcpTokens($this, $pickup)['access_token'];
    $order = Order::factory()->create(['status' => 'confirmed', 'payment_method' => 'thawani', 'paid_at' => now(), 'pickup_type' => 'scheduled', 'pickup_at' => now()->addHours(2)]);
    staffMcpCall($this, $baristaToken, 'list_barista_orders', [])->assertJsonPath('result.structuredContent.data.0.reference', $order->reference)->assertJsonMissingPath('result.structuredContent.data.0.total_baisa');
    staffMcpCall($this, $baristaToken, 'change_barista_order_status', ['reference' => $order->reference, 'expected_status' => 'confirmed', 'status' => 'accepted'])->assertJsonPath('result.structuredContent.status', 'accepted');
    staffMcpCall($this, $baristaToken, 'change_barista_order_status', ['reference' => $order->reference, 'expected_status' => 'accepted', 'status' => 'preparing'])->assertJsonPath('result.isError', true);
    $order->update(['pickup_at' => now()->addMinutes(15)]);
    staffMcpCall($this, $baristaToken, 'change_barista_order_status', ['reference' => $order->reference, 'expected_status' => 'accepted', 'status' => 'preparing'])->assertJsonPath('result.structuredContent.status', 'preparing');
    staffMcpCall($this, $baristaToken, 'change_barista_order_status', ['reference' => $order->reference, 'expected_status' => 'preparing', 'status' => 'ready_for_pickup'])->assertJsonPath('result.structuredContent.status', 'ready_for_pickup');
    staffMcpCall($this, $pickupToken, 'list_pickup_orders', [])->assertJsonPath('result.structuredContent.data.0.reference', $order->reference);
    staffMcpRequest($this, 'tools/call', ['name' => 'complete_pickup_order', 'arguments' => ['reference' => $order->reference, 'expected_status' => 'ready_for_pickup']], $baristaToken)->assertBadRequest();
    staffMcpCall($this, $pickupToken, 'complete_pickup_order', ['reference' => $order->reference, 'expected_status' => 'ready_for_pickup'])->assertJsonPath('result.structuredContent.status', 'completed');
    expect($order->refresh()->status->getValue())->toBe('completed');
});

test('MCP operation receipts replay a lost response and reject key reuse or revoked access', function (): void {
    Queue::fake();
    $staff = staffMcpEmployee('Create:Discount', 'ViewAny:Discount');
    $grant = staffMcpTokens($this, $staff);
    $token = $grant['access_token'];
    $other = staffMcpEmployee('Create:Discount');
    $otherToken = staffMcpTokens($this, $other)['access_token'];
    $event = Event::factory()->create();
    $key = (string) Str::uuid();
    $payload = ['slug' => $event->slug, 'name' => 'Retry-safe family', 'amount_baisa' => 1000, 'request_key' => $key];

    staffMcpCall($this, $token, 'create_event_discount', array_diff_key($payload, ['request_key' => true]))
        ->assertJsonPath('result.isError', true);
    expect($event->discounts()->count())->toBe(0);

    $receipt = staffMcpCall($this, $token, 'create_event_discount', $payload)->assertJsonPath('result.isError', false)->json('result.structuredContent');
    $retry = staffMcpCall($this, $token, 'create_event_discount', array_reverse($payload, true))->assertJsonPath('result.isError', false)->json('result.structuredContent');
    expect($retry)->toBe($receipt)->and($event->discounts()->count())->toBe(1);

    staffMcpCall($this, $token, 'create_event_discount', [...$payload, 'amount_baisa' => 2000])->assertJsonPath('result.isError', true);
    expect($event->discounts()->count())->toBe(1);

    $otherReceipt = staffMcpCall($this, $otherToken, 'create_event_discount', $payload)->assertJsonPath('result.isError', false)->json('result.structuredContent');
    expect($otherReceipt['discount_id'])->not->toBe($receipt['discount_id'])->and($event->discounts()->count())->toBe(2);

    $refreshed = $this->post(StaffMcpClient::TOKEN_PATH, [
        'grant_type' => 'refresh_token', 'client_id' => staffMcpClient()->getKey(), 'refresh_token' => $grant['refresh_token'],
    ])->assertOk()->json('access_token');
    staffMcpRequest($this, 'tools/call', ['name' => 'create_event_discount', 'arguments' => $payload], $token)->assertUnauthorized();
    expect(staffMcpCall($this, $refreshed, 'create_event_discount', $payload)->json('result.structuredContent'))->toBe($receipt);
    $staff->revokePermissionTo('Create:Discount');
    staffMcpRequest($this, 'tools/call', ['name' => 'create_event_discount', 'arguments' => $payload], $refreshed)->assertBadRequest();
    expect($event->discounts()->count())->toBe(2);
});

test('event details supply revision and approved event fields, stale writes do not change them', function (): void {
    $staff = staffMcpEmployee('View:Event', 'Update:Event');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $event = Event::factory()->create(['priority' => 2, 'interest_requires_student' => true, 'interest_minimum_grade' => 7, 'interest_maximum_grade' => 12]);
    $initial = staffMcpCall($this, $token, 'get_event_details', ['slug' => $event->slug])
        ->assertJsonPath('result.structuredContent.priority', 2)
        ->assertJsonPath('result.structuredContent.interest_minimum_grade', 7)
        ->json('result.structuredContent.revision');
    expect($initial)->toBeString()->toHaveLength(64);

    staffMcpCall($this, $token, 'update_event', [
        'slug' => $event->slug, 'priority' => 5, 'event_date' => '2027-02-04', 'expected_revision' => $initial, 'request_key' => (string) Str::uuid(),
    ])->assertJsonPath('result.isError', false);
    staffMcpCall($this, $token, 'update_event', ['slug' => $event->slug, 'priority' => 8, 'expected_revision' => $initial])
        ->assertJsonPath('result.isError', true);
    expect($event->refresh()->priority)->toBe(5)->and($event->event_date->toDateString())->toBe('2027-02-04');
    $current = staffMcpCall($this, $token, 'get_event_details', ['slug' => $event->slug])->json('result.structuredContent.revision');
    expect($current)->not->toBe($initial);
    staffMcpCall($this, $token, 'update_event', ['slug' => $event->slug, 'event_date' => null, 'interest_minimum_grade' => 9, 'expected_revision' => $current])
        ->assertJsonPath('result.isError', false);
    expect($event->refresh()->event_date)->toBeNull()->and($event->interest_minimum_grade)->toBe(9);
});

test('tool discovery and output contracts expose only currently permitted capabilities', function (): void {
    $staff = staffMcpEmployee('View:Event');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $tools = staffMcpRequest($this, 'tools/list', ['per_page' => 50], $token)->assertOk()->json('result.tools');
    expect(collect($tools)->pluck('name')->all())->toBe(['get_event', 'get_event_details']);
    foreach ($tools as $tool) {
        expect($tool['outputSchema']['properties'])->toHaveKey('slug');
    }
    staffMcpRequest($this, 'tools/call', ['name' => 'list_bookings', 'arguments' => []], $token)->assertBadRequest();
});

test('all 42 authorized tools advertise success contracts and unsafe creates require request keys', function (): void {
    $staff = User::factory()->admin()->create();
    foreach (['Approve:Booking', 'Cancel:Booking', 'View:BaristaBoard', 'Prepare:BaristaOrders', 'View:PickupBoard', 'Complete:PickupOrders'] as $permission) {
        $staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $token = staffMcpTokens($this, $staff)['access_token'];
    $tools = collect(staffMcpRequest($this, 'tools/list', ['per_page' => 50], $token)->assertOk()->json('result.tools'))->keyBy('name');
    expect($tools)->toHaveCount(42);
    foreach ($tools as $tool) {
        expect($tool['outputSchema']['type'])->toBe('object')
            ->and($tool['outputSchema']['properties'])->not->toBeEmpty();
    }
    foreach (['create_event_discount', 'create_event_price_tier', 'create_event_payment_plan'] as $name) {
        expect($tools[$name]['inputSchema']['required'])->toContain('request_key');
    }
});

test('store keyed retries preserve stock and product revisions reject stale edits', function (): void {
    $staff = staffMcpEmployee('ViewAny:Category', 'View:Product', 'ViewAny:Product', 'Create:Category', 'Create:Product', 'Update:Product', 'Adjust:ProductStock');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $category = staffMcpCall($this, $token, 'create_store_category', ['slug' => 'safe-coffee', 'name' => 'Coffee'])->assertJsonPath('result.isError', false)->json('result.structuredContent.id');
    $productArgs = ['slug' => 'safe-latte', 'name' => 'Latte', 'category_id' => $category, 'option_name' => 'Regular', 'sku' => 'SAFE-LATTE', 'price_baisa' => 1000, 'tracks_inventory' => true, 'request_key' => (string) Str::uuid()];
    $created = staffMcpCall($this, $token, 'create_store_product', $productArgs)->assertJsonPath('result.isError', false)->json('result.structuredContent');
    $again = staffMcpCall($this, $token, 'create_store_product', $productArgs)->assertJsonPath('result.isError', false)->json('result.structuredContent');
    expect($again)->toBe($created)->and(Product::query()->where('slug', 'safe-latte')->count())->toBe(1);
    $before = staffMcpCall($this, $token, 'get_store_product', ['slug' => 'safe-latte'])->json('result.structuredContent');
    $revision = $before['options'][0]['revision'];
    $optionId = $created['option_id'];

    $adjust = ['slug' => 'safe-latte', 'option_id' => $optionId, 'expected_stock_on_hand' => 0, 'quantity_change' => 5, 'reason' => 'Synthetic inventory', 'request_key' => (string) Str::uuid()];
    $stock = staffMcpCall($this, $token, 'adjust_store_stock', $adjust)->assertJsonPath('result.structuredContent.stock_after', 5)->json('result.structuredContent');
    $replay = staffMcpCall($this, $token, 'adjust_store_stock', $adjust)->assertJsonPath('result.isError', false)->json('result.structuredContent');
    expect($replay)->toBe($stock)->and(InventoryMovement::query()->where('product_option_id', $optionId)->count())->toBe(1);

    staffMcpCall($this, $token, 'update_store_product_option', ['slug' => 'safe-latte', 'option_id' => $optionId, 'price_baisa' => 2000, 'expected_revision' => $revision])
        ->assertJsonPath('result.isError', true)->assertJsonPath('result.content.0._meta.code', 'conflict');
    staffMcpCall($this, $token, 'get_store_product', ['slug' => 'safe-latte'])->assertJsonPath('result.structuredContent.options.0.price_baisa', 1000);

    $receipt = DB::table('staff_mcp_operation_receipts')->where('staff_id', $staff->id)->where('tool', 'adjust_store_stock')->first();
    expect(json_encode($receipt))->not->toContain($adjust['request_key'], $adjust['reason']);
});
