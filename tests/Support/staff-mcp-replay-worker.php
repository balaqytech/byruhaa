<?php

// Independent process for StaffMcpReceiptConcurrencyTest only.
use App\Modules\Events\Services\McpEventManagement;
use App\Modules\Identity\Models\User;
use App\Support\Mcp\StaffMcpWriteOperation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Passport\AccessToken;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('STAFF_MCP_REPLAY_TEST') !== '1' || ! app()->environment('testing')
    || DB::getDriverName() !== 'mysql' || DB::getDatabaseName() !== 'staff_mcp_replay_test'
    || config('database.connections.mysql.host') !== '127.0.0.1') {
    exit(2);
}
config(['staff-mcp.enabled' => true, 'byruhaa.admin_integration.outbound_events_enabled' => false]);
Queue::fake();
[$script, $staffId, $tokenId, $slug, $key, $barrier, $index] = $argv;
$staff = User::query()->findOrFail((int) $staffId);
$token = new AccessToken(['oauth_access_token_id' => $tokenId]);
$management = app(McpEventManagement::class);
$tool = 'create_event_discount';
touch($barrier.'/'.$index.'.ready');
$deadline = microtime(true) + 25;
while (! is_file($barrier.'/go') && microtime(true) < $deadline) {
    usleep(20000);
}
if (! is_file($barrier.'/go')) {
    exit(3);
}
$result = app(StaffMcpWriteOperation::class)->execute($staff, $token, $tool, [
    'slug' => $slug, 'name' => 'Concurrent synthetic discount', 'amount_baisa' => 1000, 'request_key' => $key,
], fn (User $actor): bool => $management->allowed($actor, $tool), function (User $actor, array $args) use ($management, $tool): array {
    // Hold the winning actor lock long enough to overlap the other process.
    usleep(1000000);
    $data = $management->validate($tool, $args);

    return $management->execute($actor, $tool, $data, $management->snapshot($tool, $data));
});
echo json_encode($result, JSON_THROW_ON_ERROR);
