<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Services\Subscriptions;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UsageConcurrencyTest extends TestCase
{
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            // Forked connections commit fixtures: the next transactional test needs a fresh isolated schema.
            RefreshDatabaseState::$migrated = false;
        }
    }

    public function test_native_mariadb_final_allowance_is_atomic_between_processes(): void
    {
        if (config('database.default') !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Run the approved isolated MariaDB integration script with pcntl for this native race test.');
        }
        if (! preg_match('/^itoc_test_[a-f0-9]{12}$/D', (string) config('database.connections.mariadb.database'))) {
            $this->fail('Native race test refuses any database except a freshly generated integration-test schema.');
        }
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(CatalogSeeder::class);
        $plan = Plan::firstOrFail();
        $plan->update(['price_minor' => 1, 'currency' => 'USD', 'limits' => [...$plan->limits, 'monthly_responses' => 1]]);
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'cloud_admin')->firstOrFail()->id])->save();
        $organization = Organization::create(['name' => 'Native concurrency test']);
        $organization->users()->attach($owner->id, ['role_id' => $organization->roles()->where('key', 'owner')->firstOrFail()->id]);
        app(Subscriptions::class)->request($organization, $owner);
        $this->grantComplimentaryAccess($organization);
        $directory = sys_get_temp_dir().'/itoc-native-race-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        DB::disconnect('mariadb');
        try {
            $children = [];
            for ($index = 0; $index < 2; $index++) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    $this->fail('Unable to fork native quota test');
                }
                if ($pid === 0) {
                    DB::purge('mariadb');
                    touch($directory.'/ready-'.$index);
                    $deadline = microtime(true) + 10;
                    while (! is_file($directory.'/go') && microtime(true) < $deadline) {
                        usleep(1000);
                    }
                    try {
                        app(UsageLedger::class)->reserve(Organization::findOrFail($organization->id), 'native-'.$index, 'payload-'.$index);
                        $result = 'reserved';
                    } catch (ValidationException $error) {
                        $result = array_key_exists('quota', $error->errors()) ? 'quota_exhausted' : 'unexpected_validation';
                    } catch (\Throwable) {
                        $result = 'unexpected_failure';
                    }
                    file_put_contents($directory.'/result-'.$index, $result);
                    exit(0);
                }
                $children[] = $pid;
            }
            $deadline = microtime(true) + 10;
            while ((! is_file($directory.'/ready-0') || ! is_file($directory.'/ready-1')) && microtime(true) < $deadline) {
                usleep(1000);
            }
            touch($directory.'/go');
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status));
            }
            $results = [file_get_contents($directory.'/result-0'), file_get_contents($directory.'/result-1')];
            sort($results);
            $this->assertSame(['quota_exhausted', 'reserved'], $results);
            DB::purge('mariadb');
            $this->assertSame(1, $organization->usagePeriods()->firstOrFail()->reserved);
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
            DB::purge('mariadb');
        }
    }
}
