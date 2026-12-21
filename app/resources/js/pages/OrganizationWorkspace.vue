<script setup lang="ts">
import { formatMoney } from '@/lib/catalog';
import SearchSelect from '@/components/SearchSelect.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Building2, Globe, MessageSquare, KeyRound, Users, CreditCard, Copy, X, Ban } from 'lucide-vue-next';
import InputField from '@/components/InputField.vue';
import FormErrors from '@/components/FormErrors.vue';
import type { PlanLimits } from '@/types';
function confirmKeyRevocation() {
  return window.confirm('Revoke this API key?');
}
interface Plan {
  name: string;
  billing_cycle: string;
  price_minor: number | null;
  currency: string | null;
  limits: PlanLimits;
}
interface Subscription {
  price_minor: number | null;
  currency: string | null;
  limits: PlanLimits | null;
  id: string;
  status: string;
  period_start: string | null;
  period_end: string | null;
}
const props = defineProps<{
  organization: { id: string; name: string };
  canManage: boolean;
  resourcePermissions: Record<string, boolean>;
  organizationRoles: { key: string; name: string }[];
  canManageMembers: boolean;
  plan: Plan;
  subscription: Subscription | null;
  usage: { used: number; reserved: number; response_limit: number; ends_at: string } | null;
  websites: {
    id: string;
    name: string;
    origin: string;
    verified_at: string | null;
    ownership_verified?: boolean;
    claim_status?: string;
    verification_token: string | null;
    verification_expires_at: string | null;
  }[];
  websiteSyncs: {
    id: string;
    chatbot_id: string;
    status: string;
    pages: number;
    failure_code: string | null;
  }[];
  crawlingEnabled: boolean;
  chatbots: {
    id: string;
    website_id: string;
    name: string;
    public_id: string;
    status: string;
    support_url: string | null;
    brand_color: string;
    welcome_message: string;
  }[];
  apiKeys: {
    id: string;
    name: string;
    scopes: string[];
    expires_at: string;
    revoked_at: string | null;
    last_used_at: string | null;
  }[];
  members: { id: number; name: string; email: string; role: string }[];
}>();
const base = computed(() => `/organizations/${props.organization.id}`);
const active = computed(
  () =>
    props.subscription?.status === 'active' &&
    !!props.subscription.period_end &&
    new Date(props.subscription.period_end).getTime() > Date.now(),
);
const entitlements = computed(() =>
  active.value && props.subscription?.limits ? props.subscription.limits : props.plan.limits,
);
const subscriptionForm = useForm({});
const operation = useForm({});
const publishing = useForm({ published: false, support_url: '' });
const widgetExample = (id: string) =>
  `<script src="${location.origin}/widget/v1/assistant.js?v=20261222" data-assistant-id="${id}" defer><` + '/script>';
function publish(id: string, enabled: boolean) {
  publishing.published = enabled;
  publishing.patch(`${base.value}/chatbots/${id}/publishing`, { preserveScroll: true });
}
const website = useForm({ name: '', origin: '' });
const chatbot = useForm({
  name: `${props.websites[0]?.name || 'Website'} AI Assistant`,
  website_id: props.websites[0]?.id || '',
  welcome_message: 'Hi! How can I help you today?',
  brand_color: '#9270d3',
});

watch(
  () => chatbot.website_id,
  (id) => {
    chatbot.name = `${props.websites.find((site) => site.id === id)?.name || 'Website'} AI Assistant`;
  },
);
const keyName = ref('');
const keyDays = ref(30);
const keyScopes = ref(['usage:read']);
const keyToken = ref('');
const keyErrors = ref<Record<string, string>>({});
const keyPending = ref(false);
const copied = ref(false);
const hostName = (value: string) => new URL(value).hostname;
const date = (value: string) => new Date(value).toLocaleDateString();
function money(plan: Pick<Plan, 'price_minor' | 'currency'>) {
  return formatMoney(plan.price_minor, plan.currency);
}

