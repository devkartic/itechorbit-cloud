<?php

use App\AI\Crawling\WebsiteSyncScheduler;
use App\AI\Ingestion\IndexProvisioner;
use App\Console\LocalAcceptance;
use App\Domain\Notifications\Events;
use App\Domain\Notifications\Lifecycle;
use App\Domain\Purchases\Purchases;
use App\Jobs\PurgeWebsiteArtifacts;
use App\Jobs\VerifyWebsiteOwnership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Models\VisitorChatRequest;
use App\Models\Website;
use App\Models\WebsiteCleanupTask;
use App\Services\Audit;
use App\Services\UsageLedger;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('cloud:dependencies', function (): int {
    try {
        DB::select('SELECT 1');
        Redis::connection()->ping();
    } catch (Throwable) {
        $this->error('Application dependencies are not ready.');

        return 1;
    }

    return 0;
})->purpose('Check database and Redis connectivity without exposing connection details');

Schedule::call(fn () => file_put_contents('/tmp/itoc-scheduler-heartbeat', (string) time()))
    ->everyMinute()->name('cloud-scheduler-heartbeat');

Artisan::command('cloud:scheduler-health', function (): int {
    $path = '/tmp/itoc-scheduler-heartbeat';
    if (! is_file($path) || time() - (int) file_get_contents($path) > 120) {
        $this->error('Scheduler heartbeat is missing or stale.');

        return 1;
    }

    return 0;
})->purpose('Require a recent heartbeat from the scheduler');

Artisan::command('cloud:grant-admin {email}', function (): int {
    $user = User::where('email', $this->argument('email'))->whereNotNull('email_verified_at')->first();
    if (! $user) {
        $this->error('A verified Cloud account is required.');

        return 1;
    }
    DB::transaction(function () use ($user): void {
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'cloud_admin')->firstOrFail()->id])->save();
        Audit::record(null, null, 'platform_admin.granted', (string) $user->id);
    });
    $this->info('Platform administrator access granted to the specified Cloud account.');

    return 0;
})->purpose('Explicit operator-only grant; never exposed via HTTP or seeded by default');

Artisan::command('cloud:release-expired-usage', function (): int {
    Organization::select('id')->chunkById(100, function ($organizations): void {
        foreach ($organizations as $organization) {
            app(UsageLedger::class)->releaseExpired($organization);
        }
    });

    return 0;
})->purpose('Release expired unconsumed response reservations without deleting records');
Schedule::command('cloud:release-expired-usage')->everyMinute()->withoutOverlapping();

Artisan::command('cloud:sync-websites', function (): int {
    $count = app(WebsiteSyncScheduler::class)->dispatchDue();
    $this->info('Website sync jobs queued: '.$count);

    return 0;
})->purpose('Queue due tenant-scoped website syncs using each active subscription interval');
Schedule::command('cloud:sync-websites')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('cloud:verify-websites', function (): int {
    Website::whereNotNull('verified_at')->whereNotNull('verification_token')
        ->where(fn ($q) => $q->where('verification_next_check_at', '<=', now())->orWhereNull('verification_next_check_at'))->select('id', 'organization_id')->chunkById(100, function ($sites): void {
            foreach ($sites as $site) {
                VerifyWebsiteOwnership::dispatch($site->organization_id, $site->id);
            }
        });

    return 0;
})->purpose('Queue periodic HTML/meta or root-file ownership checks without crawling website content');
Schedule::command('cloud:verify-websites')->hourly()->withoutOverlapping();

Artisan::command('cloud:provision-index {--apply}', function (): int {
    if (! $this->option('apply')) {
        $this->info('Plan: probe the configured embedding model and create/validate a versioned Qdrant collection. No data deletion.');

        return 0;
    }
    try {
        app(IndexProvisioner::class)->provision();
    } catch (Throwable) {
        $this->error('Knowledge index provisioning failed safely. Check model availability, dimensions, collection identity and private service readiness.');

        return 1;
    }
    $this->info('Knowledge collection and tenant filter indexes are ready.');

    return 0;
})->purpose('Explicit operator-only compatible embedding/index provisioning; never delete an existing collection');

Artisan::command('cloud:grant-super-admin {email}', function (): int {
    $user = User::where('email', strtolower($this->argument('email')))->whereNotNull('email_verified_at')->first();
    if (! $user) {
        $this->error('A verified Cloud account is required.');

        return 1;
    }
    $role = PlatformRole::where('key', 'super_admin')->firstOrFail();
    $user->forceFill(['platform_role_id' => $role->id])->save();
    Audit::record(null, null, 'access.super-admin.granted', (string) $user->id);
    $this->info('Super administrator access granted to the specified Cloud account.');

    return 0;
})->purpose('Explicit operator recovery/bootstrap of a verified Cloud super administrator');

