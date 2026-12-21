<script setup lang="ts">
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
  ArrowUpRight,
  ArrowRight,
  Sparkles,
  ShieldCheck,
  MessageSquare,
  Globe,
  KeyRound,
  BookOpen,
  Settings2,
  CircleCheck,
  CircleDashed,
} from 'lucide-vue-next';
import OrbitArt from '@/components/OrbitArt.vue';
import type { SharedProps } from '@/types';
const props = defineProps<{
  operational: {
    active_subscriptions: number | null;
    active_trials: number | null;
    pending_approvals: number | null;
    used_responses: number | null;
    failed_jobs: number | null;
    inference_cost: string;
  };
  organizationAccess: {
    id: string;
    name: string;
    canBilling: boolean;
    subscription: {
      status: string;
      access_kind: string;
      period_end: string | null;
      limits: Record<string, number | boolean> | null;
    } | null;
  }[];
  summary: {
    organizations: number;
    websites: number | null;
    chatbots: number | null;
    api_keys: number | null;
  };
}>();
const page = usePage<SharedProps>();
const firstName = computed(() => page.props.auth.user?.name.trim().split(/\s+/)[0] || 'there');
const cards = computed(() => [
  { label: 'Account', value: 'Verified', note: 'Your email is confirmed', icon: ShieldCheck },
  {
    label: 'Websites',
    value: props.summary.websites === null ? '—' : String(props.summary.websites),
    note: 'Registered across your organizations',
    icon: Globe,
  },
  {
    label: 'AI Assistant',
    value: props.summary.chatbots === null ? '—' : String(props.summary.chatbots),
    note: 'Drafts across your organizations',
    icon: MessageSquare,
  },
  {
    label: 'API keys',
    value: props.summary.api_keys === null ? '—' : String(props.summary.api_keys),
    note: 'Active keys in your organizations',
    icon: KeyRound,
  },
]);
</script>
<template>
  <Head title="Dashboard" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">YOUR CLOUD, AT A GLANCE</p>
      <h1>Dashboard</h1>
      <p>Your products, knowledge and conversations. One clear workspace.</p>
    </div>
    <span class="quiet-status"><span class="tiny-dot"></span> Cloud workspace</span>
  </div>
  <section class="welcome-panel">
    <div class="welcome-copy">
      <p class="eyebrow"><Sparkles :size="14" /> YOUR NEXT CHAPTER STARTS HERE</p>
      <h2>Welcome back,<br />{{ firstName }}.</h2>
      <p>
        A thoughtful foundation for your business.<br class="desktop-only" />
        Start with one useful product. Make it your own.
      </p>
      <Link href="/organizations" class="button button-lime"
        >Open your organizations <ArrowUpRight :size="16" /></Link
      ><small><span class="tiny-dot"></span> Build with intention. Grow with confidence.</small>
    </div>
    <OrbitArt />
  </section>
  <div class="summary-grid">
    <article v-for="card in cards" :key="card.label" class="summary-card">
      <span class="icon-tile"><component :is="card.icon" :size="20" /></span>
      <p class="summary-value">{{ card.value }}</p>
      <h2>{{ card.label }}</h2>
      <p class="muted-small">{{ card.note }}</p>
    </article>
  </div>
  <section class="panel settings-panel">
    <h2>Current activity</h2>
    <div class="summary-grid">
      <article class="summary-card">
        <p class="summary-value">{{ operational.active_subscriptions ?? '—' }}</p>
        <h3>Active subscriptions</h3>
      </article>
      <article class="summary-card">
        <p class="summary-value">{{ operational.active_trials ?? '—' }}</p>
        <h3>Active trials</h3>
      </article>
      <article class="summary-card">
        <p class="summary-value">{{ operational.used_responses ?? '—' }}</p>
        <h3>Responses this period</h3>
      </article>
      <article v-if="operational.pending_approvals !== null" class="summary-card">
        <p class="summary-value">{{ operational.pending_approvals }}</p>
        <Link href="/administration/commerce">Awaiting payment review</Link>
      </article>
      <article v-if="operational.failed_jobs !== null" class="summary-card">
        <p class="summary-value">{{ operational.failed_jobs }}</p>
        <h3>Failed background jobs</h3>
      </article>
    </div>
    <p class="muted-small">Inference cost: {{ operational.inference_cost }}</p>
  </section>
  <section class="panel settings-panel">
    <h2>Organization access</h2>
    <article v-for="org in organizationAccess" :key="org.id" class="resource-row">
      <Link :href="`/organizations/${org.id}/overview`"
        ><strong>{{ org.name }}</strong></Link
      >
      <p>
        {{ org.canBilling ? org.subscription?.status || 'No subscription' : 'Billing details restricted' }} ·
        {{ org.canBilling ? org.subscription?.access_kind || 'Select a plan or trial' : '' }}
      </p>
      <p v-if="org.subscription?.period_end">
        Access period ends {{ new Date(org.subscription.period_end).toLocaleString() }}
      </p>
      <Link v-if="org.canBilling" :href="`/organizations/${org.id}/billing`" class="small-link"
        >Subscription & billing</Link
      >
    </article>
    <p v-if="!organizationAccess.length" class="inline-empty">Create your first organization to begin.</p>
  </section>
  <div class="dashboard-lower">
    <section class="panel">
      <div class="panel-heading">
        <div class="section-title">
          <span class="icon-tile"><BookOpen :size="20" /></span>
          <div>
            <h2>A clear path forward</h2>
            <p>Get to know your new workspace.</p>
          </div>
        </div>
        <Link href="/getting-started" class="small-link">View guide <ArrowUpRight :size="14" /></Link>
      </div>
      <ol class="checklist">
        <li>
          <CircleCheck class="mint" :size="21" />
          <div>
            <strong>Your account is ready</strong><span>Signed in with a verified email address.</span>
          </div>
          <span class="badge badge-mint">Complete</span>
        </li>
        <li>
          <CircleDashed :size="21" />
          <div>
            <strong>Make yourself at home</strong><span>Review your profile and secure your account.</span>
          </div>
          <Link href="/settings/profile" class="small-link">Review <ArrowRight :size="14" /></Link>
        </li>
        <li>
          <CircleDashed :size="21" />
          <div>
            <strong>Your first AI assistant</strong
            ><span>Create an organization and request Standard access.</span>
          </div>
          <Link href="/organizations" class="small-link">Open <ArrowRight :size="14" /></Link>
        </li>
      </ol>
    </section>
    <section class="panel">
      <div class="panel-heading">
        <div class="section-title">
          <span class="icon-tile"><Sparkles :size="20" /></span>
          <div>
            <h2>Quick access</h2>
            <p>Your most useful places.</p>
          </div>
        </div>
      </div>
      <div class="quick-links">
        <Link href="/settings/profile"
          ><Settings2 :size="19" /><span
            ><strong>Profile & security</strong><small>Keep your account up to date</small></span
          ><ArrowUpRight :size="16" /></Link
        ><Link href="/api-access"
          ><KeyRound :size="19" /><span
            ><strong>API access</strong><small>Understand private integrations</small></span
          ><ArrowUpRight :size="16" /></Link
        ><Link href="/getting-started"
          ><BookOpen :size="19" /><span
            ><strong>Getting started</strong><small>A look at what comes next</small></span
          ><ArrowUpRight :size="16"
        /></Link>
      </div>
    </section>
  </div>
</template>
