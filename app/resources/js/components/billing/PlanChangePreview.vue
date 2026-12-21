<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { ArrowRight, CalendarDays, Clock3, ShieldCheck } from 'lucide-vue-next';
import { formatMoney } from '@/lib/catalog';
import type { PlanChangeQuote } from '@/lib/billing';

const props = defineProps<{
  quote: PlanChangeQuote;
  currentName: string;
  targetName: string;
  currentLimits: Record<string, number | boolean> | null;
  interval: string;
  indexedUsage?: number | null;
  usedResponses: number;
  busy: boolean;
}>();
const emit = defineEmits<{ confirm: []; refresh: [] }>();
const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
  timer = setInterval(() => {
    now.value = Date.now();
  }, 1000);
});
onBeforeUnmount(() => clearInterval(timer));
const expired = computed(
  () => !!props.quote.expires_at && new Date(props.quote.expires_at).getTime() <= now.value,
);
const confirmationLabel = computed(() =>
  props.busy
    ? 'Submitting…'
    : props.quote.scheduled
      ? 'Confirm scheduled change'
      : props.quote.monthly_upgrade
        ? 'Confirm upgrade request'
        : 'Confirm plan change',
);
const billingPeriod = computed(() => (props.interval === 'yearly' ? 'year' : 'month'));
const number = (value: number | boolean | undefined) =>
  typeof value === 'number' ? value.toLocaleString() : '—';
const date = (value: string) =>
  new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(
    new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z'),
  );
