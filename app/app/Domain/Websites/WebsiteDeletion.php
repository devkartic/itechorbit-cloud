<?php

namespace App\Domain\Websites;

use App\Domain\Subscriptions\ProductAccess;
use App\Jobs\PurgeWebsiteArtifacts;
use App\Models\Organization;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteCleanupTask;
use App\Services\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class WebsiteDeletion
{
    /** @return array<string,int> */
    public function preview(Organization $organization, Website $website, User $actor): array
    {
        abort_unless($website->organization_id === $organization->id, 404);
        Gate::forUser($actor)->authorize('websites.delete', $organization);

        return $this->counts($this->references($website)['rows']);
    }

    /** @return array{removed:array<string,int>,cleanup_pending:bool} */
    public function delete(Organization $organization, Website $website, User $actor, string $confirmation): array
    {
        return $this->perform($organization, $website, $actor, $confirmation);
    }

    /**
     * Trusted local operator path; never exposed through HTTP.
     *
     * @return array{removed:array<string,int>,cleanup_pending:bool}
     */
    public function deleteForOperator(Organization $organization, Website $website): array
    {
        abort_unless(app()->runningInConsole() && app()->environment(['local', 'development', 'testing']), 403);

        return $this->perform($organization, $website, null, $website->origin);
    }

    /** @return array{removed:array<string,int>,cleanup_pending:bool} */
    private function perform(Organization $organization, Website $website, ?User $actor, string $confirmation): array
    {
        try {
            return DB::transaction(function () use ($organization, $website, $actor, $confirmation): array {
                $organization = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
                $website = Website::where('organization_id', $organization->id)->whereKey($website->id)->lockForUpdate()->firstOrFail();
                if ($actor) {
                    Gate::forUser($actor->fresh())->authorize('websites.delete', $organization);
                }
                if (! hash_equals($website->origin, $confirmation)) {
                    throw ValidationException::withMessages(['confirmation' => 'Enter the exact website URL to confirm permanent deletion.']);
                }
                app(WebsiteClaims::class)->retire($website);
                $plan = $this->references($website);
                $counts = $this->counts($plan['rows']);
                foreach (DB::table('payment_transactions')->whereIn('purchase_request_id', $plan['rows']['purchase_requests']['ids'])->get(['method', 'external_identity_hash']) as $payment) {
                    DB::table('retired_payment_identities')->insertOrIgnore(['method' => $payment->method, 'external_identity_hash' => $payment->external_identity_hash]);
                }
                foreach (DB::table('subscriptions')->whereIn('id', $plan['rows']['subscriptions']['ids'])->whereNotNull('period_start')->pluck('product_id') as $product) {
                    DB::table('consumed_website_trials')->insertOrIgnore(['fingerprint' => ProductAccess::trialIdentity($organization->id, $product, $website->origin)]);
                }
                // Retain the commercial graph and audit history when a website is removed.
                // Detach ownership instead of deleting invoices, payments or usage records.
                if ($plan['rows']['purchase_requests']['ids'] !== [] || $plan['rows']['subscriptions']['ids'] !== []) {
                    DB::table('organization_products')->whereIn('id', $plan['rows']['organization_products']['ids'])->update(['website_id' => null, 'state' => 'retired']);
                    DB::table('subscriptions')->whereIn('id', $plan['rows']['subscriptions']['ids'])->update(['status' => 'canceled', 'auto_renew' => false, 'cancel_at_period_end' => true, 'canceled_at' => now(), 'ended_at' => now()]);
                    DB::table('subscription_plan_changes')->whereIn('subscription_id', $plan['rows']['subscriptions']['ids'])->where('status', 'scheduled')->update(['status' => 'canceled']);
                    DB::table('purchase_requests')->whereIn('id', $plan['rows']['purchase_requests']['ids'])->whereIn('state', ['pending_payment', 'information_required'])->update(['state' => 'cancelled']);
                    DB::table('invoices')->whereIn('purchase_request_id', $plan['rows']['purchase_requests']['ids'])->where('status', 'open')->update(['status' => 'void']);
                    foreach (['usage_reservations', 'usage_periods', 'entitlement_events', 'organization_entitlement_overrides', 'promotion_redemptions', 'payment_verifications', 'payment_transactions', 'payment_submissions', 'purchase_requests', 'subscription_trials', 'complimentary_grants', 'period_entitlements', 'subscription_periods', 'subscriptions', 'organization_products', 'notification_deliveries', 'outbox_event_recipients', 'outbox_events', 'audit_events'] as $retained) {
                        $plan['rows'][$retained]['ids'] = [];
                    }
                    $plan['files'] = [];
                }
                // Break only the two explicit cycles, keeping FK checks enabled.
                DB::table('pro_ac_knowledge_sources')->whereIn('id', $plan['rows']['pro_ac_knowledge_sources']['ids'])->update(['active_revision_id' => null]);
                DB::table('subscriptions')->whereIn('id', $plan['rows']['subscriptions']['ids'])->update(['current_period_id' => null]);
                foreach ($plan['rows'] as $table => $scope) {
                    DB::table($table)->whereIn($scope['column'], $scope['ids'])->delete();
                }
                $pending = $plan['vectors'] !== [] || $plan['files'] !== [];
                if ($pending) {
                    $task = WebsiteCleanupTask::create(['organization_id' => $organization->id, 'payload' => ['vectors' => $plan['vectors'], 'files' => $plan['files']], 'available_at' => $plan['available_at']]);
                    DB::afterCommit(static function () use ($task): void {
                        try {
                            PurgeWebsiteArtifacts::dispatch($task->id)->delay($task->available_at);
                        } catch (\Throwable) { /* The durable task is retried by the scheduler. */
                        }
                    });
                }
                // Record accountability without retaining the deleted URL or IDs.
                Audit::record($actor, $organization, 'website.deleted', null, ['removed' => $counts, 'artifact_cleanup_pending' => $pending]);

                return ['removed' => $counts, 'cleanup_pending' => $pending];
            }, 3);
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw ValidationException::withMessages(['website' => 'A linked record prevented deletion. Nothing was removed; ask an administrator to review the relationship.']);
            }
            throw $exception;
        }
    }

    /** @return array{rows:array<string,array{column:string,ids:list<int|string>}>,vectors:array<string,list<string>>,files:list<string>,available_at:CarbonImmutable} */
    private function references(Website $website): array
    {
        $org = $website->organization_id;
        $bots = DB::table('pro_ac_chatbots')->where('organization_id', $org)->where('website_id', $website->id)->pluck('id')->all();
        $ownerships = DB::table('organization_products')->where('organization_id', $org)->where('website_id', $website->id)->pluck('id')->all();
        $subscriptions = DB::table('subscriptions')->where('organization_id', $org)->whereIn('organization_product_id', $ownerships)->pluck('id')->all();
        $periods = DB::table('subscription_periods')->where('organization_id', $org)->whereIn('subscription_id', $subscriptions)->pluck('id')->all();
        $usage = DB::table('usage_periods')->where('organization_id', $org)->whereIn('subscription_id', $subscriptions)->pluck('id')->all();
        $reservations = DB::table('usage_reservations')->where('organization_id', $org)->whereIn('usage_period_id', $usage)->pluck('id')->all();
        $sources = DB::table('pro_ac_knowledge_sources')->where('organization_id', $org)->whereIn('chatbot_id', $bots)->pluck('id')->all();
        $revisionRows = DB::table('pro_ac_knowledge_revisions')->where('organization_id', $org)->whereIn('chatbot_id', $bots)->get();
        $revisions = $revisionRows->pluck('id')->all();
        $completions = DB::table('pro_ac_chat_completions')->where('organization_id', $org)->whereIn('chatbot_id', $bots)->pluck('id')->all();
        $keys = DB::table('api_keys')->where('organization_id', $org)->where('website_id', $website->id)->pluck('id')->all();
        $purchases = DB::table('purchase_requests')->where('organization_id', $org)->whereIn('organization_product_id', $ownerships)->pluck('id')->all();
        $overrides = DB::table('organization_entitlement_overrides')->where('organization_id', $org)->whereIn('subscription_period_id', $periods)->pluck('id')->all();
        $trials = DB::table('subscription_trials')->where('organization_id', $org)->whereIn('organization_product_id', $ownerships)->pluck('id')->all();
        $grants = DB::table('complimentary_grants')->where('organization_id', $org)->whereIn('subscription_period_id', $periods)->pluck('id')->all();
        $submissions = DB::table('payment_submissions')->where('organization_id', $org)->whereIn('purchase_request_id', $purchases)->get();
        $files = $submissions->pluck('evidence_path')->filter()->unique()->values()->all();
        $ids = array_values(array_unique([$website->id, ...$bots, ...$ownerships, ...$subscriptions, ...$periods, ...$usage, ...$reservations, ...$sources, ...$revisions, ...$completions, ...$keys, ...$purchases, ...$overrides, ...$trials, ...$grants, ...$submissions->pluck('id')->all()]));
        $events = $audits = [];
        $rows = [];
        $add = static function (string $table, string $column, array $values) use (&$rows): void {
            $rows[$table] = ['column' => $column, 'ids' => $values];
        };
        // Explicit child-first order; parents shared with other websites are never included.
        $add('notification_deliveries', 'outbox_event_id', $events);
        $add('outbox_event_recipients', 'outbox_event_id', $events);
        $add('outbox_events', 'id', $events);
        $add('audit_events', 'id', $audits);
        $inference = DB::table('pro_ac_ai_inference_runs')->where('organization_id', $org)->where(fn ($q) => $q->whereIn('chat_completion_id', $completions)->orWhereIn('knowledge_revision_id', $revisions))->pluck('id')->all();
        $add('pro_ac_ai_inference_runs', 'id', $inference);
        $add('pro_ac_chat_completions', 'id', $completions);
        $add('pro_ac_widget_sessions', 'chatbot_id', $bots);
        $add('pro_ac_website_syncs', 'chatbot_id', $bots);
        $add('pro_ac_knowledge_chunks', 'revision_id', $revisions);
        $add('pro_ac_knowledge_revisions', 'id', $revisions);
        $add('pro_ac_knowledge_sources', 'id', $sources);
        $add('api_key_scopes', 'api_key_id', $keys);
        $add('api_keys', 'id', $keys);
        $add('usage_reservations', 'id', $reservations);
        $add('usage_periods', 'id', $usage);
        $add('entitlement_events', 'organization_entitlement_override_id', $overrides);
        $add('organization_entitlement_overrides', 'id', $overrides);
        $add('promotion_redemptions', 'purchase_request_id', $purchases);
        $add('payment_verifications', 'purchase_request_id', $purchases);
        $add('payment_transactions', 'purchase_request_id', $purchases);
        $add('payment_submissions', 'purchase_request_id', $purchases);
        $add('purchase_requests', 'id', $purchases);
        $add('subscription_trials', 'id', $trials);
        $add('complimentary_grants', 'id', $grants);
        $add('period_entitlements', 'subscription_period_id', $periods);
        $add('subscription_periods', 'id', $periods);
        $add('subscriptions', 'id', $subscriptions);
        $add('organization_products', 'id', $ownerships);
        $add('pro_ac_chatbots', 'id', $bots);
        $add('websites', 'id', [$website->id]);
        foreach ($rows as $table => $scope) {
            if (! in_array($table, ['api_key_scopes', 'outbox_event_recipients', 'period_entitlements'], true)) {
                $ids = [...$ids, ...DB::table($table)->whereIn($scope['column'], $scope['ids'])->pluck('id')->all()];
            }
        }
        $ids = array_values(array_unique($ids));
        do {
            $before = count($ids);
            $events = $this->referenced('outbox_events', 'event_key', $org, $ids);
            $audits = $this->referenced('audit_events', 'metadata', $org, $ids, $website->origin);
            $deliveries = DB::table('notification_deliveries')->whereIn('outbox_event_id', $events)->pluck('id')->all();
            $ids = array_values(array_unique([...$ids, ...$events, ...$audits, ...$deliveries]));
        } while (count($ids) !== $before);
        $rows['notification_deliveries']['ids'] = $events;
        $rows['outbox_event_recipients']['ids'] = $events;
        $events = DB::table('outbox_events')->whereIn('id', $events)->where('type', 'not like', 'website.claim.%')->pluck('id')->all();
        $rows['notification_deliveries']['ids'] = $events;
        $rows['outbox_event_recipients']['ids'] = $events;
        $rows['outbox_events']['ids'] = $events;
        $rows['audit_events']['ids'] = DB::table('audit_events')->whereIn('id', $audits)->where('action', 'not like', 'website.claim.%')->pluck('id')->all();
        foreach (['jobs', 'failed_jobs'] as $table) {
            $queued = [];
            foreach (array_chunk($ids, 250) as $chunk) {
                $pattern = '(^|[^a-zA-Z0-9])('.implode('|', $chunk).')([^a-zA-Z0-9]|$)';
                $queued = [...$queued, ...DB::table($table)->where('payload', 'regexp', $pattern)->pluck('id')->all()];
            }
            $add($table, 'id', array_values(array_unique($queued)));
        }
        $vectors = [];
        foreach ($revisionRows as $revision) {
            $vectors[$revision->collection][] = $revision->chatbot_id;
        }
        foreach ($vectors as $collection => $scope) {
            $vectors[$collection] = array_values(array_unique($scope));
        }
        $available = CarbonImmutable::now();
        foreach ($revisionRows as $revision) {
            if ($revision->status === 'indexing' && $revision->lease_expires_at) {
                $available = $available->max(CarbonImmutable::parse($revision->lease_expires_at)->addSeconds(10));
            }
        }

        return ['rows' => $rows, 'vectors' => $vectors, 'files' => $files, 'available_at' => $available];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function referenced(string $table, string $column, string $organization, array $ids, ?string $origin = null): array
    {
        $found = [];
        foreach (array_chunk($ids, 250) as $chunk) {
            $pattern = '(^|[^a-zA-Z0-9])('.implode('|', $chunk).')([^a-zA-Z0-9]|$)';
            $query = DB::table($table)->where('organization_id', $organization)->where(function ($q) use ($column, $pattern, $chunk, $origin): void {
                $q->whereIn('subject_id', $chunk)->orWhere($column, 'regexp', $pattern);
                if ($origin) {
                    $q->orWhereRaw("JSON_SEARCH(metadata, 'one', ?) IS NOT NULL", [$origin]);
                    $q->orWhereRaw("JSON_SEARCH(metadata, 'one', ?) IS NOT NULL", [$origin.'/%']);
                }
            });
            $found = [...$found, ...$query->pluck('id')->all()];
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  array<string,array{column:string,ids:list<int|string>}>  $rows
     * @return array<string,int>
     */
    private function counts(array $rows): array
    {
        $counts = [];
        foreach ($rows as $table => $scope) {
            $count = DB::table($table)->whereIn($scope['column'], $scope['ids'])->count();
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }

        return $counts;
    }
}