async function createKey() {
  keyPending.value = true;
  keyErrors.value = {};
  keyToken.value = '';
  copied.value = false;
  try {
    const xsrf =
      document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.slice(11) || '';
    const response = await fetch(`${base.value}/api-keys`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-XSRF-TOKEN': decodeURIComponent(xsrf),
      },
      body: JSON.stringify({ name: keyName.value, expires_in_days: keyDays.value, scopes: keyScopes.value }),
    });
    const data = await response.json();
    if (!response.ok) {
      keyErrors.value = data.errors
        ? Object.fromEntries(
            Object.entries(data.errors as Record<string, string[]>).map(([key, messages]) => [
              key,
              messages[0],
            ]),
          )
        : { request: 'Unable to create the key. Check your subscription or try again shortly.' };
      return;
    }
    keyToken.value = data.token;
    // The token lives only in this component, never in Inertia/history or localStorage.
    router.reload({ only: ['apiKeys'] });
  } catch {
    keyErrors.value = {
      request:
        'Connection error. A key may have been created. Review the list and revoke unknown keys before retrying.',
    };
  } finally {
    keyPending.value = false;
  }
}
async function copyKey() {
  try {
    await navigator.clipboard.writeText(keyToken.value);
    copied.value = true;
  } catch {
    keyErrors.value = { copy: 'Select and copy the key manually.' };
  }
}
onBeforeUnmount(() => {
  keyToken.value = '';
});
</script>
<template>
  <Head :title="organization.name" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">YOUR ORGANIZATION WORKSPACE</p>
      <h1>{{ organization.name }}</h1>
      <Link :href="`/organizations/${organization.id}/billing`" class="button button-outline"
        >Subscription & billing</Link
      >
      <p>One business. A clear boundary for every product and conversation.</p>
    </div>
    <Link href="/organizations" class="small-link">Switch organization →</Link>
  </div>
  <div class="tenant-tabs">
    <a href="#subscription">Subscription</a><a href="#websites">Websites</a
    ><a href="#chatbots">AI Assistants</a><a v-if="resourcePermissions.keys" href="#api-keys">API keys</a
    ><a v-if="canManageMembers" href="#members">Members</a>
  </div>
  <section id="subscription" class="panel tenant-section">
    <div class="panel-heading">
      <div class="section-title">
        <span class="icon-tile"><CreditCard :size="20" /></span>
        <div>
          <h2>AI Assistant · {{ plan.name }}</h2>
          <p>Monthly access. Manually activated.</p>
        </div>
      </div>
      <span class="badge" :class="{ 'badge-mint': active }"
        >{{ subscription?.status || 'Not requested'
        }}{{ subscription?.status === 'active' && !active ? ' · period ended' : '' }}</span
      >
    </div>
    <div class="tenant-section-body">
      <div class="plan-overview">
        <div>
          <p class="plan-price">
            {{ money(active && subscription ? subscription : plan) }}<small> / month</small>
          </p>
          <p v-if="!active" class="muted-small">
            Request access without starting a charge. Activation is reviewed by an administrator.
          </p>
          <p v-else class="muted-small">
            Current period ends {{ date(subscription!.period_end!) }}. No automatic payment or renewal is
            enabled.
          </p>
        </div>
        <div class="plan-entitlements">
          <span>{{ entitlements.websites }} website(s)</span
          ><span>{{ entitlements.chatbots }} AI Assistant(s)</span
          ><span>{{ entitlements.monthly_responses.toLocaleString() }} responses / month</span
          ><span>{{ entitlements.indexed_pages }} indexed pages</span
          ><span>Sync every {{ entitlements.sync_interval_hours }} hours</span
          ><span>API access: {{ entitlements.api_access ? 'included' : 'disabled' }}</span>
        </div>
      </div>
      <div v-if="usage" class="usage-summary">
        <strong>{{ usage.used }} responses used</strong
        ><span>{{ usage.reserved }} in progress · {{ usage.response_limit }} allowance</span
        ><progress
          :value="usage.used + usage.reserved"
          :max="Math.max(usage.response_limit, 1)"
          aria-label="Monthly response usage"
        ></progress>
      </div>
      <FormErrors :errors="subscriptionForm.errors" />
      <form
        v-if="resourcePermissions.subscriptions && !subscription"
        @submit.prevent="subscriptionForm.post(`${base}/subscription`)"
      >
        <button class="button button-primary" :disabled="subscriptionForm.processing">
          Request Standard access
        </button>
      </form>
      <form
        v-else-if="resourcePermissions.subscriptions && subscription && subscription.status !== 'cancelled'"
        @submit.prevent="subscriptionForm.post(`${base}/subscription/cancel`)"
      >
        <button class="button button-outline" :disabled="subscriptionForm.processing">
          Cancel access immediately
        </button>
        <p class="muted-small">This disables product access. It does not delete your data.</p>
      </form>
    </div>
  </section>
  <FormErrors :errors="operation.errors" /><FormErrors :errors="publishing.errors" />
  <div class="guide-grid tenant-grid">
    <section id="websites" class="panel tenant-section">
      <div class="panel-heading">
        <div class="section-title">
          <span class="icon-tile"><Globe :size="20" /></span>
          <div>
            <h2>Websites</h2>
            <p>Verify ownership before crawling or publishing a widget.</p>
          </div>
        </div>
      </div>
      <div class="tenant-section-body">
        <div v-if="!websites.length" class="inline-empty">No websites registered yet.</div>
        <article v-for="site in websites" :key="site.id" class="resource-row">
          <strong>{{ site.name }}</strong
          ><code>{{ site.origin }}</code
          ><span class="badge">{{ site.ownership_verified ? 'Verified' : 'Unverified' }}</span>
          <div v-if="resourcePermissions.websites" class="button-row">
            <button
              class="button button-outline"
              :disabled="operation.processing"
              @click="operation.post(`${base}/websites/${site.id}/challenge`, { preserveScroll: true })"
            >
              Show verification instructions</button
            ><button
              v-if="site.verification_token"
              class="button button-primary"
              :disabled="operation.processing"
              @click="operation.post(`${base}/websites/${site.id}/verify`, { preserveScroll: true })"
            >
              Check ownership
            </button>
          </div>
          <div v-if="site.verification_token && resourcePermissions.websites" class="knowledge-notice">
            <p>
              Option 1: add this meta tag inside your homepage’s &lt;head&gt;. Keep Google and other
              verification tags in place.
            </p>
            <pre
              class="knowledge-text"
            >{{`<meta name="itechorbit-site-verification" content="${site.verification_token}">`}}</pre>
            <p>Option 2: upload the downloaded text file to your website root at:</p>
            <code>{{ `${site.origin}/itechorbit-verification-${site.verification_token}.txt` }}</code>
            <a :href="`${base}/websites/${site.id}/verification-file`" class="button button-outline" download
              >Download verification file</a
            >
          </div>
        </article>
        <form
          v-if="resourcePermissions.websites && active"
          class="resource-form"
          @submit.prevent="website.post(`${base}/websites`, { onSuccess: () => website.reset() })"
        >
          <InputField id="website_name" v-model="website.name" label="Website name" /><InputField
            id="origin"
            v-model="website.origin"
            label="HTTPS origin (https://example.com)"
            type="url"
          /><FormErrors :errors="website.errors" /><button
            class="button button-primary"
            :disabled="website.processing"
          >
            Register website
          </button>
        </form>
        <p v-else class="muted-small">
          {{
            resourcePermissions.websites
              ? 'Activate Standard access before adding a website.'
              : 'Only organization owners and admins can add websites.'
          }}
        </p>
      </div>
    </section>
    <section id="chatbots" class="panel tenant-section">
      <div class="panel-heading">
        <div class="section-title">
          <span class="icon-tile"><MessageSquare :size="20" /></span>
          <div>
            <h2>AI Assistants</h2>
            <p>Start with a draft. Publish after verification.</p>
          </div>
        </div>
      </div>
      <div class="tenant-section-body">
        <div v-if="!chatbots.length" class="inline-empty">Your first assistant starts here.</div>
        <article v-for="bot in chatbots" :key="bot.id" class="resource-row">
          <strong>{{ bot.name }}</strong>
          <Link :href="`${base}/chatbots/${bot.id}`" class="button button-outline">Open studio</Link>
          <Link :href="`${base}/chatbots/${bot.id}/settings`" class="small-link">Settings</Link>
          <p>{{ bot.welcome_message }}</p>
          <span class="badge">{{ bot.status }}</span>
          <div v-if="resourcePermissions.chatbots" class="field">
            <label :for="`support-${bot.id}`">Support page on this website (optional)</label
            ><input
              :id="`support-${bot.id}`"
              v-model="publishing.support_url"
              type="url"
              maxlength="255"
              placeholder="https://your-website.com/support"
            />
          </div>
          <div v-if="resourcePermissions.chatbots" class="button-row">
            <button
              v-if="crawlingEnabled"
              class="button button-outline"
              :disabled="operation.processing"
              @click="operation.post(`${base}/chatbots/${bot.id}/crawl`, { preserveScroll: true })"
            >
              Sync website</button
            ><button
              class="button button-outline"
              :disabled="publishing.processing"
              @click="publish(bot.id, bot.status !== 'published')"
            >
              {{ bot.status === 'published' ? 'Unpublish widget' : 'Publish widget' }}
            </button>
          </div>
          <p
            v-for="sync in websiteSyncs.filter((item) => item.chatbot_id === bot.id).slice(0, 1)"
            :key="sync.id"
            class="knowledge-status"
          >
            Website sync: {{ sync.status }} · {{ sync.pages }} pages processed
          </p>
          <pre v-if="bot.status === 'published'" class="knowledge-text">{{
            widgetExample(bot.public_id)
          }}</pre>
          <Link class="button button-outline" :href="`${base}/chatbots/${bot.id}/knowledge`"
            >Manage knowledge</Link
          >
          <Link class="button button-outline" :href="`${base}/chatbots/${bot.id}/conversations`"
            >Conversation history</Link
          >
        </article>
        <form
          v-if="resourcePermissions.chatbots && active && websites.length"
          class="resource-form"
          @submit.prevent="chatbot.post(`${base}/chatbots`, { onSuccess: () => chatbot.reset('name') })"
        >
          <InputField id="chatbot_name" v-model="chatbot.name" label="AI Assistant name" disabled />
          <div class="field">
            <label for="website_id">Website</label
            ><SearchSelect id="website_id" v-model="chatbot.website_id" required>
              <option v-for="site in websites" :key="site.id" :value="site.id">{{ site.name }}</option>
            </SearchSelect>
          </div>
          <InputField id="welcome_message" v-model="chatbot.welcome_message" label="Welcome message" />
          <div class="field">
            <label for="brand_color">Brand accent</label
            ><input id="brand_color" v-model="chatbot.brand_color" type="color" />
          </div>
          <FormErrors :errors="chatbot.errors" /><button
            class="button button-primary"
            :disabled="chatbot.processing"
          >
            Create AI Assistant draft
          </button>
        </form>
        <p v-else class="muted-small">
          An active subscription and registered website are required. Knowledge ingestion and chat responses
          come next.
        </p>
      </div>
    </section>
  </div>
  <section v-if="resourcePermissions.keys" id="api-keys" class="panel tenant-section">
    <div class="panel-heading">
      <div class="section-title">
        <span class="icon-tile"><KeyRound :size="20" /></span>
        <div>
          <h2>Private API keys</h2>
          <p>Server-side integrations · usage:read scope</p>
        </div>
      </div>
    </div>
    <div class="tenant-section-body">
      <div v-if="keyToken" class="key-reveal" role="status">
        <strong>Save this key now. It will not be shown again.</strong>
        <p>Keep it on your server. Never paste it into a widget or public script.</p>
        <code>{{ keyToken }}</code>
        <div class="button-row">
          <button class="button button-primary" @click="copyKey">
            <Copy :size="14" />{{ copied ? 'Copied' : 'Copy key' }}</button
          ><button class="button button-outline" @click="keyToken = ''"><X :size="14" />Dismiss key</button>
        </div>
      </div>
      <div class="table-scroll">
        <table class="resource-table">
          <thead>
            <tr>
              <th>Name</th>
              <th>Expires</th>
              <th>Status</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="key in apiKeys" :key="key.id">
              <td>{{ key.name }}</td>
              <td>{{ date(key.expires_at) }}</td>
              <td>
                {{
                  key.revoked_at
                    ? 'Revoked'
                    : new Date(key.expires_at).getTime() <= Date.now()
                      ? 'Expired'
                      : 'Active'
                }}
              </td>
              <td>
                <Link
                  v-if="!key.revoked_at"
                  :href="`${base}/api-keys/${key.id}/revoke`"
                  method="post"
                  as="button"
                  class="action-icon is-destructive"
                  :aria-label="`Revoke ${key.name}`"
                  title="Revoke key"
                  @click="
                    (event: Event) => {
                      if (!confirmKeyRevocation()) event.preventDefault();
                    }
                  "
                  ><Ban :size="18" aria-hidden="true"
                /></Link>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="!apiKeys.length" class="inline-empty">No keys issued.</p>
      <form
        v-if="active && entitlements.api_access"
        class="key-form resource-form"
        @submit.prevent="createKey"
      >
        <div class="field">
          <label for="key_name">Key name</label
          ><input id="key_name" v-model="keyName" maxlength="100" required />
        </div>
        <div class="field">
          <label for="key_days">Expires in days</label
          ><input id="key_days" v-model.number="keyDays" type="number" min="1" max="90" required />
        </div>
        <FormErrors :errors="keyErrors" /><button class="button button-primary" :disabled="keyPending">
          {{ keyPending ? 'Creating…' : 'Create scoped key' }}
        </button>
        <fieldset class="feature-checkboxes">
          <legend>Access scopes</legend>
          <label
            v-for="scope in ['usage:read', 'chat:write', 'knowledge:read', 'knowledge:write']"
            :key="scope"
            ><input v-model="keyScopes" type="checkbox" :value="scope" />{{ scope }}</label
          >
        </fieldset>
      </form>
    </div>
  </section>
  <section v-if="canManageMembers" id="members" class="panel settings-panel">
    <h2>Team & access</h2>
    <p>Invite people, define roles and review permissions for this organization.</p>
    <Link :href="`${base}/access`" class="button button-primary">Manage team & permissions</Link
    ><Link :href="`/organizations/${organization.id}/support-access`" class="button button-outline"
      >Support access</Link
    >
  </section>
</template>
