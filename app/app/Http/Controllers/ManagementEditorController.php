<?php

namespace App\Http\Controllers;

use App\Domain\Plans\ProductCatalog;
use App\Models;
use App\Services\Access;
use App\Services\AccessManagement;
use App\Services\ProductWebsite;
use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ManagementEditorController extends Controller
{
    public function __invoke(Request $request, ManagementController $lists): Response
    {
        [$key, $org, $definition] = $lists->context($request);
        $record = $request->route('record') ? $lists->query($request, $key, $org)->findOrFail((string) $request->route('record')) : null;
        $upload = $request->route('operation') === 'upload';
        $revoke = $request->route('operation') === 'revoke';
        abort_unless($upload ? $key === 'knowledge' && $org && app(Access::class)->organization($request->user(), $org, 'knowledge.upload') : ($revoke ? $key === 'overrides' && Gate::allows('platform.entitlements.manage') : ($record ? ($key === 'subscriptions' ? Gate::allows('platform.subscriptions.suspend') : $lists->canEdit($request, $key, $org, $record)) : $lists->canCreate($request, $key, $org))), 403);
        $base = $lists->base($request, $org).'/'.$key;
        $back = $request->query('return_to', $base);
        if (! is_string($back) || ! str_starts_with($back, '/') || str_starts_with($back, '//') || str_contains($back, '\\') || parse_url($back, PHP_URL_PATH) !== $base || preg_match('/[\r\n]/', $back)) {
            $back = $base;
        }
        $key = $key === 'approvals' ? 'purchases' : $key;
        $orgBase = $org ? '/organizations/'.$org->id : '';
        $selectedWebsite = $org ? app(ProductWebsite::class)->selected($org) : null;
        $selectedWebsiteId = $selectedWebsite?->id;
        $accessBase = $org ? $orgBase.'/access' : '/administration/access';
        $fields = [];
        $values = [];
        $method = $record ? 'patch' : 'post';
        $json = false;
        $url = '';
        $help = '';
        $title = ($revoke ? 'Revoke' : ($record ? 'Edit' : 'Create')).' · '.$definition['title'];
        $context = [];
        $backLabel = null;
        $submitLabel = 'Save';
        $field = fn (string $name, string $label, string $type = 'text', array $extra = []): array => ['name' => $name, 'label' => $label, 'type' => $type, 'required' => true, ...$extra];
        $options = fn ($rows) => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r instanceof Models\Chatbot ? $r->displayName() : ($r->name ?? $r->code)])->values()->all();
        switch ($key) {
            case 'organizations':
                $fields = [$field('name', 'Organization name', 'text', ['max' => 100])];
                $values = ['name' => ''];
                $url = '/organizations';
                break;
            case 'users':
                $roles = $org ? $org->roles()->get() : Models\PlatformRole::all();
                $roles = $roles->filter(fn ($r) => app(AccessManagement::class)->eligible($request->user(), $org, $r));
                $fields = [$field('role_id', 'Role', 'select', ['options' => $options($roles), 'required' => false])];
                $values = ['role_id' => $org ? $org->memberships()->where('user_id', $record->getAttribute('id'))->value('role_id') : $record->getAttribute('platform_role_id')];
                $url = $accessBase.'/accounts/'.$record->getAttribute('id');
                $help = 'Role changes take effect immediately. Ownership changes use the ownership workflow.';
                break;
            case 'roles':
                $fields = [$field('name', 'Role name', 'text', ['max' => 80]), $field('key', 'Stable key', 'text', ['max' => 16, 'disabled' => (bool) $record]), $field('description', 'Description', 'textarea', ['required' => false, 'max' => 500]), $field('rank', 'Authority rank', 'number', ['min' => max(1, app(AccessManagement::class)->rank($request->user(), $org) + 1), 'max' => 1000000])];
                $values = ['name' => $record?->getAttribute('name') ?? '', 'key' => $record?->getAttribute('key') ?? '', 'description' => $record?->getAttribute('description') ?? '', 'rank' => $record?->getAttribute('rank') ?? max(20, app(AccessManagement::class)->rank($request->user(), $org) + 1)];
                $url = ($record ? $accessBase.'/roles/'.$record->getAttribute('id').'/details' : $accessBase.'/role-details').'?return_to='.rawurlencode($back);
                $help = 'Manage the role name and authority here. Configure permissions separately on the Access page. New customer roles start with workspace viewing only.';
                break;
            case 'invitations':
                $roles = ($org ? $org->roles()->get() : Models\PlatformRole::all())->filter(fn ($r) => app(AccessManagement::class)->eligible($request->user(), $org, $r));
                $fields = [$field('email', 'Email address', 'email'), $field('role_id', 'Role', 'select', ['options' => $options($roles), 'required' => (bool) $org])];
                $values = ['email' => '', 'role_id' => ''];
                $url = $accessBase.'/invitations';
                $json = true;
                break;
            case 'registration':
                $fields = [$field('name', 'Organization name', 'text', ['max' => 100]), $field('contact_email', 'Owner email', 'email'), $field('plan_id', 'Intended plan', 'select', ['required' => false, 'options' => $options(Models\Plan::where('is_active', true)->get())])];
                $values = ['name' => '', 'contact_email' => '', 'plan_id' => ''];
                $url = '/administration/registration-requests';
                $json = true;
                $help = 'Sends an owner invitation. Product access is activated separately.';
                break;
            case 'plans':
                assert($record instanceof Models\Plan);
                $title = 'Edit plan · '.$record->name;
                $context = [
                    ['label' => 'Product', 'value' => $record->product->name],
                    ['label' => 'Plan code', 'value' => $record->code],
                ];
                $backLabel = 'Back to plans';
                $submitLabel = 'Publish updated terms';
                $version = $record->versions()->latest('version')->firstOrFail();
                $limits = app(ProductCatalog::class)->values($version);
                $fields = [$field('monthly_responses', 'Monthly responses', 'number', ['min' => 0, 'max' => 100000000]), $field('indexed_pages', 'Indexed pages', 'number', ['min' => 0, 'max' => 1000000]), $field('price_amount', 'Monthly price', 'number', ['min' => 0, 'max' => 1000000, 'step' => '0.01', 'required' => false]), $field('yearly_price_amount', 'Yearly price', 'number', ['min' => 0, 'max' => 1000000, 'step' => '0.01', 'required' => false, 'help' => 'Leave blank to disable yearly purchases.']), $field('currency', 'Currency', 'text', ['max' => 3, 'required' => false]), $field('is_active', 'Active', 'checkbox'), $field('is_public', 'Publicly visible', 'checkbox'), $field('is_purchasable', 'Accept purchases', 'checkbox')];
                $values = ['monthly_responses' => $limits['monthly_responses'], 'indexed_pages' => $limits['indexed_pages'], 'price_amount' => $version->price_minor === null ? '' : sprintf('%d.%02d', intdiv($version->price_minor, 100), $version->price_minor % 100), 'yearly_price_amount' => MoneyAmount::decimal($version->yearly_price_minor), 'currency' => $version->currency ?? 'USD', 'is_active' => $record->getAttribute('is_active'), 'is_public' => $record->getAttribute('is_public'), 'is_purchasable' => $record->getAttribute('is_purchasable')];
                $url = '/administration/commerce/plans/'.$record->getAttribute('id');
                $help = 'Publish new terms. Existing subscription periods keep their contracted terms.';
                break;
            case 'trials':
                $fields = [$field('duration_days', 'Duration in days', 'number', ['min' => 1, 'max' => 30]), $field('responses_total', 'Total responses', 'number', ['min' => 1, 'max' => 10000]), $field('indexed_pages', 'Indexed pages', 'number', ['min' => 1, 'max' => 50]), $field('is_active', 'Available for new trials', 'checkbox')];
                $values = $record->only('duration_days', 'responses_total', 'indexed_pages', 'is_active');
                $url = '/administration/product-access/campaigns/'.$record->getAttribute('id');
                $help = 'Changes apply to future trials. Existing trial terms remain unchanged.';
                break;
            case 'overrides':
                if ($revoke) {
                    $fields = [$field('reason', 'Reason', 'textarea', ['min' => 10, 'max' => 500])];
                    $values = ['reason' => ''];
                    $url = '/administration/product-access/overrides/'.$record->getAttribute('id').'/revoke';
                    $method = 'post';
                } else {
                    $fields = [$field('organization_id', 'Organization', 'select', ['options' => $options(Models\Organization::orderBy('name')->get())]), $field('website_id', 'Website', 'select', ['options' => $options(Models\Website::orderBy('name')->get())]), $field('feature', 'Feature', 'select', ['options' => [['value' => 'chatbot.monthly_responses', 'label' => 'Monthly responses'], ['value' => 'chatbot.max_indexed_pages', 'label' => 'Indexed pages']]]), $field('value', 'Allowance', 'number', ['min' => 0]), $field('ends_at', 'Expires (local time)', 'datetime-local'), $field('reason', 'Reason', 'textarea', ['min' => 10, 'max' => 500])];
                    $values = ['organization_id' => '', 'website_id' => '', 'feature' => 'chatbot.monthly_responses', 'value' => 1000, 'ends_at' => '', 'reason' => ''];
                    $url = '/administration/product-access/overrides';
                }
                break;
            case 'grants':
                $fields = [$field('organization_id', 'Organization', 'select', ['options' => $options(Models\Organization::orderBy('name')->get())]), $field('website_id', 'Website', 'select', ['options' => $options(Models\Website::orderBy('name')->get())]), $field('plan_id', 'Plan', 'select', ['options' => $options(Models\Plan::where('is_active', true)->get())]), $field('reason', 'Reason', 'textarea', ['min' => 10, 'max' => 500])];
                $values = ['organization_id' => '', 'website_id' => '', 'plan_id' => '', 'reason' => ''];
                $url = '/administration/commerce/complimentary';
                break;
            case 'subscriptions':
                $fields = [$field('subscription_id', 'Subscription', 'text', ['disabled' => true]), $field('active', 'Restore access', 'checkbox'), $field('reason', 'Reason', 'textarea', ['min' => 10, 'max' => 500])];
                $values = ['subscription_id' => $record->getKey(), 'active' => $record->getAttribute('status') === 'suspended', 'reason' => ''];
                $url = '/administration/commerce/organizations/'.$record->getAttribute('organization_id').'/status';
                $method = 'post';
                $help = 'This changes access without resetting the contracted period or quota.';
                break;
            case 'purchases':
                if ($org) {
                    $fields = [$field('method', 'Payment method'), $field('reference', 'Payment reference'), $field('evidence', 'Evidence image', 'file', ['required' => false, 'accept' => 'image/png,image/jpeg,image/webp'])];
                    $values = ['method' => '', 'reference' => '', 'evidence' => null];
                    $url = $orgBase.'/billing/purchases/'.$record->getAttribute('id').'/payment?return_to='.rawurlencode($back);
                } else {
                    $fields = [$field('decision', 'Decision', 'select', ['options' => collect(['under_review', 'information_required', 'approved', 'rejected'])->map(fn ($v) => ['value' => $v, 'label' => ucfirst(str_replace('_', ' ', $v))])->all()]), $field('reason', 'Review reason', 'textarea', ['min' => 10, 'max' => 500]), $field('method', 'Verified method', 'text', ['required' => false]), $field('external_identity', 'Trusted transaction identity', 'text', ['required' => false]), $field('amount', 'Verified amount', 'number', ['min' => 0, 'max' => 1000000, 'step' => '0.01', 'required' => false, 'help' => 'Expected payment: '.$record->getAttribute('currency').' '.MoneyAmount::decimal($record->getAttribute('total_minor')).'. Enter 5 for 5.00.']), $field('currency', 'Currency', 'text', ['max' => 3, 'required' => false]), $field('trusted_source_confirmed', 'I independently verified payment with the trusted source', 'checkbox')];
                    $values = ['decision' => 'under_review', 'reason' => '', 'method' => '', 'external_identity' => '', 'amount' => MoneyAmount::decimal($record->getAttribute('total_minor')), 'currency' => $record->getAttribute('currency'), 'trusted_source_confirmed' => false];
                    $url = '/administration/commerce/purchases/'.$record->getAttribute('id').'/review?return_to='.rawurlencode($back);
                }
                $snapshot = $record->getAttribute('billing_snapshot');
                if ($snapshot['monthly_upgrade'] ?? false) {
                    $help = 'Monthly plan upgrade: review the fixed quote, unchanged renewal date and prorated allowance. Reconcile expired quotes before rejecting or replacing them.';
                    if ($record->getAttribute('total_minor') === 0) {
                        $fields = $org ? [] : array_values(array_filter($fields, fn ($entry) => in_array($entry['name'], ['decision', 'reason'], true)));
                        $help .= ' No payment is due and no payment evidence is required.';
                    }
                    foreach (['upgrade_from' => ['Current plan', $snapshot['source_plan']], 'upgrade_to' => ['Requested plan', $snapshot['plan_name']], 'upgrade_renewal' => ['Unchanged renewal date', $snapshot['coverage_end']], 'upgrade_responses' => ['Additional responses this cycle', $snapshot['additional_responses']], 'upgrade_expires' => ['Quote expires', $snapshot['expires_at']]] as $name => [$label, $value]) {
                        $fields[] = $field($name, $label, 'text', ['disabled' => true, 'required' => false]);
                        $values[$name] = $value;
                    }
                }
                $method = 'post';
                break;
            case 'promotions':
                $fields = [$field('name', 'Campaign name', 'text', ['max' => 100]), $field('code', 'Coupon code', 'text', ['max' => 40]), $field('type', 'Discount type', 'select', ['options' => [['value' => 'percentage', 'label' => 'Percentage'], ['value' => 'fixed', 'label' => 'Fixed amount']]]), $field('value', 'Discount percentage', 'number', ['min' => 1, 'max' => 100, 'when' => ['type' => 'percentage'], 'omitWhenHidden' => true]), $field('amount', 'Discount amount', 'number', ['min' => 0.01, 'max' => 1000000, 'step' => '0.01', 'when' => ['type' => 'fixed'], 'omitWhenHidden' => true]), $field('currency', 'Currency for fixed discounts', 'text', ['required' => false, 'max' => 3]), $field('starts_at', 'Starts (local time)', 'datetime-local'), $field('ends_at', 'Ends (local time)', 'datetime-local'), $field('max_redemptions', 'Total redemption limit', 'number', ['min' => 1]), $field('per_organization_limit', 'Limit per organization', 'number', ['min' => 1]), $field('plan_ids', 'Eligible plans', 'multi', ['options' => $options(Models\Plan::orderBy('name')->get())]), $field('organization_ids', 'Eligible organizations (empty means all)', 'multi', ['required' => false, 'options' => $options(Models\Organization::orderBy('name')->get())]), $field('is_active', 'Active campaign', 'checkbox')];
                $values = ['name' => '', 'code' => '', 'type' => 'percentage', 'value' => 10, 'amount' => '', 'currency' => '', 'starts_at' => '', 'ends_at' => '', 'max_redemptions' => 1, 'per_organization_limit' => 1, 'plan_ids' => [], 'organization_ids' => [], 'is_active' => false];
                $url = '/administration/promotions';
                break;
            case 'websites':
                $fields = [$field('name', 'Website name', 'text', ['max' => 100]), $field('origin', 'HTTPS website origin', 'url')];
                $values = ['name' => '', 'origin' => ''];
                $url = $orgBase.'/websites';
                $help = 'Verify ownership before crawling the website.';
                break;
            case 'chatbots':
                $fields = [$field('name', 'AI Assistant name', 'text', ['disabled' => true, 'required' => false]), $field('welcome_message', 'Welcome message', 'textarea', ['max' => 500]), $field('brand_color', 'Brand color', 'color')];
                $values = ['name' => ($record instanceof Models\Chatbot ? $record->displayName() : ($selectedWebsite->name ?? 'Website').' AI Assistant'), 'welcome_message' => $record?->getAttribute('welcome_message') ?? 'How can we help?', 'brand_color' => $record?->getAttribute('brand_color') ?? '#7452ae'];
                if (! $record) {
                    array_unshift($fields, $field('website_id', 'Website', 'select', ['options' => $options($org->websites()->when($selectedWebsite, fn ($q) => $q->whereKey($selectedWebsite->id))->orderBy('name')->get())]));
                    $values['website_id'] = $selectedWebsiteId ?? '';
                }
                $url = $record ? $orgBase.'/chatbots/'.$record->getAttribute('id').'/settings' : $orgBase.'/chatbots';
                break;
            case 'knowledge':
                if ($upload) {
                    $fields = [$field('chatbot_id', 'AI Assistant', 'select', ['options' => $options($org->chatbots()->when($selectedWebsite, fn ($q) => $q->where('website_id', $selectedWebsite->id))->orderBy('name')->get())]), $field('title', 'Title', 'text', ['max' => 120]), $field('pdf', 'PDF document', 'file', ['accept' => 'application/pdf'])];
                    $values = ['chatbot_id' => $request->query('chatbot_id', ''), 'title' => '', 'pdf' => null];
                    $url = $orgBase.'/chatbots/{chatbot_id}/knowledge/pdf';
                    break;
                }
                $fields = [$field('chatbot_id', 'AI Assistant', 'select', ['options' => $options($org->chatbots()->when($selectedWebsite, fn ($q) => $q->where('website_id', $selectedWebsite->id))->orderBy('name')->get()), 'disabled' => (bool) $record]), $field('title', 'Title', 'text', ['max' => 120]), $field('kind', 'Type', 'select', ['options' => [['value' => 'text', 'label' => 'Text'], ['value' => 'faq', 'label' => 'FAQ']]]), $field('body', 'Knowledge text', 'textarea', ['max' => 8000, 'when' => ['kind' => 'text']]), $field('question', 'Question', 'textarea', ['max' => 500, 'when' => ['kind' => 'faq']]), $field('answer', 'Answer', 'textarea', ['max' => 7000, 'when' => ['kind' => 'faq']])];
                $values = ['chatbot_id' => $record?->getAttribute('chatbot_id') ?? $request->query('chatbot_id', ''), 'title' => $record?->getAttribute('title') ?? '', 'kind' => $record?->getAttribute('kind') ?? 'text', 'body' => $record?->getAttribute('body') ?? '', 'question' => '', 'answer' => ''];
                if ($record && $record->getAttribute('kind') === 'faq' && preg_match('/^Question: (.*?)\nAnswer: (.*)$/s', $record->getAttribute('body'), $parts)) {
                    $values['question'] = $parts[1];
                    $values['answer'] = $parts[2];
                }
                $url = $orgBase.'/chatbots/{chatbot_id}/knowledge'.($record ? '/'.$record->getAttribute('id') : '');
                break;
            case 'keys':
                $fields = [$field('name', 'Key name'), $field('expires_in_days', 'Expires in days', 'number', ['min' => 1, 'max' => 365]), $field('scopes', 'Scopes', 'multi', ['options' => Models\ApiScope::orderBy('code')->get()->map(fn ($s) => ['value' => $s->code, 'label' => $s->code])->all()])];
                $values = ['website_id' => $selectedWebsiteId, 'name' => '', 'expires_in_days' => 30, 'scopes' => ['usage:read']];
                $url = $orgBase.'/api-keys';
                $json = true;
                $help = 'Copy the generated key once and store it privately.';
                break;
            case 'ownership':
                $members = $org->users()->wherePivot('is_active', true)->where('users.is_active', true)->whereNotNull('email_verified_at')->where('users.id', '!=', $request->user()->id)->get();
                $fields = [$field('recipient_id', 'New owner', 'select', ['options' => $options($members)])];
                $values = ['recipient_id' => ''];
                $url = $orgBase.'/ownership';
                $help = 'The recipient must consent within 24 hours. The initiating owner becomes an organization admin.';
                break;
            case 'support':
                $fields = [$field('reason', 'Reason', 'textarea', ['min' => 10, 'max' => 500]), $field('permissions', 'Requested read access', 'multi', ['options' => [['value' => 'knowledge.view', 'label' => 'Read knowledge'], ['value' => 'conversations.view', 'label' => 'Read conversations']]])];
                $values = ['reason' => '', 'permissions' => []];
                $url = $orgBase.'/support-access';
                $help = 'An organization owner must approve the request. Access expires after one hour.';
                break;
            default: abort(404);
        }

        return Inertia::render('management/Form', ['title' => $title, 'context' => $context, 'backLabel' => $backLabel, 'submitLabel' => $submitLabel, 'stayOnSuccess' => $key === 'plans', 'organization' => $org?->only('id', 'name'), 'fields' => $fields, 'values' => $values, 'target' => $url, 'method' => $method, 'json' => $json, 'back' => $back, 'help' => $help]);
    }
}
