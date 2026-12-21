<script setup lang="ts">
import { computed } from 'vue';
import { CalendarDays, CreditCard, Sparkles, ArrowRight } from 'lucide-vue-next';
import TrialCountdown from '@/components/TrialCountdown.vue';
import { formatMoney } from '@/lib/catalog';
import { readableLabel } from '@/lib/management';
import type { BillingSubscription } from '@/lib/billing';

const props = defineProps<{
  subscription: BillingSubscription | null;
  usage: { used: number; reserved: number; response_limit: number } | null;
  indexedUsage?: number | null;
  trial: { state: string; expires_at: string } | null;
  pendingChange?: { effective_at: string } | null;
  requestState: string | null;
  websiteName: string | null;
  websitesCount: number;
  canManage: boolean;
  busy: boolean;
}>();
const emit = defineEmits<{ plans: []; history: []; renew: []; preference: [action: string] }>();
const date = (value: string | null | undefined) =>
  value
    ? new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z').toLocaleDateString(undefined, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
      })
    : 'Not started';
const status = computed(() =>
  props.subscription?.access_kind === 'trial' && props.subscription.status === 'trialing'
    ? 'Trial'
    : readableLabel(props.subscription?.status || ''),
);
const overdue = computed(() =>
  ['past_due', 'expired', 'suspended', 'canceled', 'cancelled'].includes(props.subscription?.status || ''),
);
const expired = computed(
  () => !!props.subscription?.period_end && new Date(props.subscription.period_end).getTime() <= Date.now(),
);
const renewalAllowed = computed(
  () =>
    props.subscription?.access_kind === 'paid' &&
    !props.subscription.cancel_at_period_end &&
    ['active', 'past_due'].includes(props.subscription.status),
);
const pendingPayment = computed(() =>
  ['pending_payment', 'information_required'].includes(props.requestState || ''),
);
</script>
<template>
  <div v-if="requestState" class="billing-request-notice">
    <CreditCard :size="18" aria-hidden="true" />
    <div>
      <strong>{{
        pendingPayment ? 'Payment action required' : 'Payment submitted — awaiting verification'
      }}</strong>
      <p>
        {{
          pendingPayment
            ? 'Open billing history to submit payment evidence or review the latest notes.'
            : 'Your payment is awaiting verification. Please do not submit another purchase. Existing access continues only until its current expiry date.'
        }}
      </p>
    </div>
    <button class="button button-outline" type="button" @click="emit('history')">
      View request<ArrowRight :size="15" />
    </button>
  </div>
  <div
    v-if="subscription"
    class="billing-overview-grid"
    :class="{ 'billing-overview-grid--single': !usage || !subscription.limits }"
  >
    <section class="panel billing-summary-card" aria-labelledby="current-subscription-title">
      <header>
        <div>
          <p class="eyebrow">CURRENT SUBSCRIPTION</p>
          <h2 id="current-subscription-title">{{ subscription.plan_name }}</h2>
        </div>
        <span class="billing-status" :class="{ 'billing-status--attention': overdue }">{{ status }}</span>
      </header>
      <p class="billing-summary-price">
        <strong>{{ formatMoney(subscription.price_minor ?? null, subscription.currency) }}</strong
        ><span>/ {{ subscription.billing_interval === 'yearly' ? 'year' : 'month' }}</span
        ><span class="billing-access-kind">{{
          subscription.access_kind === 'trial'
            ? 'Trial access'
            : readableLabel(subscription.access_kind) + ' access'
        }}</span>
      </p>
      <dl class="billing-summary-facts">
        <div>
          <dt>
            <CalendarDays :size="14" />{{
              subscription.cancel_at_period_end || subscription.access_kind === 'trial'
                ? 'Access ends'
                : 'Renewal date'
            }}
          </dt>
          <dd>{{ date(subscription.period_end) }}</dd>
        </div>
        <div>
          <dt>Payment</dt>
          <dd>
            {{
              subscription.access_kind === 'trial' ? 'No payment required for trial' : 'Manual verification'
            }}
          </dd>
        </div>
      </dl>
      <p v-if="subscription.paid_through" class="billing-summary-note">
        Paid through {{ date(subscription.paid_through) }}.
      </p>
      <p v-if="subscription.grace_ends_at" class="notice notice--warning">
        Payment is overdue. Dashboard and payment access remain available until
        {{ date(subscription.grace_ends_at) }}.
      </p>
      <p v-if="subscription.cancel_at_period_end" class="notice notice--warning">
        Cancellation is scheduled after your prepaid coverage ends.
      </p>
      <p v-if="pendingChange" class="notice">
        Your plan change is scheduled for {{ date(pendingChange.effective_at) }}. The new period requires
        verified payment.
      </p>
      <p v-if="expired" class="notice notice--warning">
        Product access has expired. Your organization and saved configuration remain available.
      </p>
      <TrialCountdown v-if="trial && subscription.access_kind === 'trial'" :expires-at="trial.expires_at" />
      <div v-if="canManage" class="button-row billing-summary-actions">
        <button
          v-if="subscription.access_kind === 'trial'"
          class="button button-primary"
          :disabled="busy"
          @click="emit('plans')"
        >
          Upgrade to a paid plan
        </button>
        <button v-if="renewalAllowed" class="button button-primary" :disabled="busy" @click="emit('renew')">
          Renew coverage
        </button>
        <button
          v-if="!subscription.cancel_at_period_end"
          class="button button-outline"
          :disabled="busy"
          @click="emit('preference', 'cancel')"
        >
          Cancel at period end
        </button>
        <button
          v-else-if="subscription.status === 'active'"
          class="button button-outline"
          :disabled="busy"
          @click="emit('preference', 'resume')"
        >
          Keep subscription
        </button>
        <button
          v-if="pendingChange"
          class="button button-outline"
          :disabled="busy"
          @click="emit('preference', 'cancel_change')"
        >
          Cancel scheduled change
        </button>
      </div>
    </section>
    <section
      v-if="usage && subscription.limits"
      class="panel billing-summary-card"
      aria-labelledby="billing-usage-title"
    >
      <header>
        <div>
          <p class="eyebrow">WEBSITE ALLOWANCES</p>
          <h2 id="billing-usage-title">Usage this cycle</h2>
        </div>
      </header>
      <div class="billing-usage-metric">
        <label for="billing-response-usage">Responses</label>
        <p>
          <strong>{{ usage.used.toLocaleString() }}</strong
          ><span>/ {{ Number(subscription.limits.monthly_responses).toLocaleString() }}</span>
        </p>
        <progress
          id="billing-response-usage"
          :max="Math.max(1, Number(subscription.limits.monthly_responses))"
          :value="usage.used + usage.reserved"
        /><small
          >{{ usage.reserved ? `${usage.reserved} reserved · ` : '' }}Shared by the website widget and private
          API.</small
        >
      </div>
      <div v-if="indexedUsage != null" class="billing-usage-metric">
        <label for="billing-page-usage">Indexed pages</label>
        <p>
          <strong>{{ indexedUsage.toLocaleString() }}</strong
          ><span>/ {{ Number(subscription.limits.indexed_pages).toLocaleString() }}</span>
        </p>
        <progress
          id="billing-page-usage"
          :max="Math.max(1, Number(subscription.limits.indexed_pages))"
          :value="indexedUsage"
        />
      </div>
      <p v-else class="billing-summary-note">
        Indexed page allowance: {{ Number(subscription.limits.indexed_pages).toLocaleString() }}.
      </p>
      <button class="button button-outline" @click="emit('plans')">
        Compare plans<ArrowRight :size="15" />
      </button>
    </section>
  </div>
  <section v-else class="panel billing-empty-state">
    <span class="billing-empty-icon"><Sparkles :size="24" aria-hidden="true" /></span>
    <h2>
      {{
        !websitesCount
          ? 'Your billing workspace starts here'
          : !websiteName
            ? 'Choose a website'
            : requestState
              ? 'Your subscription request is in progress'
              : 'Choose a plan to get started'
      }}
    </h2>
    <p>
      {{
        !websitesCount
          ? 'Register a website to activate a subscription. You can compare plans at any time.'
          : !websiteName
            ? 'Select a website above to view its subscription, usage and payments.'
            : 'Compare plans for ' + websiteName + ', start an eligible trial or request a subscription.'
      }}
    </p>
    <button class="button button-primary" @click="emit('plans')">
      Browse plans<ArrowRight :size="16" />
    </button>
  </section>
</template>