const exceedsPages = computed(
  () => props.indexedUsage != null && props.indexedUsage > Number(props.quote.limits.indexed_pages),
);
const exceedsResponses = computed(() => Number(props.quote.limits.monthly_responses) < props.usedResponses);
const rows = computed(() => [
  {
    label: props.quote.monthly_upgrade ? 'Responses this cycle' : 'Responses per month',
    key: 'monthly_responses',
  },
  { label: 'Indexed pages', key: 'indexed_pages' },
]);
</script>
<template>
  <section class="plan-change-quote" aria-labelledby="quote-title">
    <header class="quote-heading">
      <div>
        <p class="eyebrow">YOUR PLAN CHANGE</p>
        <h3 id="quote-title">Review your change</h3>
      </div>
      <span class="quote-status"
        ><Clock3 v-if="quote.scheduled" :size="14" /><ShieldCheck v-else :size="14" />{{
          quote.scheduled ? 'At next renewal' : 'Approval required'
        }}</span
      >
    </header>
    <div class="quote-body">
      <div class="quote-details">
        <div class="quote-plan-path" aria-label="Plan comparison">
          <div>
            <span>Current plan</span><strong>{{ currentName }}</strong>
          </div>
          <ArrowRight :size="20" aria-hidden="true" />
          <div>
            <span>Selected plan</span><strong>{{ targetName }}</strong>
          </div>
        </div>
        <table class="quote-comparison">
          <caption class="sr-only">
            Current and selected plan allowances
          </caption>
          <thead>
            <tr>
              <th scope="col">Allowance</th>
              <th scope="col">Current</th>
              <th scope="col">Selected</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in rows" :key="row.key">
              <th scope="row">{{ row.label }}</th>
              <td>{{ number(currentLimits?.[row.key]) }}</td>
              <td>{{ number(quote.limits[row.key]) }}</td>
            </tr>
          </tbody>
        </table>
        <p v-if="quote.monthly_upgrade" class="quote-extra">
          {{ number(quote.additional_responses) }} additional responses for the rest of this cycle. Existing
          usage is retained.
        </p>
        <dl class="quote-dates">
          <div>
            <dt><CalendarDays :size="14" />Effective</dt>
            <dd>{{ quote.scheduled ? date(quote.coverage_start) : 'After approval' }}</dd>
          </div>
          <div>
            <dt><CalendarDays :size="14" />{{ quote.scheduled ? 'Following renewal' : 'Renewal date' }}</dt>
            <dd>{{ date(quote.coverage_end) }}</dd>
          </div>
        </dl>
      </div>
      <div class="quote-payment">
        <p class="quote-payment-label">{{ quote.scheduled ? 'Due at next renewal' : 'Amount due' }}</p>
        <strong class="quote-total">{{ formatMoney(quote.total_minor, quote.currency) }}</strong>
        <span class="quote-currency"
          >{{ quote.currency }} · {{ quote.scheduled ? 'Scheduled change' : 'One-time adjustment' }}</span
        >
        <dl class="quote-breakdown">
          <div>
            <dt>{{ quote.scheduled ? 'Plan price' : 'Plan charge' }}</dt>
            <dd>{{ formatMoney(quote.subtotal_minor, quote.currency) }}</dd>
          </div>
          <div v-if="quote.credit_minor">
            <dt>Unused prepaid credit</dt>
            <dd>−{{ formatMoney(quote.credit_minor, quote.currency) }}</dd>
          </div>
          <div v-if="quote.discount_minor">
            <dt>Discount</dt>
            <dd>−{{ formatMoney(quote.discount_minor, quote.currency) }}</dd>
          </div>
          <div v-if="quote.tax_minor">
            <dt>Tax</dt>
            <dd>{{ formatMoney(quote.tax_minor, quote.currency) }}</dd>
          </div>
        </dl>
        <p class="quote-recurring">
          Then <strong>{{ formatMoney(quote.recurring_minor, quote.currency) }}</strong> /
          {{ billingPeriod }} at renewal.
        </p>
      </div>
    </div>
    <div v-if="exceedsPages || exceedsResponses" class="quote-warnings" role="status">
      <p v-if="exceedsPages">
        Your {{ number(indexedUsage ?? undefined) }} indexed pages exceed the selected allowance. Content is
        retained; disable sources or upgrade to restore serving after this change.
      </p>
      <p v-if="exceedsResponses">
        Current response usage exceeds the selected allowance. Further responses will pause for that usage
        window.
      </p>
    </div>
    <footer class="quote-footer">
      <div class="quote-terms">
        <p v-if="expired" class="quote-expired" role="alert">
          This quote has expired. Refresh it before confirming.
        </p>
        <p v-else-if="quote.expires_at" class="quote-expiry">
          <Clock3 :size="14" />Valid until {{ date(quote.expires_at) }}
        </p>
        <p v-if="quote.scheduled">
          Your current plan and data stay available until the change takes effect. The next period requires
          verified payment.
        </p>
        <p v-else-if="quote.total_minor === 0">
          No payment is due. Admin approval is required; payment evidence is unnecessary.
        </p>
        <p v-else>
          Activate after verified payment and admin approval{{
            quote.monthly_upgrade ? ', before quote expiry' : ''
          }}.
        </p>
        <p v-if="quote.monthly_upgrade">
          Your renewal date stays unchanged. Higher page limits apply after approval. Promotions do not apply.
        </p>
      </div>
      <button
        v-if="expired"
        type="button"
        class="button button-outline"
        :disabled="busy"
        @click="emit('refresh')"
      >
        Refresh quote
      </button>
      <button v-else type="button" class="button button-primary" :disabled="busy" @click="emit('confirm')">
        {{ confirmationLabel }}<ArrowRight :size="16" aria-hidden="true" />
      </button>
    </footer>
  </section>
