<script setup lang="ts">
import { Ban } from 'lucide-vue-next';
import SearchSelect from '@/components/SearchSelect.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
interface Campaign {
  id: string;
  code: string;
  is_active: boolean;
  duration_days: number;
  responses_total: number;
  indexed_pages: number;
}
const props = defineProps<{
  canSuspend: boolean;
  canOverride: boolean;
  canTrials: boolean;
  websites: { id: string; name: string; organization_id: string }[];
  organizations: {
    id: string;
    name: string;
    subscriptions: {
      id: string;
      website: string | null;
      status: string;
      access_kind: string;
      period_end: string | null;
      limits: Record<string, number | boolean> | null;
    }[];
  }[];
  campaigns: Campaign[];
  overrides: {
    data: {
      id: string;
      organization: string;
      feature: string;
      value: number;
      reason: string;
      ends_at: string;
      revoked_at: string | null;
      events: {
        id: string;
        action: string;
        reason: string;
        actor: string | null;
        created_at: string;
      }[];
    }[];
    next_page_url: string | null;
    prev_page_url: string | null;
  } | null;
}>();
const state = useForm({ subscription_id: '', active: true, reason: '' });
function subscriptionState(id: string, subscriptionId: string, active: boolean) {
  const reason = window.prompt('Reason for this access change (at least 10 characters)');
  if (!reason) return;
  state.subscription_id = subscriptionId;
  state.active = active;
  state.reason = reason;
  state.post(`/administration/commerce/organizations/${id}/status`);
}
const form = useForm({
  organization_id: '',
  website_id: '',
  feature: 'chatbot.monthly_responses',
  value: 1000,
  reason: '',
  ends_at: '',
});
const campaign = useForm({ is_active: true, duration_days: 7, responses_total: 100, indexed_pages: 10 });
const revoke = useForm({ reason: '' });
function saveCampaign(row: Campaign) {
  Object.assign(campaign, row);
  campaign.patch(`/administration/product-access/campaigns/${row.id}`);
}
function remove(id: string) {
  const reason = window.prompt('Reason for revoking this override (10–500 characters)');
  if (!reason) return;
  revoke.reason = reason;
  revoke.post(`/administration/product-access/overrides/${id}/revoke`);
}
function grant() {
  form
    .transform((data) => ({ ...data, ends_at: data.ends_at ? new Date(data.ends_at).toISOString() : '' }))
    .post('/administration/product-access/overrides');
}
</script>
<template>
  <Head title="Trials and entitlements" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">PRODUCT ACCESS</p>
      <h1>Trials & entitlements</h1>
      <p>Contracted terms stay immutable. Exceptions have an explicit reason, expiry, and audit history.</p>
    </div>
    <Link href="/user/confirm-password" class="button button-outline">Confirm password</Link>
  </div>
  <section v-if="canSuspend" class="panel settings-panel">
    <h2>Subscription access</h2>
    <FormErrors :errors="state.errors" />
    <article v-for="org in organizations" :key="org.id" class="resource-row">
      <strong>{{ org.name }}</strong>
      <div v-for="subscription in org.subscriptions" :key="subscription.id">
        <p>
          {{ subscription.website || 'Unassigned website' }} · {{ subscription.status }} ·
          {{ subscription.access_kind }} · ends
          {{ subscription.period_end ? new Date(subscription.period_end).toLocaleString() : 'Not activated' }}
        </p>
        <button
          v-if="
            ['active', 'suspended'].includes(subscription.status) &&
            subscription.period_end &&
            new Date(subscription.period_end) > new Date()
          "
          class="button button-outline"
          @click="subscriptionState(org.id, subscription.id, subscription.status === 'suspended')"
        >
          {{ subscription.status === 'suspended' ? 'Reinstate access' : 'Suspend access' }}
        </button>
      </div>
    </article>
  </section>
  <section v-if="canTrials" class="panel settings-panel">
    <h2>Trial campaigns</h2>
    <FormErrors :errors="campaign.errors" />
    <form v-for="row in props.campaigns" :key="row.id" @submit.prevent="saveCampaign(row)">
      <h3>{{ row.code }}</h3>
      <div class="guide-grid">
        <div class="field">
          <label :for="`days-${row.id}`">Duration in days</label
          ><input
            :id="`days-${row.id}`"
            v-model.number="row.duration_days"
            type="number"
            min="1"
            max="30"
            required
          />
        </div>
        <div class="field">
          <label :for="`responses-${row.id}`">Total responses</label
          ><input
            :id="`responses-${row.id}`"
            v-model.number="row.responses_total"
            type="number"
            min="1"
            max="10000"
            required
          />
        </div>
        <div class="field">
          <label :for="`pages-${row.id}`">Indexed pages</label
          ><input
            :id="`pages-${row.id}`"
            v-model.number="row.indexed_pages"
            type="number"
            min="1"
            max="50"
            required
          />
        </div>
      </div>
      <label><input v-model="row.is_active" type="checkbox" /> Trial available</label>
      <p>Changes apply to future trials. API access stays disabled during trials.</p>
      <button class="button button-primary" :disabled="campaign.processing">Save campaign</button>
    </form>
    <p v-if="!campaigns.length">
      The initial campaign is created by the catalog seed or first eligible trial.
    </p>
  </section>
  <section v-if="canOverride" class="panel settings-panel">
    <h2>Contract override</h2>
    <form @submit.prevent="grant">
      <div class="field">
        <label for="override-org">Organization</label
        ><SearchSelect id="override-org" v-model="form.organization_id" required>
          <option value="">Choose organization</option>
          <option v-for="org in organizations" :key="org.id" :value="org.id">{{ org.name }}</option>
        </SearchSelect>
      </div>
      <div class="field">
        <label for="override-website">Website</label
        ><SearchSelect id="override-website" v-model="form.website_id" required
          ><option value="" disabled>Choose website</option>
          <option
            v-for="site in websites.filter((item) => item.organization_id === form.organization_id)"
            :key="site.id"
            :value="site.id"
          >
            {{ site.name }}
          </option></SearchSelect
        >
      </div>
      <div class="guide-grid">
        <div class="field">
          <label for="override-feature">Feature</label
          ><SearchSelect id="override-feature" v-model="form.feature">
            <option value="chatbot.monthly_responses">Monthly AI responses</option>
            <option value="chatbot.max_indexed_pages">Indexed pages</option>
          </SearchSelect>
        </div>
        <div class="field">
          <label for="override-value">Allowance</label
          ><input id="override-value" v-model.number="form.value" type="number" min="0" required />
        </div>
        <div class="field">
          <label for="override-end">Expires (local time)</label
          ><input id="override-end" v-model="form.ends_at" type="datetime-local" required />
        </div>
      </div>
      <div class="field">
        <label for="override-reason">Reason</label
        ><textarea id="override-reason" v-model="form.reason" minlength="10" maxlength="500" required />
      </div>
      <FormErrors :errors="form.errors" />
      <div class="button-row">
        <button class="button button-primary" :disabled="form.processing">Record override</button>
      </div>
    </form>
  </section>
  <section v-if="overrides" class="panel tenant-section">
    <div class="panel-heading"><h2>Override history</h2></div>
    <FormErrors :errors="revoke.errors" />
    <div v-for="row in overrides.data" :key="row.id" class="tenant-section-body">
      <strong>{{ row.organization }} · {{ row.feature }}: {{ row.value }}</strong>
      <p>{{ row.reason }}</p>
      <p>Ends {{ new Date(row.ends_at).toLocaleString() }} · {{ row.revoked_at ? 'Revoked' : 'Recorded' }}</p>
      <ul aria-label="Override activity">
        <li v-for="event in row.events" :key="event.id">
          {{ event.action }} · {{ event.actor || 'Former administrator' }} ·
          {{ new Date(event.created_at).toLocaleString() }}
          <p>{{ event.reason }}</p>
        </li>
      </ul>
      <button
        v-if="!row.revoked_at && new Date(row.ends_at) > new Date()"
        class="action-icon is-destructive"
        :aria-label="`Revoke override ${row.id}`"
        title="Revoke override"
        @click="remove(row.id)"
      >
        <Ban :size="18" aria-hidden="true" />
      </button>
    </div>
    <p v-if="!overrides.data.length" class="inline-empty">No entitlement overrides.</p>
    <nav class="button-row" aria-label="Override pages">
      <Link v-if="overrides.prev_page_url" :href="overrides.prev_page_url">Previous</Link>
      <Link v-if="overrides.next_page_url" :href="overrides.next_page_url">Next</Link>
    </nav>
  </section>
</template>
