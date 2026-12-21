<?php

namespace App\Http\Controllers;

use App\Access\Catalog;
use App\Access\Presentation;
use App\AI\Crawling\WebsiteOwnership;
use App\AI\Rag\WebsiteReferences;
use App\Domain\Organizations\Ownership;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Websites\WebsiteClaims;
use App\Http\Requests\ManagementListRequest;
use App\Management\Resources;
use App\Models;
use App\Services\Access;
use App\Services\AccessManagement;
use App\Services\ProductWebsite;
use App\Support\MoneyAmount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ManagementController extends Controller
{
    /** @return array{string,?Models\Organization,array<string,mixed>} */
    public function context(Request $request): array
    {
        $key = (string) $request->route('resource');
        $definition = Resources::get($key);
        $org = $request->route('organization') ? OrganizationController::authorized($request, (string) $request->route('organization')) : null;
        $admin = (bool) $request->route('administration', false);
        if ($org) {
            abort_if($definition['tenant'] === null, 404);
            $allowed = $definition['tenant'] === [];
            foreach ($definition['tenant'] as $permission) {
                $allowed = $allowed || app(Access::class)->organization($request->user(), $org, $permission);
            }
            if ($key === 'ownership') {
                $allowed = app(Ownership::class)->owner($org, $request->user()) || $org->ownershipTransfers()->where('recipient_id', $request->user()->id)->where('state', 'pending')->where('expires_at', '>', now())->exists();
            }
            if ($key === 'support') {
                $allowed = app(Ownership::class)->owner($org, $request->user()) || app(Access::class)->platform($request->user(), 'platform.organizations.manage');
            }
            abort_unless($allowed, 403);
        } elseif ($key === 'organizations') {
            if ($admin) {
                abort_unless(app(Access::class)->platform($request->user(), 'platform.organizations.manage'), 403);
            }
            // Customer organization lists remain scoped in query().
        } elseif ($key === 'notifications' && ! $admin) {
            // A signed-in user may read only their own deliveries.
        } else {
            abort_unless($admin && $definition['platform'] !== null, 404);
            abort_unless(count(array_filter($definition['platform'], fn (string $p): bool => Gate::allows($p))) > 0, 403);
        }

        return [$key, $org, $definition];
    }

    public function base(Request $request, ?Models\Organization $org): string
    {
        return $org ? '/organizations/'.$org->id.'/manage' : ($request->route('administration') ? '/administration/manage' : '/manage');
    }

    /** @return Builder<Model> */
    public function query(Request $request, string $key, ?Models\Organization $org): Builder
    {
        /** @var class-string<Model> $model */
        $model = Resources::get($key)['model'];
        $query = $model::query();
        if ($key === 'organizations') {
            if (! app(Access::class)->platform($request->user(), 'platform.organizations.manage')) {
                $query->whereIn('id', $request->user()->organizations()->select('organizations.id'));
            }
        } elseif ($key === 'users' && $org) {
            $query->whereIn('id', $org->memberships()->select('user_id'));
        } elseif ($key === 'roles' && $org) {
            $query = Models\OrganizationRole::where('organization_id', $org->id);
        } elseif ($key === 'invitations') {
            $query->where('organization_id', $org?->id);
        } elseif ($key === 'notifications') {
            if (! $request->route('administration')) {
                $query->where('user_id', $request->user()->id);
            }
            if ($org) {
                $query->whereHas('event', fn ($q) => $q->where('organization_id', $org->id));
            }
        } elseif ($org) {
            $query->where('organization_id', $org->id);
        }
        if ($org && in_array($key, ['websites', 'chatbots', 'knowledge', 'conversations', 'keys', 'usage'], true)) {
            $site = app(ProductWebsite::class)->selected($org);
            if (! $site && $org->websites()->count() > 1) {
                $query->whereRaw('1 = 0');
            } elseif ($site) {
                match ($key) {
                    'websites' => $query->whereKey($site->id),
                    'chatbots', 'keys' => $query->where('website_id', $site->id),
                    'knowledge', 'conversations' => $query->whereIn('chatbot_id', $org->chatbots()->where('website_id', $site->id)->select('id')),
                    'usage' => $query->whereIn('subscription_id', $org->subscriptions()->whereHas('ownership', fn ($q) => $q->where('website_id', $site->id))->select('id')),
                };
            }
        }
        if ($key === 'approvals') {
            $query->whereIn('state', ['pending_verification', 'under_review']);
        }
        if ($key === 'grants') {
            $query->where('access_kind', 'complimentary');
        }
        if ($key === 'conversations') {
            $query->where('history_enabled', true)->where('status', 'completed');
            $site = $org ? app(ProductWebsite::class)->selected($org) : null;
            $contract = $org?->subscriptions()->when($site, fn ($q) => $q->whereHas('ownership', fn ($o) => $o->where('website_id', $site->id)))->whereNotNull('current_period_id')->latest('period_start')->first();
            abort_unless($contract && ($contract->limits['conversation_history'] ?? false), 403);
        }
        if ($key === 'ownership' && ! app(Ownership::class)->owner($org, $request->user())) {
            $query->where('recipient_id', $request->user()->id);
        }
        $relations = match ($key) {
            'chatbots' => ['website'], 'users' => ['platformRole'], 'roles' => ['permissions'],
            'registration', 'purchases', 'approvals', 'usage' => ['organization'],
            'subscriptions', 'grants' => ['organization', 'plan'],
            'overrides' => ['organization', 'feature', 'events.actor'],
            'notifications' => ['event', 'user'], 'audit' => ['actor'],
            'ownership' => ['initiator', 'recipient'], 'support' => ['requester', 'permissions'],
            default => [],
        };

        return $query->with($relations);
    }

    public function index(ManagementListRequest $request): Response
    {
        [$key, $org, $definition] = $this->context($request);
        $filters = $request->validated();
        if ($org && ($site = app(ProductWebsite::class)->selected($org))) {
            $filters['product_website'] = $site->id;
        }
        $query = $this->query($request, $key, $org);
        $this->filter($query, $key, $org, $filters, $definition['search']);
        $columns = [];
        $sorts = [];
        foreach ($definition['columns'] as $column => $label) {
            $sortable = in_array($column, ['id', 'name', 'email', 'title', 'code', 'rank', 'created_at', 'updated_at', 'starts_at', 'ends_at', 'expires_at', 'period_end'], true);
            $columns[] = ['key' => $column, 'label' => $label, 'sortable' => $sortable];
            if ($sortable) {
                $sorts[] = $column;
            }
        }
        $sort = $filters['sort'] ?? (in_array('name', $sorts, true) ? 'name' : (in_array('created_at', $sorts, true) ? 'created_at' : $sorts[0] ?? 'id'));
        abort_unless(in_array($sort, [...$sorts, 'id'], true), 422, 'This column cannot be sorted.');
        $direction = $filters['direction'] ?? ($sort === 'created_at' ? 'desc' : 'asc');
        $query->orderBy($query->getModel()->qualifyColumn($sort), $direction);
        if ($sort !== 'id') {
            $query->orderBy($query->getModel()->qualifyColumn('id'));
        }
        $base = $this->base($request, $org).'/'.$key;
        $rows = $query->paginate((int) ($filters['per_page'] ?? 25))->withQueryString()->through(fn ($row) => $this->row($request, $key, $org, $row, $base));
        $extra = [];
        if ($key === 'users') {
            $roles = $org ? $org->roles()->orderBy('rank')->get() : Models\PlatformRole::orderBy('rank')->get();
            $extra[] = ['key' => 'role', 'label' => 'Role', 'options' => $roles->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name])];
        }
        if (! $org && $request->route('administration') && in_array($key, ['purchases', 'approvals', 'subscriptions', 'usage', 'overrides'], true)) {
            $extra[] = ['key' => 'organization_id', 'label' => 'Organization', 'options' => Models\Organization::orderBy('name')->get(['id', 'name'])->map(fn ($o) => ['value' => $o->id, 'label' => $o->name])];
        }
        if (in_array($key, ['knowledge', 'conversations'], true)) {
            $extra[] = ['key' => 'chatbot_id', 'label' => 'AI Assistant', 'options' => $org->chatbots()->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['value' => $b->id, 'label' => $b->name])];
        }
        if ($key === 'knowledge') {
            $extra[] = ['key' => 'kind', 'label' => 'Type', 'options' => collect(['text', 'faq', 'pdf', 'website'])->map(fn ($v) => ['value' => $v, 'label' => ucfirst($v)])];
        }
        if ($key === 'audit') {
            $extra[] = ['key' => 'event', 'label' => 'Event contains'];
            $extra[] = ['key' => 'actor_id', 'label' => 'Actor ID'];
        }
        if ($key === 'notifications') {
            $extra[] = ['key' => 'read', 'label' => 'Read status', 'options' => [['value' => 'read', 'label' => 'Read'], ['value' => 'unread', 'label' => 'Unread']]];
        }

        $tools = $key === 'knowledge' && $org && app(Access::class)->organization($request->user(), $org, 'knowledge.upload') ? [['label' => 'Upload PDF', 'href' => $base.'/upload']] : [];
        if (! $org && in_array($key, ['purchases', 'approvals'], true)) {
            $tools[] = ['label' => $key === 'approvals' ? 'All purchases' : 'Awaiting approval', 'href' => $this->base($request, $org).'/'.($key === 'approvals' ? 'purchases' : 'approvals')];
        }

        return Inertia::render('management/Index', ['title' => $definition['title'], 'resource' => $key, 'organization' => $org?->only('id', 'name'), 'base' => $base, 'columns' => $columns, 'rows' => $rows, 'filters' => [...$filters, 'sort' => $sort, 'direction' => $direction, 'per_page' => (int) ($filters['per_page'] ?? 25)], 'states' => $definition['states'], 'extraFilters' => $extra, 'tools' => $tools, 'note' => $key === 'approvals' ? 'Submitted payments awaiting review. Completed reviews remain available in Purchases.' : '', 'createUrl' => $this->canCreate($request, $key, $org) ? $base.'/create' : null]);
    }

    /** @param Builder<Model> $query
     * @param array<string,mixed> $filters
     * @param list<string> $search */
    private function filter(Builder $query, string $key, ?Models\Organization $org, array $filters, array $search): void
    {
        $key = $key === 'approvals' ? 'purchases' : $key;
        if (! empty($filters['search']) && $search !== []) {
            $query->where(function ($q) use ($search, $filters): void {
                foreach ($search as $field) {
                    if (str_contains($field, '.')) {
                        [$relation, $column] = explode('.', $field, 2);
                        $q->orWhereHas($relation, fn ($r) => $r->where($column, 'like', '%'.$filters['search'].'%'));
                    } else {
                        $q->orWhere($q->getModel()->qualifyColumn($field), 'like', '%'.$filters['search'].'%');
                    }
                }
            });
        }
        if (! empty($filters['organization_id']) && ! $org && in_array($key, ['purchases', 'approvals', 'subscriptions', 'usage', 'overrides'], true)) {
            $query->where('organization_id', $filters['organization_id']);
        }
        if (! empty($filters['chatbot_id']) && in_array($key, ['knowledge', 'conversations'], true)) {
            $query->where('chatbot_id', $filters['chatbot_id']);
        }
        if (! empty($filters['kind']) && $key === 'knowledge') {
            $query->where('kind', $filters['kind']);
        }
        if (! empty($filters['role']) && $key === 'users') {
            $org ? $query->whereIn('id', $org->memberships()->where('role_id', $filters['role'])->select('user_id')) : $query->where('platform_role_id', $filters['role']);
        }
        if ($key === 'audit') {
            $query->when(! empty($filters['event']), fn ($q) => $q->where('action', 'like', '%'.$filters['event'].'%'))->when(! empty($filters['actor_id']), fn ($q) => $q->where('actor_id', $filters['actor_id']));
        }
        if ($key === 'notifications' && ! empty($filters['read'])) {
            $filters['read'] === 'read' ? $query->whereNotNull('read_at') : $query->whereNull('read_at');
        }
        $date = $key === 'usage' ? 'starts_at' : 'created_at';
        foreach (['from' => '>=', 'to' => '<='] as $filter => $operator) {
            if (! empty($filters[$filter])) {
                $query->whereDate($query->getModel()->qualifyColumn($date), $operator, $filters[$filter]);
            }
        }
        $state = $filters['state'] ?? null;
        if (! $state) {
            return;
        }
        switch ($key) {
            case 'organizations': case 'plans': case 'trials':
                $query->where('is_active', $state === 'active');
                break;
            case 'users':
                $active = fn ($q) => $q->where('is_active', true)->when($org, fn ($q) => $q->whereIn('id', $org->memberships()->where('is_active', true)->select('user_id')));
                if ($state === 'suspended') {
                    $query->where(fn ($q) => $q->where('is_active', false)->when($org, fn ($q) => $q->orWhereIn('id', $org->memberships()->where('is_active', false)->select('user_id'))));
                } else {
                    $active($query);
                    $state === 'unverified' ? $query->whereNull('email_verified_at') : $query->whereNotNull('email_verified_at');
                }
                break;
            case 'roles':
                $state === 'archived' ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
                break;
            case 'invitations':
                if ($state === 'accepted') {
                    $query->whereNotNull('accepted_at');
                } elseif ($state === 'revoked') {
                    $query->whereNull('accepted_at')->whereNotNull('revoked_at');
                } else {
                    $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', $state === 'expired' ? '<=' : '>', now());
                }
                break;
            case 'websites':
                if ($state === 'unverified') {
                    $query->whereNull('verified_at');
                } else {
                    if ($state === 'verified') {
                        $query->whereIn('websites.id', Models\Website::currentlyClaimed()->select('websites.id'));
                    } else {
                        $query->whereNotNull('verified_at')->whereNotIn('websites.id', Models\Website::currentlyClaimed()->select('websites.id'));
                    }
                }
                break;
            case 'overrides': case 'keys': case 'support':
                $end = $key === 'overrides' ? 'ends_at' : 'expires_at';
                if ($state === 'revoked') {
                    $query->whereNotNull('revoked_at');
                } else {
                    $query->whereNull('revoked_at')->where($end, $state === 'expired' ? '<=' : '>', now());
                    if ($key === 'support' && $state !== 'expired') {
                        $state === 'approved' ? $query->whereNotNull('approved_at') : $query->whereNull('approved_at');
                    }
                }
                break;
            case 'promotions':
                $query->where('ends_at', $state === 'expired' ? '<=' : '>', now());
                if ($state !== 'expired') {
                    $query->where('is_active', $state === 'active');
                }
                break;
            case 'knowledge': $query->where('enabled', $state === 'enabled');
                break;
            case 'grants': case 'subscriptions':
                if ($state === 'expired') {
                    $query->where(fn ($q) => $q->where('status', 'expired')->orWhere(fn ($q) => $q->where('status', 'active')->where('period_end', '<=', now())));
                } else {
                    $query->where('status', $state);
                    if ($state === 'active') {
                        $query->where('period_end', '>', now());
                    }
                }
                break;
            case 'chatbots': $query->where('status', $state);
                break;
            default: $query->where('state', $state);
        }
    }

    public function canCreate(Request $request, string $key, ?Models\Organization $org): bool
    {
        $key = $key === 'approvals' ? 'purchases' : $key;
        $permission = match ($key) {
            'organizations' => '', 'registration' => 'platform.organizations.manage',
            'grants' => 'platform.complimentary.grant',
            'roles' => $org ? 'roles.create' : 'platform.roles.manage',
            'invitations' => $org ? 'members.invite' : 'platform.users.invite',
            'overrides' => 'platform.entitlements.manage', 'promotions' => 'platform.promotions.manage',
            'websites' => 'websites.create', 'chatbots' => 'chatbots.create', 'knowledge' => 'knowledge.create', 'keys' => 'keys.create',
            'support' => 'platform.organizations.manage', default => null,
        };
        if ($key === 'ownership') {
            return $org && app(Ownership::class)->owner($org, $request->user());
        }
        if ($permission === '') {
            return true;
        }
        if ($permission === null) {
            return false;
        }

        return str_starts_with($permission, 'platform.') ? Gate::allows($permission) : ($org && app(Access::class)->organization($request->user(), $org, $permission));
    }

    public function canEdit(Request $request, string $key, ?Models\Organization $org, Model $record): bool
    {
        $key = $key === 'approvals' ? 'purchases' : $key;
        if ($key === 'users' && (! $this->manageableAccount($request, $org, $record) || ! $record->getAttribute('is_active') || ! $record->getAttribute('email_verified_at'))) {
            return false;
        }
        if ($key === 'purchases' && ! in_array($record->getAttribute('state'), $org ? ['pending_payment', 'information_required'] : ['pending_verification', 'under_review'], true)) {
            return false;
        }
        if ($key === 'roles') {
            assert($record instanceof Models\PlatformRole || $record instanceof Models\OrganizationRole);

            return ! $record->getAttribute('is_system') && ! $record->getAttribute('archived_at') && ($org ? app(Access::class)->organization($request->user(), $org, 'roles.update') : Gate::allows('platform.roles.manage')) && app(AccessManagement::class)->manageable($request->user(), $org, $record);
        }
        $permission = match ($key) {
            'users' => $org ? 'members.assign' : 'platform.roles.assign',
            'plans' => 'platform.plans.manage', 'trials' => 'platform.trials.manage',
            'purchases' => $org ? 'subscriptions.manage' : 'platform.payments.verify',
            'chatbots' => 'chatbots.update', 'knowledge' => in_array($record->getAttribute('kind'), ['text', 'faq'], true) ? 'knowledge.update' : null,
            default => null,
        };
        if ($permission === null) {
            return false;
        }

        return str_starts_with($permission, 'platform.') ? Gate::allows($permission) : ($org && app(Access::class)->organization($request->user(), $org, $permission));
    }

    /** @return array<string,mixed> */
    public function row(Request $request, string $key, ?Models\Organization $org, Model $record, string $base): array
    {
        $key = $key === 'approvals' ? 'purchases' : $key;
        $values = $record->only(array_keys(Resources::get($key)['columns']));
        $values['id'] = (string) $record->getKey();
        if ($record instanceof Models\PurchaseRequest) {
            $values['intent'] = ($record->billing_snapshot['monthly_upgrade'] ?? false) ? 'Plan upgrade' : ucfirst($record->intent);
        }
        if ($record instanceof Models\Chatbot) {
            $values['name'] = $record->displayName();
        }
        $values['state'] = match ($key) {
            'organizations', 'plans', 'trials' => $record->getAttribute('is_active') ? 'active' : 'inactive',
            'roles' => $record->getAttribute('archived_at') ? 'archived' : 'active',
            'users' => ! $record->getAttribute('is_active') || ($org && ! $org->memberships()->where('user_id', $record->getAttribute('id'))->value('is_active')) ? 'suspended' : ($record->getAttribute('email_verified_at') !== null ? 'active' : 'unverified'),
            'invitations' => $record->getAttribute('accepted_at') ? 'accepted' : ($record->getAttribute('revoked_at') ? 'revoked' : ($record->getAttribute('expires_at')->isFuture() ? 'pending' : 'expired')),
            'websites' => $record instanceof Models\Website && app(WebsiteClaims::class)->current($record) ? 'verified' : ($record->getAttribute('verified_at') ? 'expired' : 'unverified'),
            'overrides', 'keys', 'support' => $record->getAttribute('revoked_at') ? 'revoked' : (($record->getAttribute($key === 'overrides' ? 'ends_at' : 'expires_at')?->isFuture()) ? ($key === 'support' ? ($record->getAttribute('approved_at') ? 'approved' : 'pending') : 'active') : 'expired'),
            'promotions' => ! $record->getAttribute('ends_at')->isFuture() ? 'expired' : ($record->getAttribute('is_active') ? 'active' : 'inactive'),
            'knowledge' => $record->getAttribute('enabled') ? 'enabled' : 'disabled',
            'subscriptions', 'grants' => $record->getAttribute('status') === 'active' && $record->getAttribute('period_end') && ! $record->getAttribute('period_end')->isFuture() ? 'expired' : $record->getAttribute('status'),
            'chatbots', 'conversations' => $record->getAttribute('status'),
            default => $record->getAttribute('state'),
        };
        foreach (['organization', 'actor', 'initiator', 'recipient', 'requester', 'plan'] as $relation) {
            if ($record->relationLoaded($relation)) {
                $values[$relation] = $record->getAttribute($relation)->name ?? 'System';
            }
        }
        if ($key === 'users') {
            $values['role'] = $org ? $org->memberships()->where('user_id', $record->getAttribute('id'))->first()?->role?->name : $record->getAttribute('platformRole')?->name;
        }
        if ($key === 'registration') {
            $values['contact_email'] = $record->getAttribute('organization')?->contact_email;
        }
        if ($key === 'overrides') {
            $values['feature'] = $record->getAttribute('feature')->code;
        }
        if ($key === 'notifications') {
            $values['event'] = $record->getAttribute('event')->type;
            $values['recipient'] = $request->route('administration') ? $record->getAttribute('user')->email : 'You';
            $values['read'] = $record->getAttribute('read_at') ? 'Read' : 'Unread';
        }
        if ($key === 'plans') {
            assert($record instanceof Models\Plan);
            $version = $record->versions()->latest('version')->first();
            $limits = $version ? app(ProductCatalog::class)->values($version) : [];
            $values['price'] = $version?->price_minor === null ? 'Not configured' : $version->currency.' '.number_format($version->price_minor / 100, 2);
            $values['responses'] = $limits['monthly_responses'] ?? 0;
            $values['pages'] = $limits['indexed_pages'] ?? 0;
        }
        if ($key === 'purchases') {
            $values['amount'] = $record->getAttribute('currency').' '.number_format($record->getAttribute('total_minor') / 100, 2);
        }
        if ($key === 'promotions') {
            assert($record instanceof Models\PromotionCampaign);
            $values['discount'] = $record->getAttribute('type') === 'percentage' ? $record->getAttribute('value').'%' : $record->getAttribute('currency').' '.MoneyAmount::decimal($record->getAttribute('value'));
            $values['redemptions'] = $record->redemptions()->whereNull('released_at')->count().'/'.$record->getAttribute('max_redemptions');
        }
        $actions = [['label' => 'View', 'href' => $base.'/'.$record->getKey()]];
        if ($this->canEdit($request, $key, $org, $record)) {
            $actions[] = ['label' => $key === 'purchases' ? ($org ? 'Submit payment' : 'Review payment') : 'Edit', 'href' => $base.'/'.$record->getKey().'/edit'];
        }
        if ($key === 'organizations') {
            $actions[0]['href'] = '/organizations/'.$record->getAttribute('id').'/overview';
            if ($record instanceof Models\Organization && app(Access::class)->organization($request->user(), $record, 'organization.update')) {
                $actions[] = ['label' => 'Edit', 'href' => '/organizations/'.$record->getKey().'/settings'];
            }
        }
        if ($key === 'chatbots') {
            $actions[] = ['label' => 'Open studio', 'href' => '/organizations/'.$org->id.'/chatbots/'.$record->getKey()];
            if (app(Access::class)->organization($request->user(), $org, 'knowledge.view')) {
                $actions[] = ['label' => 'Knowledge', 'href' => $this->base($request, $org).'/knowledge?chatbot_id='.$record->getAttribute('id')];
            }
        }
        if ($key === 'roles') {
            $actions[] = ['label' => 'Manage permissions', 'href' => $this->base($request, $org).'/access?role_id='.$record->getKey()];
        }
        $values['actions'] = array_map($this->presentAction(...), [...$actions, ...$this->recordActions($request, $key, $org, $record, $base)]);

        return $values;
    }

    public function show(Request $request): Response
    {
        [$key, $org] = $this->context($request);
        $record = $this->query($request, $key, $org)->findOrFail((string) $request->route('record'));
        $base = $this->base($request, $org).'/'.$key;
        $row = $this->row($request, $key, $org, $record, $base);
        $details = [];
        foreach (Resources::get($key)['columns'] as $column => $label) {
            $details[] = ['label' => $label, 'value' => $row[$column] ?? null];
        }
        foreach (match ($key) {
            'knowledge' => ['body'], 'conversations' => ['response'], 'support' => ['reason'], 'purchases', 'approvals' => ['review_reason'], 'audit' => ['subject_id', 'metadata'], 'overrides' => ['reason'], 'chatbots' => ['welcome_message', 'brand_color'], default => []
        } as $field) {
            if ($key === 'conversations' && $field === 'response') {
                $details[] = ['label' => 'Answer', 'value' => data_get($record->getAttribute('response'), 'choices.0.message.content', 'No answer recorded.')];
                assert($record instanceof Models\ChatCompletion);
                $history = app(WebsiteReferences::class)->history($org ?? Models\Organization::findOrFail($record->organization_id), $record->chatbot_id, $record->response ?? [], $record->evidence ?? []);
                $details[] = ['label' => 'Sources', 'value' => data_get($history, 'itechorbit.sources', [])];
            } else {
                $labels = ['subject_id' => 'Subject reference', 'review_reason' => 'Review notes', 'body' => 'Content', 'metadata' => 'Event details', 'welcome_message' => 'Welcome message', 'brand_color' => 'Brand color'];
                $details[] = ['label' => $labels[$field] ?? ucfirst(str_replace('_', ' ', $field)), 'value' => $record->getAttribute($field)];
            }
        }
        if ($key === 'roles') {
            $details[] = ['label' => 'Description', 'value' => $record->getAttribute('description')];
            $labels = Presentation::labels($org ? Catalog::organization() : Catalog::platform());
            $details[] = ['label' => 'Permissions', 'value' => $record->getAttribute('permissions')->pluck('code')->map(fn ($code) => $labels[$code] ?? $code)];
        }
        if ($key === 'overrides') {
            $details[] = ['label' => 'Activity', 'value' => $record->getAttribute('events')->map(fn ($e) => ['action' => $e->action, 'reason' => $e->reason, 'actor' => $e->actor?->name, 'date' => $e->created_at])];
        }

        if ($key === 'websites' && $record instanceof Models\Website && app(Access::class)->organization($request->user(), $org, 'websites.verify')) {
            $proof = app(WebsiteOwnership::class)->instructions($record);
            $details[] = ['label' => 'Homepage HTML meta tag', 'value' => $proof['meta_tag'] ?? 'Open Verify website to generate instructions.'];
            $details[] = ['label' => 'Root verification file URL', 'value' => $proof['file_url'] ?? 'Generate verification instructions first.'];
            $details[] = ['label' => 'Root verification file contents', 'value' => $proof['file_content'] ?? 'Generate verification instructions first.'];
        }
        $attachments = [];
        if (in_array($key, ['purchases', 'approvals'], true)) {
            assert($record instanceof Models\PurchaseRequest);
            if ($record->billing_snapshot['monthly_upgrade'] ?? false) {
                $snapshot = $record->billing_snapshot;
                $details[] = ['label' => 'Plan upgrade', 'value' => ['Current plan' => $snapshot['source_plan'], 'Requested plan' => $snapshot['plan_name'], 'Additional responses this cycle' => $snapshot['additional_responses'], 'Renewal date' => $snapshot['coverage_end'], 'Quote expires' => $snapshot['expires_at']]];
            }
            foreach ($record->submissions()->latest()->get() as $submission) {
                $details[] = ['label' => 'Payment submission', 'value' => ['method' => $submission->method, 'reference' => $submission->reference, 'created_at' => $submission->created_at]];
                if (! $org && Gate::allows('platform.payments.verify') && $submission->evidence_path) {
                    $attachments[] = ['label' => 'View payment evidence', 'href' => '/administration/commerce/purchases/'.$record->getKey().'/evidence/'.$submission->id];
                }
            }
        }
        if ($key === 'chatbots') {
            $details[] = ['label' => 'Widget embed', 'value' => '<script src="'.config('app.url').'/widget/v1/assistant.js?v=20261222" data-assistant-id="'.$record->getAttribute('public_id').'" defer></script>'];
        }

        return Inertia::render('management/Show', ['attachments' => $attachments, 'title' => Resources::get($key)['title'].' · details', 'organization' => $org?->only('id', 'name'), 'base' => $base, 'details' => $details, 'actions' => array_values(array_filter($row['actions'], fn ($action) => in_array($action['label'], ['View', 'Edit', 'Submit payment', 'Review payment', 'Knowledge', 'Manage permissions', 'Open studio'], true))), 'recordActions' => $this->recordActions($request, $key, $org, $record, $base)]);
    }

    /** @return list<array<string,mixed>> */
    private function recordActions(Request $request, string $key, ?Models\Organization $org, Model $record, string $base): array
    {
        $key = $key === 'approvals' ? 'purchases' : $key;
        $access = app(Access::class);
        $orgBase = $org ? '/organizations/'.$org->id : '';
        $actions = [];
        if ($key === 'notifications' && $record->getAttribute('user_id') === $request->user()->id && ! $record->getAttribute('read_at')) {
            $actions[] = ['label' => 'Mark read', 'method' => 'post', 'url' => '/notifications/'.$record->getAttribute('id').'/read', 'data' => []];
        }
        if ($key === 'notifications' && Gate::allows('platform.notifications.manage') && $record->getAttribute('state') === 'failed' && ! $record->getAttribute('sent_at')) {
            $actions[] = ['label' => 'Retry delivery', 'method' => 'post', 'url' => '/administration/notifications/'.$record->getAttribute('id').'/retry', 'data' => []];
        }
        if ($key === 'keys' && $access->organization($request->user(), $org, 'keys.revoke') && ! $record->getAttribute('revoked_at')) {
            $actions[] = ['label' => 'Revoke key', 'method' => 'post', 'url' => $orgBase.'/api-keys/'.$record->getAttribute('id').'/revoke', 'data' => []];
        }
        if ($key === 'knowledge') {
            if ($access->organization($request->user(), $org, 'knowledge.sync')) {
                $actions[] = ['label' => 'Synchronize', 'method' => 'post', 'url' => $orgBase.'/chatbots/'.$record->getAttribute('chatbot_id').'/knowledge/'.$record->getAttribute('id').'/sync', 'data' => []];
            }
            if ($access->organization($request->user(), $org, 'knowledge.update')) {
                $actions[] = ['label' => $record->getAttribute('enabled') ? 'Disable source' : 'Enable source', 'method' => 'patch', 'url' => $orgBase.'/chatbots/'.$record->getAttribute('chatbot_id').'/knowledge/'.$record->getAttribute('id').'/enabled', 'data' => ['enabled' => ! $record->getAttribute('enabled')]];
            }
        }
        if ($key === 'users' && $this->manageableAccount($request, $org, $record)) {
            $permission = $org ? 'members.suspend' : 'platform.users.suspend';
            if ($org ? $access->organization($request->user(), $org, $permission) : Gate::allows($permission)) {
                $active = $org ? (bool) $org->memberships()->where('user_id', $record->getKey())->value('is_active') : (bool) $record->getAttribute('is_active');
                $actions[] = ['label' => $active ? 'Suspend account' : 'Reactivate account', 'method' => 'patch', 'url' => ($org ? $orgBase.'/access' : '/administration/access').'/accounts/'.$record->getAttribute('id').'/status', 'data' => ['active' => ! $active]];
            }
        }
        if ($key === 'roles' && ! $record->getAttribute('archived_at') && $this->canEdit($request, $key, $org, $record)) {
            $actions[] = ['label' => 'Archive role', 'method' => 'post', 'url' => ($org ? $orgBase.'/access' : '/administration/access').'/roles/'.$record->getAttribute('id').'/archive', 'data' => []];
        }
        if ($key === 'invitations' && ! $record->getAttribute('accepted_at')) {
            foreach ([false => 'Revoke invitation', true => 'Resend invitation'] as $resend => $label) {
                $actions[] = ['label' => $label, 'method' => 'post', 'url' => ($org ? $orgBase.'/access' : '/administration/access').'/invitations/'.$record->getAttribute('id'), 'data' => ['resend' => (bool) $resend]];
            }
        }
        if ($key === 'ownership' && $record->getAttribute('state') === 'pending' && $record->getAttribute('expires_at')->isFuture()) {
            if ($record->getAttribute('recipient_id') === $request->user()->id) {
                $actions[] = ['label' => 'Accept ownership', 'method' => 'post', 'url' => $orgBase.'/ownership/'.$record->getAttribute('id'), 'data' => ['accept' => true]];
            }
            if (app(Ownership::class)->owner($org, $request->user())) {
                $actions[] = ['label' => 'Cancel transfer', 'method' => 'post', 'url' => $orgBase.'/ownership/'.$record->getAttribute('id'), 'data' => ['accept' => false]];
            }
        }
        if ($key === 'support' && app(Ownership::class)->owner($org, $request->user()) && $record->getAttribute('requested_by') !== $request->user()->id && ! $record->getAttribute('revoked_at') && $record->getAttribute('expires_at')->isFuture()) {
            foreach ([true => 'Approve support', false => 'Revoke support'] as $approve => $label) {
                $actions[] = ['label' => $label, 'method' => 'patch', 'url' => $orgBase.'/support-access/'.$record->getAttribute('id'), 'data' => ['approve' => (bool) $approve]];
            }
        }
        if ($key === 'promotions') {
            assert($record instanceof Models\PromotionCampaign);
            $actions[] = ['label' => $record->getAttribute('is_active') ? 'Disable campaign' : 'Enable campaign', 'method' => 'patch', 'url' => '/administration/promotions/'.$record->getAttribute('id'), 'data' => ['active' => ! $record->getAttribute('is_active')]];
        }
        if ($key === 'websites' && $access->organization($request->user(), $org, 'websites.update')) {
            $actions[] = ['label' => 'Edit website', 'href' => $orgBase.'/websites/'.$record->getKey().'/settings'];
        }
        if ($key === 'websites' && $access->organization($request->user(), $org, 'websites.verify')) {
            $actions[] = ['label' => 'Verify website', 'href' => $orgBase.'/websites/'.$record->getKey().'/verification'];
        }
        if ($key === 'websites' && $access->organization($request->user(), $org, 'websites.delete')) {
            $actions[] = ['label' => 'Delete website', 'href' => $orgBase.'/websites/'.$record->getKey().'/delete', 'confirmation' => false];
        }
        if ($key === 'chatbots') {
            if ($access->organization($request->user(), $org, 'chatbots.publish')) {
                $actions[] = ['label' => $record->getAttribute('status') === 'published' ? 'Unpublish AI Assistant' : 'Publish AI Assistant', 'method' => 'patch', 'url' => $orgBase.'/chatbots/'.$record->getKey().'/publishing', 'data' => ['published' => $record->getAttribute('status') !== 'published', 'support_url' => $record->getAttribute('support_url')]];
            }
            if (config('ai.crawling_enabled') && $access->organization($request->user(), $org, 'knowledge.sync')) {
                $actions[] = ['label' => 'Synchronize website', 'method' => 'post', 'url' => $orgBase.'/chatbots/'.$record->getKey().'/crawl', 'data' => []];
            }
        }
        if ($key === 'purchases' && $org && in_array($record->getAttribute('state'), ['pending_payment', 'information_required'], true) && $access->organization($request->user(), $org, 'subscriptions.manage')) {
            $actions[] = ['label' => 'Cancel purchase', 'method' => 'post', 'url' => $orgBase.'/billing/purchases/'.$record->getKey().'/cancel', 'data' => []];
        }

        if ($key === 'overrides' && ! $record->getAttribute('revoked_at') && $record->getAttribute('ends_at')->isFuture()) {
            $actions[] = ['label' => 'Revoke override', 'href' => $base.'/'.$record->getAttribute('id').'/revoke'];
        }
        if ($key === 'subscriptions' && Gate::allows('platform.subscriptions.suspend')) {
            $actions[] = ['label' => 'Change subscription access', 'href' => $base.'/'.$record->getAttribute('id').'/edit'];
        }

        return array_map($this->presentAction(...), $actions);
    }

    private function manageableAccount(Request $request, ?Models\Organization $org, Model $record): bool
    {
        assert($record instanceof Models\User);
        if ($record->id === $request->user()->id) {
            return false;
        }
        if (! $org) {
            return app(Access::class)->lowerPlatform($request->user(), null, $record);
        }
        $role = $org->memberships()->where('user_id', $record->id)->first()?->role;

        return $role && app(AccessManagement::class)->manageable($request->user(), $org, $role);
    }

    /** @param array<string,mixed> $action
     * @return array<string,mixed> */
    private function presentAction(array $action): array
    {
        $destructive = in_array($action['label'], ['Delete website', 'Revoke key', 'Archive role', 'Revoke invitation', 'Suspend account', 'Cancel transfer', 'Revoke support', 'Disable campaign', 'Disable source', 'Unpublish AI Assistant', 'Cancel purchase', 'Revoke override'], true);
        $icon = match ($action['label']) {
            'Delete website' => 'trash', 'View' => 'eye', 'Edit website' => 'pencil', 'Edit', 'Submit payment', 'Review payment', 'Manage access', 'Change subscription access' => 'pencil',
            'Archive role' => 'archive', 'Revoke key', 'Revoke invitation', 'Revoke support', 'Revoke override' => 'ban',
            'Suspend account', 'Disable source', 'Disable campaign' => 'pause',
            'Cancel transfer', 'Cancel purchase', 'Unpublish AI Assistant' => 'circle-x',
            'Reactivate account', 'Enable source', 'Enable campaign' => 'play',
            'Manage permissions' => 'shield', 'Knowledge' => 'book', 'Synchronize', 'Synchronize website', 'Resend invitation', 'Retry delivery' => 'refresh',
            'Mark read' => 'mail', 'Accept ownership', 'Approve support', 'Check ownership' => 'check',
            'Verify website', 'Generate ownership challenge' => 'shield', 'Publish AI Assistant' => 'upload',
            default => 'settings',
        };

        return [...$action, 'icon' => $icon, 'destructive' => $destructive, 'confirmation' => $action['confirmation'] ?? (isset($action['url']) || $destructive)];
    }
}