</template>
<style scoped>
.plan-change-quote {
  margin-top: 24px;
  border: 1px solid var(--border);
  border-radius: 12px;
  overflow: hidden;
  color: var(--text);
}
.quote-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 20px 22px;
  border-bottom: 1px solid var(--border);
}
.quote-heading .eyebrow {
  margin: 0 0 4px;
  color: var(--muted);
  font-size: 10px;
  letter-spacing: 1.2px;
}
.quote-heading h3 {
  margin: 0;
  font-size: 18px;
  line-height: 1.4;
  font-weight: 650;
}
.quote-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 550;
  color: var(--violet);
  background: color-mix(in srgb, var(--violet) 10%, transparent);
  border: 1px solid color-mix(in srgb, var(--violet) 20%, transparent);
  border-radius: 20px;
  padding: 4px 9px;
}
.quote-body {
  display: grid;
  grid-template-columns: minmax(0, 1.5fr) minmax(230px, 1fr);
}
.quote-details {
  padding: 22px;
  min-width: 0;
}
.quote-plan-path {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  align-items: center;
  gap: 14px;
  margin-bottom: 20px;
}
.quote-plan-path span {
  display: block;
  color: var(--muted);
  font-size: 12px;
}
.quote-plan-path strong {
  display: block;
  margin-top: 3px;
  font-size: 17px;
  font-weight: 650;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
.quote-plan-path > svg {
  color: var(--muted);
}
.quote-comparison {
  width: 100%;
  border-collapse: collapse;
  font-size: 14px;
}
.quote-comparison th,
.quote-comparison td {
  text-align: right;
  padding: 10px 0 10px 12px;
  border-bottom: 1px solid var(--border);
  font-variant-numeric: tabular-nums;
}
.quote-comparison th:first-child {
  text-align: left;
  padding-left: 0;
  font-weight: 500;
}
.quote-comparison thead th {
  color: var(--muted);
  font-size: 12px;
  font-weight: 500;
  padding-top: 0;
}
.quote-comparison td:last-child {
  font-weight: 650;
  color: var(--text);
}
.quote-comparison td:not(:last-child) {
  color: var(--muted);
}
.quote-extra {
  margin: 12px 0 0;
  color: var(--mint);
  font-size: 13px;
  line-height: 1.6;
}
.quote-dates {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
  margin: 20px 0 0;
}
.quote-dates dt {
  display: flex;
  align-items: center;
  gap: 6px;
  color: var(--muted);
  font-size: 12px;
}
.quote-dates dd {
  margin: 4px 0 0;
  font-size: 13px;
  font-weight: 550;
  overflow-wrap: anywhere;
}
.quote-payment {
  padding: 22px;
  border-left: 1px solid var(--border);
  background: color-mix(in srgb, var(--surface-soft) 60%, var(--surface));
  min-width: 0;
}
.quote-payment-label {
  color: var(--muted);
  margin: 0 0 4px;
  font-size: 13px;
  font-weight: 550;
}
.quote-total {
  display: block;
  font-size: 34px;
  line-height: 1.25;
  font-weight: 700;
  letter-spacing: -1px;
  overflow-wrap: anywhere;
}
.quote-currency {
  display: block;
  margin-top: 6px;
  color: var(--muted);
  font-size: 12px;
}
.quote-breakdown {
  display: grid;
  gap: 10px;
  margin: 22px 0 0;
  padding-top: 16px;
  border-top: 1px solid var(--border);
  font-size: 13px;
}
.quote-breakdown > div {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  gap: 16px;
}
.quote-breakdown dt {
  color: var(--muted);
}
.quote-breakdown dd {
  margin: 0;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
  font-weight: 550;
}
.quote-recurring {
  margin: 16px 0 0;
  padding-top: 16px;
  border-top: 1px solid var(--border);
  font-size: 12px;
  color: var(--muted);
}
.quote-recurring strong {
  font-weight: 650;
  color: var(--text);
}
.quote-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px 24px;
  padding: 18px 22px;
  border-top: 1px solid var(--border);
}
.quote-terms {
  flex: 1 1 340px;
  min-width: 0;
}
.quote-terms p {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--muted);
}
.quote-terms .quote-expiry {
  display: flex;
  align-items: center;
  gap: 6px;
  color: var(--text);
  font-weight: 550;
  margin: 0 0 6px;
}
.quote-terms .quote-expired {
  color: var(--error);
  font-size: 13px;
  font-weight: 550;
}
.quote-footer .button {
  flex-shrink: 0;
}
.quote-warnings {
  margin: 0 22px 18px;
  padding: 12px 14px;
  border: 1px solid color-mix(in srgb, var(--warning) 30%, var(--border));
  border-radius: 8px;
  color: var(--warning);
  background: color-mix(in srgb, var(--warning) 7%, transparent);
  font-size: 13px;
}
.quote-warnings p {
  margin: 0;
}
.quote-warnings p + p {
  margin-top: 8px;
}
@media (max-width: 760px) {
  .quote-body {
    grid-template-columns: minmax(0, 1fr);
  }
  .quote-payment {
    border-left: 0;
    border-top: 1px solid var(--border);
  }
  .quote-heading,
  .quote-details,
  .quote-payment,
  .quote-footer {
    padding: 18px;
  }
  .quote-warnings {
    margin: 0 18px 18px;
  }
  .quote-footer {
    justify-content: flex-end;
  }
}
@media (max-width: 380px) {
  .quote-dates {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
