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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Permission;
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
        ->assertJsonCount(4, 'result.tools');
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
    expect(array_keys($detail->json('result.structuredContent')))->toBe(['reference', 'state', 'participant_count', 'event']);
    expect(array_keys($detail->json('result.structuredContent.event')))->toBe(['slug', 'name', 'starts_at', 'ends_at', 'status', 'enrollment_status']);

    staffMcpCall($this, $eventsToken, 'list_bookings', $filtered)
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
    staffMcpCall($this, $eventsToken, 'get_booking', ['reference' => $booking->reference])
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');

    $staff->revokePermissionTo('ViewAny:Booking');
    staffMcpCall($this, $token, 'list_bookings', $filtered)
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
    staffMcpCall($this, $token, 'get_booking', ['reference' => $booking->reference])
        ->assertJsonPath('result.structuredContent.reference', $booking->reference);

    $staff->revokePermissionTo('View:Booking');
    staffMcpCall($this, $token, 'get_booking', ['reference' => $booking->reference])
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
    $staff->revokePermissionTo('View:Event');
    staffMcpCall($this, $token, 'get_event', ['slug' => $event->slug])
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
    $staff->revokePermissionTo('ViewAny:Event');
    staffMcpCall($this, $token, 'list_events')
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');

    Log::shouldHaveReceived('info')->with('staff_mcp.tool_call', [
        'staff_id' => $staff->getKey(), 'tool' => 'list_bookings', 'outcome' => 'success',
    ])->once();
    Log::shouldHaveReceived('info')->with('staff_mcp.tool_call', [
        'staff_id' => $eventsOnly->getKey(), 'tool' => 'list_bookings', 'outcome' => 'forbidden',
    ])->once();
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

test('Claude can approve the exact booking only after its staff member confirms in Byruha', function (): void {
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
        ->assertJsonPath('result.tools.4.name', 'approve_booking')
        ->assertJsonPath('result.tools.4.annotations.destructiveHint', true)
        ->assertJsonPath('result.tools.4.annotations.readOnlyHint', false);

    $confirmation = staffMcpBookingApproval($this, $token, $booking);
    $arguments = ['reference' => $booking->reference, 'confirmation_id' => $confirmation['confirmation_id']];

    staffMcpCall($this, $token, 'approve_booking', [...$arguments, 'confirmed' => true])
        ->assertJsonPath('result.isError', true);
    $this->post($confirmation['confirmation_url'], headers: ['Authorization' => 'Bearer '.$token])
        ->assertRedirect(route('filament.admin.auth.login'));

    $this->actingAs($staff, 'web')->get($confirmation['confirmation_url'])
        ->assertOk()->assertSee($booking->reference)->assertSee($booking->event->name);

    staffMcpCall($this, $token, 'approve_booking', $arguments)->assertJsonPath('result.isError', true);
    expect($booking->refresh()->state)->toBeInstanceOf(PendingReview::class);

    $this->actingAs($staff, 'web')->post($confirmation['confirmation_url'])->assertRedirect();
    expect($booking->refresh()->state)->toBeInstanceOf(PendingReview::class);

    staffMcpCall($this, $token, 'approve_booking', [...$arguments, 'reference' => $otherBooking->reference])
        ->assertJsonPath('result.isError', true);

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

test('booking approval confirmations are limited to the requesting staff connection and expire', function (): void {
    $staff = staffMcpEmployee(McpBookingApproval::PERMISSION);
    $otherStaff = staffMcpEmployee(McpBookingApproval::PERMISSION);
    $token = staffMcpTokens($this, $staff)['access_token'];
    $otherToken = staffMcpTokens($this, $staff)['access_token'];
    $booking = Booking::factory()->create();
    BookingFamilyMember::factory()->for($booking)->create();
    $confirmation = staffMcpBookingApproval($this, $token, $booking);
    $arguments = ['reference' => $booking->reference, 'confirmation_id' => $confirmation['confirmation_id']];

    $this->actingAs($otherStaff, 'web')->get($confirmation['confirmation_url'])->assertNotFound();
    $this->post($confirmation['confirmation_url'])->assertNotFound();

    $this->actingAs($staff, 'web')->post($confirmation['confirmation_url'])->assertRedirect();
    staffMcpCall($this, $otherToken, 'approve_booking', $arguments)->assertJsonPath('result.isError', true);
    $this->travel(6)->minutes();
    $this->actingAs($staff, 'web')->get($confirmation['confirmation_url'])->assertGone();
    staffMcpCall($this, $token, 'approve_booking', $arguments)->assertJsonPath('result.isError', true);

    expect($booking->refresh()->state)->toBeInstanceOf(PendingReview::class);
});

test('revoking approval permission blocks both the browser confirmation and execution with the same token', function (): void {
    $staff = staffMcpEmployee(McpBookingApproval::PERMISSION, 'ViewAny:Booking');
    $token = staffMcpTokens($this, $staff)['access_token'];
    $booking = Booking::factory()->create();
    BookingFamilyMember::factory()->for($booking)->create();
    $confirmation = staffMcpBookingApproval($this, $token, $booking);
    $unconfirmed = staffMcpBookingApproval($this, $token, $booking);

    $this->actingAs($staff, 'web')->post($confirmation['confirmation_url'])->assertRedirect();
    $staff->revokePermissionTo(McpBookingApproval::PERMISSION);
    $this->actingAs($staff, 'web')->post($unconfirmed['confirmation_url'])->assertForbidden();
    staffMcpRequest($this, 'tools/call', [
        'name' => 'approve_booking',
        'arguments' => ['reference' => $booking->reference, 'confirmation_id' => $confirmation['confirmation_id']],
    ], $token)->assertBadRequest()->assertJsonPath('error.code', -32602);

    expect($booking->refresh()->state)->toBeInstanceOf(PendingReview::class);
});

test('changes to the booking or cancellation of the event invalidate a human confirmation', function (string $change): void {
    $staff = staffMcpEmployee(McpBookingApproval::PERMISSION);
    $token = staffMcpTokens($this, $staff)['access_token'];
    $booking = Booking::factory()->create();
    $attendee = BookingFamilyMember::factory()->for($booking)->create();
    $confirmation = staffMcpBookingApproval($this, $token, $booking);

    $this->actingAs($staff, 'web')->post($confirmation['confirmation_url'])->assertRedirect();
    match ($change) {
        'attendees' => BookingFamilyMember::factory()->for($booking)->create(),
        'event' => $booking->event->update(['status' => EventStatus::Cancelled]),
    };
    staffMcpCall($this, $token, 'approve_booking', [
        'reference' => $booking->reference,
        'confirmation_id' => $confirmation['confirmation_id'],
    ])->assertJsonPath('result.isError', true);

    expect($booking->refresh()->state)->toBeInstanceOf(PendingReview::class)
        ->and($attendee->contract()->count())->toBe(0);
})->with([
    'attendees changed' => 'attendees',
    'event cancelled' => 'event',
]);

/** @return array{confirmation_id: string, confirmation_url: string} */
function staffMcpBookingApproval(TestCase $test, string $token, Booking $booking): array
{
    return staffMcpCall($test, $token, 'approve_booking', ['reference' => $booking->reference])
        ->assertJsonPath('result.structuredContent.status', 'confirmation_required')
        ->assertJsonPath('result.structuredContent.reference', $booking->reference)
        ->json('result.structuredContent');
}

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
