<?php

namespace Tests\Unit;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StaffMcpReceiptConcurrencyTest extends TestCase
{
    public function test_two_independent_connections_with_same_actor_key_create_at_most_one_discount(): void
    {
        if (getenv('STAFF_MCP_REPLAY_TEST') !== '1') {
            $this->markTestSkipped('Opt in only with the dedicated synthetic MariaDB instance.');
        }

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('staff_mcp_replay_test', DB::getDatabaseName());
        $this->assertSame('127.0.0.1', config('database.connections.mysql.host'));
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        config(['staff-mcp.enabled' => true]);
        $staff = User::factory()->create();
        $staff->givePermissionTo(Permission::findOrCreate('Create:Discount', 'web'));
        $event = Event::factory()->create();
        $tokens = [(string) Str::uuid(), (string) Str::uuid()];
        foreach ($tokens as $id) {
            Passport::token()->newQuery()->create([
                'id' => $id,
                'user_id' => $staff->id,
                'client_id' => (string) Str::uuid(),
                'scopes' => ['mcp:use'],
                'revoked' => false,
                'expires_at' => now()->addMinutes(15),
            ]);
        }
        $key = (string) Str::uuid();
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'staff-mcp-race-'.Str::uuid();
        mkdir($barrier);
        $worker = base_path('tests/Support/staff-mcp-replay-worker.php');
        $processes = [];
        try {
            foreach ($tokens as $index => $token) {
                $processes[] = new Process([PHP_BINARY, $worker, (string) $staff->id, $token, $event->slug, $key, $barrier, (string) $index], base_path(), timeout: 45);
            }
            foreach ($processes as $process) {
                $process->start();
            }

            $deadline = microtime(true) + 25;
            while ((! is_file($barrier.'/0.ready') || ! is_file($barrier.'/1.ready')) && microtime(true) < $deadline) {
                usleep(20000);
            }
            $this->assertFileExists($barrier.'/0.ready', $processes[0]->getErrorOutput());
            $this->assertFileExists($barrier.'/1.ready', $processes[1]->getErrorOutput());
            touch($barrier.'/go');

            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $results[] = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            }

            $this->assertSame(1, $event->discounts()->count());
            $this->assertSame(1, DB::table('staff_mcp_operation_receipts')->where('staff_id', $staff->id)->count());
            $this->assertEqualsCanonicalizing([true, false], array_column($results, 'replayed'));
            $this->assertSame($results[0]['result'], $results[1]['result']);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            foreach (['0.ready', '1.ready', 'go'] as $file) {
                if (is_file($barrier.'/'.$file)) {
                    unlink($barrier.'/'.$file);
                }
            }
            rmdir($barrier);
        }
    }
}