Artisan::command('cloud:lifecycle', function (): int {
    app(Lifecycle::class)->tick();
    $this->info('Lifecycle events reconciled without deleting customer data.');

    return 0;
});
Schedule::command('cloud:lifecycle')->everyMinute()->withoutOverlapping();

Artisan::command('cloud:local-demo {--apply}', function (): int {
    if (! $this->option('apply')) {
        $this->info('Plan: create separate synthetic local demo accounts and a complimentary organization.');

        return 0;
    }
    if (! app()->environment(['local', 'development']) || ! str_ends_with((string) config('cloud.dashboard_host'), '.local')) {
        $this->error('Demo setup is restricted to the local Cloud workspace.');

        return 1;
    }
    $emails = ['super-admin@cloud.test', 'owner@cloud.test', 'staff@cloud.test'];
    if (User::whereIn('email', $emails)->exists()) {
        $this->error('Demo accounts already exist. Existing credentials and roles were not changed.');

        return 1;
    }
    $result = DB::transaction(function () use ($emails): array {
        $users = [];
        $credentials = [];
        foreach ($emails as $email) {
            $password = 'Local!9'.Str::random(48);
            $user = User::create(['name' => ucfirst(explode('@', $email)[0]).' (local demo)', 'email' => $email, 'password' => $password]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $users[] = $user;
            $credentials[] = ['email' => $email, 'password' => $password];
        }
        $users[0]->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->firstOrFail()->id])->save();
        $org = Organization::create(['name' => 'Local Demo Organization']);
        $org->users()->attach($users[1]->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        $org->users()->attach($users[2]->id, ['role_id' => $org->roles()->where('key', 'member')->value('id')]);
        app(Purchases::class)->complimentary($users[0], $org, Plan::where('code', 'standard')->firstOrFail(), 'Authorized local demonstration, no payment or commercial price');
        Audit::record(null, $org, 'local.demo.created', $org->id);

        return ['url' => config('app.url').'/login', 'organization_id' => $org->id, 'accounts' => $credentials, 'note' => 'Synthetic local accounts only. Cloud administrator must enroll MFA. No existing accounts changed.'];
    });
    $this->line(json_encode($result, JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Create isolated synthetic local demo identities; never overwrite existing accounts');

Artisan::command('cloud:local-acceptance', function (): int {
    $acceptance = app(LocalAcceptance::class);
    try {
        $this->line(json_encode($acceptance->run(), JSON_THROW_ON_ERROR));

        return 0;
    } catch (Throwable) {
        $this->error('Local acceptance failed at '.$acceptance->stage.'. Credentials and provider output are not printed.');

        return 1;
    }
})->purpose('Real AI/vector/API/widget acceptance in an isolated test schema only');

Artisan::command('cloud:reset-mfa {email} {--reason=} {--apply}', function (): int {
    if (! $this->option('apply')) {
        $this->info('Plan: after independently verifying identity, clear MFA and invalidate sessions for the specified verified account. Use --reason and --apply.');

        return 0;
    }
    $reason = trim((string) $this->option('reason'));
    if (strlen($reason) < 10 || strlen($reason) > 500) {
        $this->error('An identity-verification reference/reason of 10–500 characters is required. Never include credentials.');

        return 1;
    }
    DB::transaction(function () use ($reason): void {
        $user = User::where('email', strtolower($this->argument('email')))->whereNotNull('email_verified_at')->where('is_active', true)->lockForUpdate()->firstOrFail();
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null, 'remember_token' => null, 'auth_version' => $user->auth_version + 1])->save();
        Audit::record(null, null, 'security.mfa.operator_reset', (string) $user->id, ['reason' => $reason]);
        Events::record('security.mfa.changed', 'security:'.Str::ulid(), null, (string) $user->id, [$user->id]);
    });
    $this->info('MFA reset and existing sessions invalidated. Cloud-role users must enroll again before administration.');

    return 0;
})->purpose('Trusted operator only: audited MFA recovery after independent identity verification');

Artisan::command('cloud:retry-website-cleanup', function (): int {
    WebsiteCleanupTask::where('available_at', '<=', now())->select('id')->chunkById(100, function ($tasks): void {
        foreach ($tasks as $task) {
            PurgeWebsiteArtifacts::dispatch($task->id);
        }
    });

    return 0;
})->purpose('Retry durable, scoped cleanup of files and vectors after website deletion');
Schedule::command('cloud:retry-website-cleanup')->everyMinute()->withoutOverlapping();

// Temporary visitor payloads contain encrypted questions and answers; do not retain them as a second history store.
Schedule::call(function (): void {
    VisitorChatRequest::where('updated_at', '<', now()->subHour())->delete();
})->hourly()->name('visitor-chat-retention')->withoutOverlapping();
