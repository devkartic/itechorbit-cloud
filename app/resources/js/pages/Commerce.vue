<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import PlanCard from '@/components/PlanCard.vue';
import PlanChangePreview from '@/components/billing/PlanChangePreview.vue';
import BillingOverview from '@/components/billing/BillingOverview.vue';
import type { PlanChangeQuote, BillingSubscription } from '@/lib/billing';
import { groupPlans, formatMoney, canPurchasePlan, type CatalogPlan } from '@/lib/catalog';
import ActionIcon from '@/components/management/ActionIcon.vue';
import { formatPlanPrice, planPriceFromMinor } from '@/lib/planPrice';
import { readableLabel } from '@/lib/management';
import SearchSelect from '@/components/SearchSelect.vue';
import { computed, ref, nextTick, watch, onBeforeUnmount } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { CreditCard, ShieldCheck, Sparkles, Pencil, Eye } from 'lucide-vue-next';
import FormErrors from '@/components/FormErrors.vue';
import TrialCountdown from '@/components/TrialCountdown.vue';
type Plan = CatalogPlan;
interface Purchase {
  id: string;
  intent?: string;
  billing_snapshot?: {
    monthly_upgrade?: boolean;
    additional_responses?: number;
    source_plan?: string;
    plan_name?: string;
    limits?: Record<string, number | boolean>;
  };
  organization_id: string;
  state: string;
  total_minor: number;
  currency: string;
  review_reason: string | null;
  expires_at: string | null;
  submissions: { id: string; method: string; reference: string; evidence_path: string | null }[];
}
const props = defineProps<{
  organization: { id: string; name: string } | null;
  website: { id: string; name: string; origin: string } | null;
  plans: Plan[];
  websites: { id: string; name: string; origin: string }[];
  canRegisterWebsite: boolean;
  purchases: { data: Purchase[]; prev_page_url: string | null; next_page_url: string | null };
  openPurchase?: { id: string; state: string } | null;
  indexedUsage?: number | null;
  usage: { used: number; reserved: number; response_limit: number } | null;
  entitlementHistory: {
    id: string;
    feature: string;
    value: number;
    reason: string;
    ends_at: string;
    revoked_at: string | null;
  }[];
  pendingChatbotApprovals?: { id: string; name: string; organization_id: string }[];
  pendingChange?: { id: string; to_plan_version_id: string; effective_at: string } | null;
  invoices?: {
    id: string;
    purchase_request_id: string;
    status: string;
    total_minor: number;
    currency: string;
    paid_at: string | null;
  }[];
  billingStats?: {
    states: Record<string, number>;
    renewing_soon: number;
    settled_renewals: { currency: string; amount_minor: number }[];
  } | null;
  subscription: BillingSubscription | null;
  trial: { state: string; expires_at: string } | null;
  trialOffer: { duration_days: number; responses_total: number; indexed_pages: number } | null;
  trialEligible: boolean;
  setup: {
    verified: boolean;
    canVerify: boolean;
    canCreate: boolean;
    canView: boolean;
    botId: string | null;
    approvalPending: boolean;
    readiness: {
      subscription_active: boolean;
      ai_configured: boolean;
      serving_notice?: string | null;
      knowledge: { ready: number } | null;
      can_publish: boolean;
    } | null;
  } | null;
  canPurchase: boolean;
  canManagePlans: boolean;
  canReview: boolean;
  canGrant: boolean;
  organizations: { id: string; name: string }[];
  grantWebsites: { id: string; name: string; organization_id: string }[];
  trialStats: { active: number; expired: number } | null;
}>();
const page = usePage();
const planGroups = computed(() => groupPlans(props.plans));
const base = props.organization
  ? `/organizations/${props.organization.id}/billing`
  : '/administration/commerce';
