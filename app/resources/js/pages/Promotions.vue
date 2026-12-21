<script setup lang="ts">
import SearchSelect from '@/components/SearchSelect.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
import { formatMoney } from '@/lib/catalog';
import { formatPlanPrice } from '@/lib/planPrice';
defineProps<{
  campaigns: {
    data: {
      id: string;
      name: string;
      type: string;
      value: number;
      currency: string | null;
      is_active: boolean;
      ends_at: string;
      redemptions: number;
      max_redemptions: number;
      plans: string[];
    }[];
    prev_page_url: string | null;
    next_page_url: string | null;
  };
  plans: { id: string; name: string; is_active: boolean }[];
  organizations: { id: string; name: string }[];
}>();
const form = useForm({
  duration: 'once',
  duration_months: null as number | null,
  name: '',
  type: 'percentage',
  value: null as number | null,
  amount: '',
  currency: '',
  starts_at: '',
  ends_at: '',
  max_redemptions: 1,
  per_organization_limit: 1,
  is_active: false,
  code: '',
  plan_ids: [] as string[],
  organization_ids: [] as string[],
});
function submit() {
  form
    .transform((data) => {
      const { amount, value, ...common } = data;
      return {
        ...common,
        ...(data.type === 'fixed' ? { amount } : { value }),
        currency: data.currency || null,
        starts_at: new Date(data.starts_at).toISOString(),
        ends_at: new Date(data.ends_at).toISOString(),
      };
    })
    .post('/administration/promotions', { onSuccess: () => form.reset() });
}
const status = useForm({ active: false });
function toggle(id: string, active: boolean) {
  if (window.confirm('Change availability for future purchases? Existing quoted amounts stay unchanged.')) {
    status.active = active;
    status.patch(`/administration/promotions/${id}`);
  }
}
</script>
<template>
  <Head title="Promotions" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">PRICING CAMPAIGNS</p>
      <h1>Offers with clear limits.</h1>
      <p>One discount per purchase. Promotions affect price, never product permissions or quotas.</p>
    </div>
  </div>
  <div class="organization-grid">
    <section class="panel settings-panel">
      <h2>Campaigns</h2>
      <p>
        Recurring discounts use the purchased terms for eligible renewal plans, until campaign expiry or the
        configured month limit. Adjustment invoices are excluded.
      </p>
      <fieldset>
        <legend>Eligible organizations (leave empty for all)</legend>
        <label v-for="org in organizations" :key="org.id"
          ><input v-model="form.organization_ids" type="checkbox" :value="org.id" /> {{ org.name }}</label
        >
      </fieldset>
      <FormErrors :errors="status.errors" />
      <article v-for="campaign in campaigns.data" :key="campaign.id" class="access-audit">
        <h2>{{ campaign.name }}</h2>
        <p>
          {{
            campaign.type === 'percentage'
              ? `${campaign.value}%`
              : formatMoney(campaign.value, campaign.currency)
          }}
          · {{ campaign.redemptions }}/{{ campaign.max_redemptions }} redemptions
        </p>
        <p>{{ campaign.plans.join(', ') }} · expires {{ new Date(campaign.ends_at).toLocaleString() }}</p>
        <button
          class="small-link"
          :disabled="status.processing"
          @click="toggle(campaign.id, !campaign.is_active)"
        >
          {{ campaign.is_active ? 'Deactivate' : 'Activate' }}
        </button>
      </article>
      <p v-if="!campaigns.data.length">No campaigns configured.</p>
      <Link v-if="campaigns.prev_page_url" :href="campaigns.prev_page_url">Previous</Link
      ><Link v-if="campaigns.next_page_url" :href="campaigns.next_page_url">Next</Link>
    </section>
    <section class="panel settings-panel">
      <h2>Create campaign</h2>
      <Link href="/user/confirm-password" class="small-link">Confirm password before saving</Link>
      <form @submit.prevent="submit">
        <div class="field">
          <label for="discount-duration">Discount duration</label
          ><select id="discount-duration" v-model="form.duration">
            <option value="once">First payment only</option>
            <option value="recurring">Recurring until expiration</option>
          </select>
        </div>
        <div v-if="form.duration === 'recurring'" class="field">
          <label for="discount-months">Maximum months (optional)</label
          ><input
            id="discount-months"
            v-model.number="form.duration_months"
            type="number"
            min="1"
            max="120"
          />
        </div>
        <div class="field">
          <label for="campaign-name">Name</label
          ><input id="campaign-name" v-model="form.name" maxlength="100" required />
        </div>
        <div class="field">
          <label for="campaign-code">Coupon code</label
          ><input id="campaign-code" v-model="form.code" pattern="[A-Z0-9_-]{3,40}" required />
        </div>
        <div class="guide-grid">
          <div class="field">
            <label for="campaign-type">Discount</label
            ><SearchSelect id="campaign-type" v-model="form.type">
              <option value="percentage">Percentage</option>
              <option value="fixed">Fixed amount</option>
            </SearchSelect>
          </div>
          <div v-if="form.type === 'percentage'" class="field">
            <label for="campaign-value">Discount percentage</label
            ><input
              id="campaign-value"
              v-model.number="form.value"
              type="number"
              min="1"
              max="100"
              required
            />
          </div>
          <div v-else class="field">
            <label for="campaign-amount">Discount amount</label
            ><input
              id="campaign-amount"
              v-model="form.amount"
              @blur="form.amount = formatPlanPrice(form.amount)"
              type="number"
              inputmode="decimal"
              min="0.01"
              max="1000000"
              step="0.01"
              required
            />
          </div>
          <div class="field">
            <label for="campaign-currency">Currency (fixed discounts)</label
            ><input
              id="campaign-currency"
              v-model="form.currency"
              pattern="[A-Z]{3}"
              :required="form.type === 'fixed'"
            />
          </div>
        </div>
        <div class="guide-grid">
          <div class="field">
            <label for="campaign-start">Starts (your local time)</label
            ><input id="campaign-start" v-model="form.starts_at" type="datetime-local" required />
          </div>
          <div class="field">
            <label for="campaign-end">Ends (your local time)</label
            ><input id="campaign-end" v-model="form.ends_at" type="datetime-local" required />
          </div>
          <div class="field">
            <label for="campaign-limit">Total redemption limit</label
            ><input
              id="campaign-limit"
              v-model.number="form.max_redemptions"
              type="number"
              min="1"
              required
            />
          </div>
          <div class="field">
            <label for="organization-limit">Per organization</label
            ><input
              id="organization-limit"
              v-model.number="form.per_organization_limit"
              type="number"
              min="1"
              required
            />
          </div>
        </div>
        <fieldset class="access-permissions">
          <legend>Eligible plans</legend>
          <label v-for="plan in plans" :key="plan.id"
            ><input v-model="form.plan_ids" type="checkbox" :value="plan.id" /> {{ plan.name }}</label
          >
        </fieldset>
        <label><input v-model="form.is_active" type="checkbox" /> Active campaign</label
        ><FormErrors :errors="form.errors" />
        <div class="button-row">
          <button class="button button-primary" :disabled="form.processing">Create campaign</button>
        </div>
      </form>
    </section>
  </div>
</template>