type BillingTab = 'overview' | 'plans' | 'history';
const billingTabs: { key: BillingTab; label: string }[] = [
  { key: 'overview', label: 'Overview' },
  { key: 'plans', label: 'Plans' },
  { key: 'history', label: 'Billing history' },
];
const activeTab = computed<BillingTab>(() => {
  const value = new URL(page.url, 'http://workspace.local').searchParams.get('tab');
  return value === 'plans' || value === 'history' ? value : 'overview';
});
function showTab(tab: BillingTab): Promise<void> {
  if (!props.organization) return Promise.resolve();
  const url = new URL(page.url, window.location.origin);
  url.searchParams.set('tab', tab);
  if (props.website) url.searchParams.set('product_website', props.website.id);
  const target = url.pathname + url.search + url.hash;
  if (target === page.url) return Promise.resolve();
  return new Promise((resolve) =>
    router.replace({
      url: target,
      preserveState: true,
      preserveScroll: true,
      onFinish: () => {
        resolve();
      },
    }),
  );
}
async function tabKeydown(event: KeyboardEvent, tab: BillingTab) {
  const index = billingTabs.findIndex((item) => item.key === tab);
  const target =
    event.key === 'ArrowRight'
      ? (index + 1) % 3
      : event.key === 'ArrowLeft'
        ? (index + 2) % 3
        : event.key === 'Home'
          ? 0
          : event.key === 'End'
            ? 2
            : null;
  if (target === null) return;
  event.preventDefault();
  await showTab(billingTabs[target].key);
  await nextTick();
  document.getElementById(`billing-tab-${billingTabs[target].key}`)?.focus();
}
function historyUrl(href: string | null): string {
  const url = new URL(href || base, window.location.origin);
  if (props.organization) url.searchParams.set('tab', 'history');
  return url.pathname + url.search;
}
const openRequest = computed(
  () =>
    props.openPurchase ||
    props.purchases.data.find((item) =>
      ['pending_payment', 'information_required', 'pending_verification', 'under_review'].includes(
        item.state,
      ),
    ),
);
const shortReference = (value: string) => '#' + value.slice(-8).toUpperCase();
async function showPayment(item: Purchase) {
  payment.purchase_id = item.id;
  selectedPayment.value = item.id;
  await showTab('history');
  await nextTick();
  document.getElementById('payment-evidence')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  document.getElementById('payment-method')?.focus({ preventScroll: true });
}
function switchWebsite(event: Event) {
  const id = (event.target as HTMLSelectElement).value;
  if (id)
    router.get(
      base,
      { product_website: id, tab: activeTab.value },
      { preserveState: false, preserveScroll: true },
    );
}
function isCurrentPlan(plan: Plan): boolean {
  return (
    props.subscription?.plan_id === plan.id &&
    ['active', 'trialing'].includes(props.subscription.status) &&
    !!props.subscription.period_end &&
    new Date(props.subscription.period_end).getTime() > Date.now()
  );
}
const coverageActive = computed(
  () =>
    !!props.subscription?.period_end &&
    new Date(props.subscription.period_end).getTime() > Date.now() &&
    ['active', 'trialing'].includes(props.subscription.status),
);
const hasContract = computed(
  () =>
    !!props.subscription?.period_end &&
    new Date(props.subscription.period_end).getTime() > Date.now() &&
    props.subscription.access_kind !== 'trial',
);
const trialForm = useForm({ website_id: props.website?.id || '' });
const purchase = useForm({
  website_id: props.website?.id || '',
  plan_id: '',
  idempotency_key: '',
  promotion: '',
  billing_interval: 'monthly',
  intent: 'initial',
  expected_total_minor: null as number | null,
  quote_token: '',
});
function buy(id: string) {
  if (openRequest.value) {
    void showTab('history');
    return;
  }
  purchase.quote_token = '';
  purchase.expected_total_minor = null;
  purchase.intent =
    props.subscription && props.subscription.access_kind !== 'trial' ? 'reactivation' : 'initial';
  if (
    !window.confirm('Create a prepaid invoice for the selected plan? Access starts after verified payment.')
  )
    return;
  if (props.organization && !props.website) return;
  if (purchase.plan_id !== id || !purchase.idempotency_key) {
    purchase.plan_id = id;
    purchase.idempotency_key =
      crypto.randomUUID?.() ||
      Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) =>
        byte.toString(16).padStart(2, '0'),
      ).join('');
  }
  purchase.post(`${base}/purchases`, {
    onSuccess: () => {
      void showTab('history');
    },
  });
}
const interval = ref('monthly');
const selectedPlan = ref('');
const previewError = ref('');
const preview = ref<PlanChangeQuote | null>(null);
const previewLoading = ref(false);
let previewRequest: AbortController | null = null;
watch(
  [selectedPlan, interval],
  () => {
    previewRequest?.abort();
    previewRequest = null;
    previewLoading.value = false;
    preview.value = null;
    previewError.value = '';
  },
  { flush: 'sync' },
);
onBeforeUnmount(() => previewRequest?.abort());
const approval = useForm({ reason: '' });
const preference = useForm({ subscription_id: props.subscription?.id || '', action: '' });
function preferenceAction(action: string) {
  preference.action = action;
  preference.post(`${base}/preferences`);
}
async function previewChange() {
  previewRequest?.abort();
  const request = new AbortController();
  previewRequest = request;
  previewLoading.value = true;
  previewError.value = '';
  preview.value = null;
  try {
    const query = new URLSearchParams({
      subscription_id: props.subscription?.id || '',
      plan_id: selectedPlan.value,
      billing_interval: interval.value,
    });
    const response = await fetch(`${base}/preview?${query}`, {
      headers: { Accept: 'application/json' },
      signal: request.signal,
    });
    if (!response.ok) throw new Error('Preview unavailable');
    const quote: PlanChangeQuote = await response.json();
    if (previewRequest === request) preview.value = quote;
  } catch {
    if (!request.signal.aborted)
      previewError.value =
        'This change is unavailable. Check plan availability, currency and current paid coverage, then try again.';
  } finally {
    if (previewRequest === request) previewLoading.value = false;
  }
}
function requestKey() {
  return (
    crypto.randomUUID?.() ||
    Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join(
      '',
    )
  );
}
function canUpgrade(plan: Plan) {
  const current = props.subscription;
  return (
    current?.status === 'active' &&
    current.access_kind === 'paid' &&
    current.billing_interval === 'monthly' &&
    current.plan_id !== plan.id &&
    current.currency === plan.currency &&
    (plan.price_minor ?? 0) > current.price_minor &&
    canPurchasePlan(plan)
  );
}
async function openUpgrade(plan: Plan) {
  await showTab('overview');
  selectedPlan.value = plan.id;
  interval.value = 'monthly';
  await previewChange();
  await nextTick();
  document.getElementById('plan-change-preview')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
function confirmChange() {
  if (!preview.value || !props.subscription || previewLoading.value || purchase.processing) return;
  if (preview.value.expires_at && new Date(preview.value.expires_at).getTime() <= Date.now()) return;
  if (preview.value.scheduled) {
    router.post(`${base}/plan-change`, {
      subscription_id: props.subscription.id,
      plan_id: selectedPlan.value,
      billing_interval: interval.value,
    });
  } else {
    purchase.plan_id = selectedPlan.value;
    purchase.intent = 'change';
    purchase.billing_interval = interval.value;
    purchase.promotion = '';
    purchase.expected_total_minor = preview.value.total_minor;
    purchase.quote_token = preview.value.quote_token || '';
    purchase.idempotency_key = requestKey();
    purchase.post(`${base}/purchases`, {
      onSuccess: () => {
        void showTab('history');
      },
    });
  }
  preview.value = null;
}
function renew() {
  if (openRequest.value) {
    void showTab('history');
    return;
  }
  if (!props.subscription || !window.confirm('Create an invoice for the next uncovered subscription period?'))
    return;
  purchase.plan_id = props.subscription.plan_id;
  purchase.intent = 'renewal';
  purchase.billing_interval = props.subscription.billing_interval;
  purchase.idempotency_key = requestKey();
  purchase.quote_token = '';
  purchase.expected_total_minor = null;
  purchase.post(`${base}/purchases`, {
    onSuccess: () => {
      void showTab('history');
    },
  });
}
const terms = useForm({
  id: '',
  monthly_responses: 1000,
  indexed_pages: 50,
  price_amount: '',
  yearly_price_amount: '',
  currency: 'USD',
  is_active: true,
  is_public: true,
  is_purchasable: false,
});
function edit(plan: Plan) {
  Object.assign(terms, {
    id: plan.id,
    monthly_responses: Number(plan.limits.monthly_responses),
    indexed_pages: Number(plan.limits.indexed_pages),
    price_amount: planPriceFromMinor(plan.price_minor),
    yearly_price_amount: planPriceFromMinor(plan.yearly_price_minor ?? null),
    currency: plan.currency || 'USD',
    is_active: plan.is_active,
    is_public: plan.is_public,
    is_purchasable: plan.is_purchasable,
  });
}
const payment = useForm({ purchase_id: '', method: '', reference: '', evidence: null as File | null });
const review = useForm({
  purchase_id: '',
  decision: 'under_review',
  reason: '',
  method: '',
  external_identity: '',
  amount: '',
  currency: '',
  trusted_source_confirmed: false,
});
const cancellation = useForm({});
const resubmission = useForm({});
const zeroReview = computed(() =>
  props.purchases.data.some(
    (item) =>
      item.id === review.purchase_id && item.total_minor === 0 && item.billing_snapshot?.monthly_upgrade,
  ),
);
function cancel(id: string) {
  if (window.confirm('Cancel this unpaid purchase request? Historical records remain.'))
    cancellation.post(`${base}/purchases/${id}/cancel`);
}
const grant = useForm({ organization_id: '', website_id: '', plan_id: '', reason: '' });
const selectedPayment = ref('');
const money = formatMoney;
</script>
<template>
  <Head :title="organization ? 'Subscription & billing' : 'Products & approvals'" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization ? organization.name : 'CLOUD COMMERCIAL CONTROL' }}</p>
      <h1>{{ organization ? 'Subscription & billing' : 'Products & approvals' }}</h1>
      <p>
        {{
          organization
            ? 'Manage this website’s plan, usage and payments.'
            : 'Verified access, immutable plan terms and transparent usage.'
        }}
      </p>
    </div>
    <span v-if="!organization" class="badge"><ShieldCheck :size="14" /> Audited decisions</span>
  </div>
  <section
    v-if="organization"
    id="billing-context"
    class="panel billing-context"
    :class="{ 'billing-context--compact': organization }"
    aria-label="Website billing context"
  >
    <div>
      <p class="eyebrow">{{ organization.name }} · WEBSITE BILLING</p>
      <h2>
        {{ website?.name || (websites.length ? 'Choose a website' : 'Register a website to purchase') }}
      </h2>
      <p v-if="website">{{ website.origin }} · Purchases and allowances apply only to this website.</p>
      <p v-else-if="websites.length">
        Select a website to view its subscription, usage and purchase history.
      </p>
      <p v-else>
        Compare product plans in the Plans tab. Register a website before starting a trial or requesting a
        purchase.
      </p>
    </div>
    <div v-if="websites.length > 1" class="field billing-website-selector">
      <label for="billing-website">Billing website</label>
      <SearchSelect id="billing-website" :model-value="website?.id || ''" @change="switchWebsite">
        <option value="" disabled>Choose a website</option>
        <option v-for="site in websites" :key="site.id" :value="site.id">{{ site.name }}</option>
      </SearchSelect>
    </div>
    <Link
      v-else-if="!websites.length && canRegisterWebsite"
      :href="`/organizations/${organization.id}/products/ai-assistant`"
      class="button button-primary"
      >Register website</Link
    >
    <p v-else-if="!websites.length">Ask your organization administrator to register a website.</p>
  </section>
  <section
    v-if="organization && website && setup"
    class="panel settings-panel"
    aria-label="AI Assistant setup"
  >
    <h2>Set up your AI Assistant</h2>
    <p>{{ website.origin }} · Your website, knowledge and chatbot stay in place when you upgrade.</p>
    <ol class="billing-setup-steps">
      <li>Verify website ownership {{ setup.verified ? '— complete' : '' }}</li>
      <li>
        Activate a trial or paid plan
        {{ coverageActive ? '— activated' : '' }}
      </li>
      <li>Create your AI Assistant {{ setup.botId ? '— complete' : '' }}</li>
      <li>Index website pages {{ setup.readiness?.knowledge?.ready ? '— ready' : '' }}</li>
      <li>Test your chatbot, then publish it on your website</li>
    </ol>
    <div class="button-row">
      <Link
        v-if="!setup.verified && setup.canVerify"
        class="button button-primary"
        :href="`/organizations/${organization.id}/websites/${website.id}/verification`"
        >Verify website</Link
      >
      <button
        v-else-if="
          setup.verified && trialEligible && !trial && !subscription?.period_end && trialOffer && canPurchase
        "
        class="button button-primary"
        :disabled="trialForm.processing"
        @click="trialForm.post(`${base}/trial`)"
      >
        Start {{ trialOffer.duration_days }}-day free trial
      </button>
      <button
        v-else-if="!coverageActive"
        class="button button-primary"
        @click="showTab(openRequest ? 'history' : 'plans')"
      >
        {{ openRequest ? 'View payment status' : 'Choose a plan or renew' }}
      </button>
      <Link
        v-else-if="!setup.botId && setup.canCreate"
        class="button button-primary"
        :href="`/organizations/${organization.id}/manage/chatbots?product_website=${website.id}`"
        >Create AI Assistant</Link
      >
      <Link
        v-else-if="setup.botId && setup.canView"
        class="button button-primary"
        :href="`/organizations/${organization.id}/chatbots/${setup.botId}`"
        >{{ setup.approvalPending ? 'View approval and setup status' : 'Continue in chatbot studio' }}</Link
      >
    </div>
    <p v-if="setup.approvalPending" role="status">
      Your AI Assistant is awaiting administrative approval. You can follow indexing progress in the studio;
      chat and publication remain unavailable until approval. Contact your Cloud administrator if approval is
      delayed.
    </p>
    <p v-else-if="setup.readiness?.serving_notice" role="status">{{ setup.readiness.serving_notice }}</p>
    <p v-if="!setup.verified && !setup.canVerify">Ask your organization owner to verify the website.</p>
    <p v-if="trial && subscription?.access_kind === 'trial'">
      Your trial ends {{ new Date(trial.expires_at).toLocaleString() }}.
      {{ Math.max(0, (usage?.response_limit || 0) - (usage?.used || 0) - (usage?.reserved || 0)) }} responses
      remaining.
    </p>
  </section>
  <div v-if="organization" class="billing-tabs" role="tablist" aria-label="Billing sections">
    <button
      v-for="tab in billingTabs"
      :key="tab.key"
      :id="`billing-tab-${tab.key}`"
      type="button"
      role="tab"
      :aria-selected="activeTab === tab.key"
      :aria-controls="`billing-panel-${tab.key}`"
      :tabindex="activeTab === tab.key ? 0 : -1"
      @click="showTab(tab.key)"
      @keydown="tabKeydown($event, tab.key)"
    >
      {{ tab.label }}
    </button>
  </div>
  <div class="billing-feedback">
    <FormErrors :errors="purchase.errors" /><FormErrors :errors="cancellation.errors" /><FormErrors
      :errors="preference.errors"
    />
  </div>
  <section v-if="pendingChatbotApprovals?.length" class="panel settings-panel">
    <h2>AI Assistant verification</h2>
    <div class="field">
      <label for="approval-reason">Verification reason</label
      ><textarea id="approval-reason" v-model="approval.reason" minlength="10" maxlength="500" />
    </div>
    <p v-for="bot in pendingChatbotApprovals" :key="bot.id">
      {{ bot.name }} · {{ bot.organization_id }}
      <button
        class="button button-outline"
        :disabled="approval.processing || approval.reason.length < 10"
        @click="approval.post(`/administration/commerce/chatbots/${bot.id}/approve`)"
      >
        Approve activation eligibility
      </button>
    </p>
    <FormErrors :errors="approval.errors" />
  </section>
  <section v-if="billingStats" class="panel settings-panel">
    <h2>Billing overview</h2>
    <p v-for="(count, state) in billingStats.states" :key="state">
      {{ readableLabel(String(state)) }}: {{ count }}
    </p>
    <p>Renewals in the next seven days: {{ billingStats.renewing_soon }}</p>
    <p v-for="entry in billingStats.settled_renewals" :key="entry.currency">
      Verified renewal receipts: {{ money(Number(entry.amount_minor), entry.currency) }}
    </p>
  </section>
  <section v-if="trialStats" class="panel settings-panel">
    <h2>Trial activity</h2>
    <p>
      {{ trialStats.active }} active · {{ trialStats.expired }} expired. Counts come from stored trials and
      current expiry.
    </p>
  </section>
  <div
    v-show="!organization || activeTab === 'overview'"
    :id="organization ? 'billing-panel-overview' : undefined"
    :role="organization ? 'tabpanel' : undefined"
    :aria-labelledby="organization ? 'billing-tab-overview' : undefined"
    :tabindex="organization ? 0 : undefined"
    :class="{ 'billing-tab-panel': organization, 'commerce-section-stack': !organization }"
  >
    <BillingOverview
      v-if="organization"
      :subscription="subscription"
      :usage="usage"
      :indexed-usage="indexedUsage"
      :trial="trial"
      :pending-change="pendingChange"
      :request-state="openRequest?.state || null"
      :website-name="website?.name || null"
      :websites-count="websites.length"
      :can-manage="canPurchase"
      :busy="purchase.processing || preference.processing"
      @plans="showTab('plans')"
      @history="showTab('history')"
      @renew="renew"
      @preference="preferenceAction"
    />
    <section v-if="!organization && subscription" class="panel settings-panel">
      <h2>{{ subscription.plan_name }} · {{ subscription.access_kind }} · {{ subscription.status }}</h2>
      <p>
        {{ subscription.billing_interval }} · {{ money(subscription.price_minor, subscription.currency) }} per
        period
      </p>
      <p v-if="subscription.paid_through">
        Paid through {{ new Date(subscription.paid_through).toLocaleString() }}
      </p>
      <p v-if="subscription.grace_ends_at">
        Unpaid grace ends {{ new Date(subscription.grace_ends_at).toLocaleString() }}. Dashboard and payment
        access remain available.
      </p>
      <p>Renewal: manual payment verification.</p>
      <p v-if="subscription.cancel_at_period_end">Cancellation is scheduled after prepaid coverage ends.</p>
      <p v-if="pendingChange">
        Plan change scheduled for {{ new Date(pendingChange.effective_at).toLocaleString() }}. The new period
        requires payment.
      </p>
      <div v-if="canPurchase" class="button-row">
        <button
          v-if="
            subscription.access_kind === 'paid' &&
            !subscription.cancel_at_period_end &&
            ['active', 'past_due'].includes(subscription.status)
          "
          class="button button-primary"
          @click="renew"
        >
          Renew prepaid coverage
        </button>
        <button
          v-if="!subscription.cancel_at_period_end"
          class="button button-outline"
          @click="preferenceAction('cancel')"
        >
          Cancel at period end
        </button>
        <button
          v-else-if="subscription.status === 'active'"
          class="button button-outline"
          @click="preferenceAction('resume')"
        >
          Keep subscription
        </button>
        <button v-if="pendingChange" class="button button-outline" @click="preferenceAction('cancel_change')">
          Cancel scheduled change
        </button>
      </div>
      <FormErrors :errors="preference.errors" />
      <TrialCountdown v-if="trial && subscription.access_kind === 'trial'" :expires-at="trial.expires_at" />
      <p v-if="subscription.period_end">
        Access ends {{ new Date(subscription.period_end).toLocaleString() }}. Expiry is enforced on every
        product request.
      </p>
      <p v-if="subscription.limits && indexedUsage != null">
        Indexed units: {{ indexedUsage }} / {{ subscription.limits.indexed_pages }}. Retained content is
        preserved if limits change.
      </p>
      <p v-if="subscription.limits">
        {{ subscription.limits.monthly_responses }} responses ·
        {{ subscription.limits.indexed_pages }} indexed pages.
      </p>
      <PageNotice
        v-if="subscription.period_end && new Date(subscription.period_end).getTime() <= Date.now()"
        class="notice"
      >
        Product access has expired. Your account, organization and retained configuration remain available.
      </PageNotice>
    </section>
    <section v-if="!organization && usage && subscription?.limits" class="panel settings-panel">
      <h2>Response usage</h2>
      <label for="response-usage"
        >{{ usage.used }} delivered · {{ usage.reserved }} reserved /
        {{ subscription.limits.monthly_responses }} responses</label
      ><progress
        id="response-usage"
        :max="Math.max(1, Number(subscription.limits.monthly_responses))"
        :value="usage.used + usage.reserved"
        style="width: 100%"
      />
      <p>Widget and private API share this allowance. Trial and paid periods are tracked separately.</p>
    </section>
    <section
      v-if="subscription?.access_kind === 'paid' && subscription.status === 'active' && canPurchase"
      class="panel settings-panel plan-change-panel"
    >
      <h2 id="plan-change-preview">Change plan</h2>
      <p>Compare your options and review the price before making a change.</p>
      <div class="plan-change-controls">
        <div class="field">
          <label for="change-plan">New plan</label
          ><SearchSelect
            id="change-plan"
            v-model="selectedPlan"
            :disabled="previewLoading || purchase.processing"
          >
            <option value="" disabled>Choose plan</option>
            <option
              v-for="plan in plans.filter(
                (p) => p.product.id === plans.find((p) => p.id === subscription?.plan_id)?.product.id,
              )"
              :key="plan.id"
              :value="plan.id"
            >
              {{ plan.name }}
            </option>
          </SearchSelect>
        </div>
        <div class="field">
          <label for="change-interval">Billing interval</label
          ><SearchSelect
            id="change-interval"
            v-model="interval"
            :disabled="previewLoading || purchase.processing"
          >
            <option value="monthly">Monthly</option>
            <option value="yearly">Yearly</option>
          </SearchSelect>
        </div>
        <button
          type="button"
          class="button button-outline"
          :disabled="!selectedPlan || previewLoading || purchase.processing"
          @click="previewChange"
          :aria-busy="previewLoading"
        >
          {{ previewLoading ? 'Preparing preview…' : 'Preview change' }}
        </button>
      </div>
      <p v-if="previewLoading" class="plan-change-loading" role="status">
        Preparing your plan comparison and price…
      </p>
      <PageNotice v-if="previewError" class="notice" role="alert">{{ previewError }}</PageNotice>
      <PlanChangePreview
        v-if="preview"
        :quote="preview"
        :current-name="subscription.plan_name"
        :target-name="plans.find((plan) => plan.id === selectedPlan)?.name || 'Selected plan'"
        :current-limits="subscription.limits"
        :interval="interval"
        :indexed-usage="indexedUsage"
        :used-responses="(usage?.used || 0) + (usage?.reserved || 0)"
        :busy="purchase.processing || previewLoading"
        @confirm="confirmChange"
        @refresh="previewChange"
      />
    </section>
  </div>
  <div
    v-show="!organization || activeTab === 'plans'"
    :id="organization ? 'billing-panel-plans' : undefined"
    :role="organization ? 'tabpanel' : undefined"
    :aria-labelledby="organization ? 'billing-tab-plans' : undefined"
    :tabindex="organization ? 0 : undefined"
    :class="{ 'billing-tab-panel': organization, 'commerce-section-stack': !organization }"
  >
    <section
      v-if="
        organization &&
        website &&
        canPurchase &&
        trialEligible &&
        !trial &&
        !subscription?.period_end &&
        trialOffer
      "
      class="panel settings-panel"
    >
      <div class="section-title">
        <Sparkles :size="22" />
        <h2>Try Standard for {{ trialOffer.duration_days }} days</h2>
      </div>
      <p>
        {{ trialOffer.responses_total }} total responses, {{ trialOffer.indexed_pages }} indexed pages, one
        website and one AI Assistant. Private API access is disabled during trial. No payment is required.
      </p>
      <p v-if="!setup?.verified">
        Verify website ownership first. Your trial time starts only when you activate it.
      </p>
      <FormErrors :errors="trialForm.errors" />
      <div class="button-row">
        <button
          class="button button-primary"
          :disabled="trialForm.processing || !setup?.verified"
          @click="trialForm.post(`${base}/trial`)"
        >
          Start my trial
        </button>
      </div>
    </section>
    <div v-if="organization && website && canPurchase && !hasContract" class="panel billing-plan-options">
      <div class="field">
        <label for="purchase-interval">New purchase billing interval</label
        ><SearchSelect id="purchase-interval" v-model="purchase.billing_interval">
          <option value="monthly">Monthly</option>
          <option value="yearly">Yearly (requires published price)</option>
        </SearchSelect>
      </div>
      <div class="field">
        <label for="purchase-promotion">Optional promotion code</label
        ><input id="purchase-promotion" v-model="purchase.promotion" maxlength="40" />
      </div>
    </div>
    <section
      v-for="group in planGroups"
      :key="group.product.id"
      class="product-plan-group"
      :aria-label="`${group.product.name} plans`"
    >
      <div class="product-plan-heading">
        <div>
          <p class="eyebrow">PRODUCT PLANS</p>
          <h2>{{ group.product.name }}</h2>
        </div>
        <p>One purchase covers one website. Choose the allowance that fits.</p>
      </div>
      <div class="plan-grid">
        <PlanCard
          v-for="plan in group.plans"
          :key="plan.id"
          :plan="plan"
          :current="isCurrentPlan(plan)"
          :administration="!organization"
        >
          <p v-if="purchase.billing_interval === 'yearly' && organization">
            Yearly price: {{ money(plan.yearly_price_minor ?? null, plan.currency) }}
          </p>
          <div class="button-row">
            <button
              v-if="organization && website && canPurchase && canUpgrade(plan)"
              class="button button-primary"
              @click="openUpgrade(plan)"
            >
              Upgrade plan
            </button>
            <button
              v-else-if="organization && website && canPurchase && !hasContract"
              class="button button-primary"
              :disabled="
                purchase.processing ||
                !canPurchasePlan(plan) ||
                (purchase.billing_interval === 'yearly' && plan.yearly_price_minor == null) ||
                !!(
                  subscription?.access_kind === 'paid' &&
                  subscription.period_end &&
                  new Date(subscription.period_end).getTime() > Date.now()
                )
              "
              @click="buy(plan.id)"
            >
              Request {{ purchase.billing_interval }} purchase
            </button>
            <p v-else-if="organization && website && canPurchase && hasContract" class="plan-billing-note">
              {{ isCurrentPlan(plan) ? 'Your current plan' : 'Review available changes in Overview.' }}
            </p>
            <Link
              v-else-if="organization && !website && !websites.length && canRegisterWebsite"
              :href="`/organizations/${organization.id}/products/ai-assistant`"
              class="button button-outline"
              >Register website to purchase</Link
            >
            <a
              v-else-if="organization && !website && websites.length"
              href="#billing-context"
              class="button button-outline"
              >Choose website</a
            >
            <p v-else-if="organization" class="plan-billing-note">
              Ask your organization administrator to manage purchases.
            </p>
            <button
              v-if="canManagePlans"
              class="action-icon"
              :aria-label="`Edit ${plan.name}`"
              title="Configure new terms"
              @click="edit(plan)"
            >
              <Pencil :size="18" aria-hidden="true" />
            </button>
          </div>
        </PlanCard>
      </div>
    </section>
    <PageNotice v-if="!plans.length" class="notice">No product plans are currently available.</PageNotice>
    <section v-if="canManagePlans && terms.id" class="panel settings-panel">
      <h2>Publish updated terms · {{ plans.find((plan) => plan.id === terms.id)?.name }}</h2>
      <p>
        Existing customers retain contracted terms. Enter the monthly price with up to two decimal places.
      </p>
      <Link href="/user/confirm-password" class="small-link">Confirm password before changes</Link>
      <form @submit.prevent="terms.patch(`/administration/commerce/plans/${terms.id}`)">
        <div class="guide-grid">
          <div class="field">
            <label for="responses">Monthly responses</label
            ><input id="responses" v-model.number="terms.monthly_responses" type="number" min="0" required />
          </div>
          <div class="field">
            <label for="pages">Indexed pages</label
            ><input id="pages" v-model.number="terms.indexed_pages" type="number" min="0" required />
          </div>
          <div class="field">
            <label for="price">Monthly price</label
            ><input
              id="price"
              :value="terms.price_amount"
              @input="terms.price_amount = ($event.target as HTMLInputElement).value"
              @blur="terms.price_amount = formatPlanPrice(terms.price_amount)"
              type="number"
              inputmode="decimal"
              min="0"
              max="1000000"
              step="0.01"
              :aria-invalid="!!terms.errors.price_amount"
              :aria-describedby="terms.errors.price_amount ? 'price-error' : undefined"
            />
            <PageNotice v-if="terms.errors.price_amount" id="price-error" class="field-error" role="alert">
              {{ terms.errors.price_amount }}
            </PageNotice>
          </div>
          <div class="field">
            <label for="yearly-price">Yearly price (leave blank to disable yearly purchases)</label
            ><input
              id="yearly-price"
              v-model="terms.yearly_price_amount"
              @blur="terms.yearly_price_amount = formatPlanPrice(terms.yearly_price_amount)"
              inputmode="decimal"
              type="number"
              min="0"
              max="1000000"
              step="0.01"
              :aria-invalid="!!terms.errors.yearly_price_amount"
              :aria-describedby="terms.errors.yearly_price_amount ? 'yearly-price-error' : undefined"
            />
            <PageNotice
              v-if="terms.errors.yearly_price_amount"
              id="yearly-price-error"
              class="field-error"
              role="alert"
            >
              {{ terms.errors.yearly_price_amount }}
            </PageNotice>
          </div>
          <div class="field">
            <label for="currency">Currency</label
            ><input
              id="currency"
              v-model="terms.currency"
              maxlength="3"
              pattern="[A-Z]{3}"
              :aria-invalid="!!terms.errors.currency"
              :aria-describedby="terms.errors.currency ? 'currency-error' : undefined"
            />
            <PageNotice v-if="terms.errors.currency" id="currency-error" class="field-error" role="alert">
              {{ terms.errors.currency }}
            </PageNotice>
          </div>
        </div>
        <div class="feature-checkboxes">
          <label><input v-model="terms.is_active" type="checkbox" /> Active lifecycle</label
          ><label><input v-model="terms.is_public" type="checkbox" /> Publicly visible</label
          ><label><input v-model="terms.is_purchasable" type="checkbox" /> Accept purchases</label>
        </div>
        <FormErrors
          :errors="
            Object.fromEntries(
              Object.entries(terms.errors).filter(([key]) => !['price_amount', 'currency'].includes(key)),
            )
          "
        />
        <div class="button-row">
          <button class="button button-primary" :disabled="terms.processing">
            {{ terms.processing ? 'Publishing…' : 'Publish updated terms' }}
          </button>
        </div>
      </form>
    </section>
  </div>
  <div
    v-show="!organization || activeTab === 'history'"
    :id="organization ? 'billing-panel-history' : undefined"
    :role="organization ? 'tabpanel' : undefined"
    :aria-labelledby="organization ? 'billing-tab-history' : undefined"
    :tabindex="organization ? 0 : undefined"
    :class="{ 'billing-tab-panel': organization, 'commerce-section-stack': !organization }"
  >
    <section v-if="invoices?.length" class="panel settings-panel">
      <h2>Invoices and payment history</h2>
      <div class="table-scroll">
        <table class="resource-table">
          <thead>
            <tr>
              <th>Invoice</th>
              <th>Status</th>
              <th>Total</th>
              <th>Paid</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="invoice in invoices" :key="invoice.id">
              <td>
                <a
                  v-if="organization"
                  :href="`${base}/invoices/${invoice.id}`"
                  target="_blank"
                  rel="noopener"
                  :title="invoice.id"
                  >{{ shortReference(invoice.id) }}</a
                ><span v-else>{{ invoice.id }}</span>
              </td>
              <td>{{ invoice.status }}</td>
              <td>{{ money(invoice.total_minor, invoice.currency) }}</td>
              <td>
                {{
                  invoice.paid_at ? new Date(invoice.paid_at).toLocaleString() : 'Awaiting verified payment'
                }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
    <section v-if="!organization || (website && purchases.data.length > 0)" class="panel settings-panel">
      <div class="section-title">
        <CreditCard :size="22" />
        <h2>Purchase requests</h2>
      </div>
      <div class="table-scroll">
        <table class="resource-table billing-purchase-table">
          <thead>
            <tr>
              <th>Request</th>
              <th>Status</th>
              <th>Quoted total</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in purchases.data" :key="item.id">
              <td>
                {{ organization ? shortReference(item.id) : item.id
                }}<small v-if="item.billing_snapshot?.monthly_upgrade" class="access-secondary"
                  >Plan upgrade · {{ item.billing_snapshot.plan_name }}</small
                ><small v-if="!organization" class="access-secondary">{{ item.organization_id }}</small>
              </td>
              <td>
                {{ readableLabel(item.state)
                }}<small v-if="item.expires_at" class="access-secondary"
                  >Request expires {{ new Date(item.expires_at).toLocaleString() }}</small
                ><button
                  v-if="
                    organization &&
                    canPurchase &&
                    ['pending_payment', 'information_required'].includes(item.state)
                  "
                  class="small-link"
                  @click="cancel(item.id)"
                >
                  Cancel request
                </button>
              </td>
              <td>{{ money(item.total_minor, item.currency) }}</td>
              <td>
                <div class="button-row button-row--inline">
                  <ActionIcon
                    :action="{
                      label: 'View purchase',
                      icon: 'eye',
                      href: `${organization ? `/organizations/${organization.id}` : '/administration'}/manage/purchases/${item.id}`,
                    }"
                    :back="page.url"
                    :context="item.id"
                  />
                  <button
                    v-if="
                      organization &&
                      canPurchase &&
                      ['pending_payment', 'information_required'].includes(item.state) &&
                      item.total_minor > 0
                    "
                    type="button"
                    class="button button-primary"
                    @click="showPayment(item)"
                  >
                    Submit evidence</button
                  ><button
                    v-if="
                      organization &&
                      canPurchase &&
                      item.billing_snapshot?.monthly_upgrade &&
                      item.total_minor === 0 &&
                      item.state === 'information_required'
                    "
                    class="button button-primary"
                    :disabled="resubmission.processing"
                    @click="resubmission.post(`${base}/purchases/${item.id}/payment`)"
                  >
                    Resubmit for review</button
                  ><button
                    v-if="canReview && ['pending_verification', 'under_review'].includes(item.state)"
                    class="small-link"
                    @click="
                      review.purchase_id = item.id;
                      review.amount = planPriceFromMinor(item.total_minor);
                      review.currency = item.currency;
                    "
                  >
                    Review payment
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="!purchases.data.length">No purchase requests.</p>
      </div>
      <nav class="button-row" aria-label="Purchase pages">
        <Link v-if="purchases.prev_page_url" :href="historyUrl(purchases.prev_page_url)">Previous</Link
        ><Link v-if="purchases.next_page_url" :href="historyUrl(purchases.next_page_url)">Next</Link>
      </nav>
    </section>
    <section v-if="selectedPayment" id="payment-evidence" class="panel settings-panel">
      <h2>Submit payment information</h2>
      <p>
        A reference or image does not activate paid access. Cloud reviewers must verify the real transaction.
      </p>
      <form
        @submit.prevent="
          payment.post(`${base}/purchases/${payment.purchase_id}/payment`, { forceFormData: true })
        "
      >
        <div class="field">
          <label for="payment-method">Payment method</label
          ><input id="payment-method" v-model="payment.method" maxlength="40" required />
        </div>
        <div class="field">
          <label for="payment-reference">Your reference</label
          ><input id="payment-reference" v-model="payment.reference" maxlength="160" required />
        </div>
        <div class="field">
          <label for="evidence">Optional evidence image (2 MB)</label
          ><input
            id="evidence"
            type="file"
            accept="image/png,image/jpeg,image/webp"
            @change="payment.evidence = ($event.target as HTMLInputElement).files?.[0] || null"
          />
        </div>
        <FormErrors :errors="payment.errors" />
        <div class="button-row">
          <button class="button button-primary" :disabled="payment.processing">
            Submit for verification
          </button>
        </div>
      </form>
    </section>
    <section v-if="entitlementHistory.length" class="panel settings-panel">
      <h2>{{ organization ? 'Allowance adjustments' : 'Entitlement history' }}</h2>
      <article v-for="entry in entitlementHistory" :key="entry.id" class="resource-row">
        <strong>{{ entry.feature }} · {{ entry.value }}</strong>
        <p>{{ entry.reason }}</p>
        <p>
          Ends {{ new Date(entry.ends_at).toLocaleString() }} ·
          {{ entry.revoked_at ? 'Revoked' : 'Recorded' }}
        </p>
      </article>
    </section>
    <section
      v-if="organization && !invoices?.length && !purchases.data.length && !entitlementHistory.length"
      class="panel billing-empty-state"
    >
      <CreditCard :size="28" aria-hidden="true" />
      <h2>No billing activity yet</h2>
      <p>
        {{
          website
            ? 'Invoices and purchase requests will appear here when you start a subscription.'
            : 'Choose or register a website to view its billing history.'
        }}
      </p>
      <button type="button" class="button button-outline" @click="showTab('plans')">Browse plans</button>
    </section>
    <section v-if="canReview && review.purchase_id" class="panel settings-panel">
      <h2>Review trusted payment</h2>
      <Link href="/user/confirm-password" class="small-link">Confirm password before review</Link>
      <form @submit.prevent="review.post(`/administration/commerce/purchases/${review.purchase_id}/review`)">
        <div class="field">
          <label for="decision">Decision</label
          ><SearchSelect id="decision" v-model="review.decision">
            <option value="under_review">Under review</option>
            <option value="information_required">Request more information</option>
            <option value="rejected">Reject</option>
            <option value="approved">Approve verified payment</option>
          </SearchSelect>
        </div>
        <div class="field">
          <label for="reason">Review reason</label
          ><textarea id="reason" v-model="review.reason" minlength="10" maxlength="500" required />
        </div>
        <p v-if="zeroReview">
          This upgrade has no payment due. Approval does not create a payment transaction.
        </p>
        <template v-if="review.decision === 'approved' && !zeroReview"
          ><div class="field">
            <label for="trusted-method">Confirmed method</label
            ><input id="trusted-method" v-model="review.method" required />
          </div>
          <div class="field">
            <label for="external-identity">Trusted external transaction identity</label
            ><input id="external-identity" v-model="review.external_identity" required />
          </div>
          <div class="guide-grid">
            <div class="field">
              <label for="confirmed-amount">Verified amount</label
              ><input
                id="confirmed-amount"
                v-model="review.amount"
                @blur="review.amount = formatPlanPrice(review.amount)"
                inputmode="decimal"
                step="0.01"
                max="1000000"
                aria-describedby="verified-amount-help"
                type="number"
                min="0"
                required
              />
              <p id="verified-amount-help" class="field-hint">
                Expected payment:
                {{
                  money(
                    purchases.data.find((item) => item.id === review.purchase_id)?.total_minor ?? null,
                    review.currency,
                  )
                }}
                {{ review.currency }}. Enter 5 for 5.00.
              </p>
            </div>
            <div class="field">
              <label for="confirmed-currency">Confirmed currency</label
              ><input id="confirmed-currency" v-model="review.currency" pattern="[A-Z]{3}" required />
            </div>
          </div>
          <label
            ><input v-model="review.trusted_source_confirmed" type="checkbox" required /> I checked a trusted
            transaction source independently of the uploaded evidence.</label
          ></template
        ><FormErrors :errors="review.errors" />
        <div class="button-row">
          <button class="button button-primary" :disabled="review.processing">Record decision</button>
        </div>
      </form>
    </section>
  </div>
  <section v-if="canGrant" class="panel settings-panel">
    <h2>Authorized complimentary access</h2>
    <p>
      Use for an explicitly approved internal/customer waiver. This creates an access period and audit record
      without inventing a payment.
    </p>
    <form @submit.prevent="grant.post('/administration/commerce/complimentary')">
      <div class="field">
        <label for="grant-org">Organization</label
        ><SearchSelect id="grant-org" v-model="grant.organization_id" required>
          <option value="" disabled>Select</option>
          <option v-for="org in organizations" :key="org.id" :value="org.id">{{ org.name }}</option>
        </SearchSelect>
      </div>
      <div class="field">
        <label for="grant-website">Website</label
        ><SearchSelect id="grant-website" v-model="grant.website_id" required
          ><option value="" disabled>Choose website</option>
          <option
            v-for="site in grantWebsites.filter((item) => item.organization_id === grant.organization_id)"
            :key="site.id"
            :value="site.id"
          >
            {{ site.name }}
          </option></SearchSelect
        >
      </div>
      <div class="field">
        <label for="grant-plan">Plan</label
        ><SearchSelect id="grant-plan" v-model="grant.plan_id" required>
          <option value="" disabled>Select</option>
          <option v-for="plan in plans.filter((entry) => entry.is_active)" :key="plan.id" :value="plan.id">
            {{ plan.name }}
          </option>
        </SearchSelect>
      </div>
      <div class="field">
        <label for="grant-reason">Approval reason</label
        ><textarea id="grant-reason" v-model="grant.reason" minlength="10" maxlength="500" required />
      </div>
      <FormErrors :errors="grant.errors" />
      <div class="button-row">
        <button class="button button-primary" :disabled="grant.processing">Grant one monthly period</button>
      </div>
    </form>
  </section>
</template>
