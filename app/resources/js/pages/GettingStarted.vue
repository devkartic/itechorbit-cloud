<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ShieldCheck, Globe, MessageSquare, Database, ArrowUpRight } from 'lucide-vue-next';
const steps = [
  {
    icon: ShieldCheck,
    title: 'A secure place to begin',
    description:
      'Verify your email first to unlock organization and service management. Email correction and account security remain available.',
    live: true,
  },
  {
    icon: Globe,
    title: 'Your organization. Your website.',
    description:
      'Select your organization, activate a plan and register your website. Verify ownership before synchronizing its pages.',
    live: true,
  },
  {
    icon: Database,
    title: 'Knowledge with a clear source',
    description:
      'Index verified pages from your own website. Stored FAQs, text and PDFs remain available for reference and are excluded from website-only answers.',
    live: true,
  },
  {
    icon: MessageSquare,
    title: 'Conversations grounded in your content',
    description:
      'Use the AI Assistant to ask about the selected organization’s website, see supporting sources and get a clear fallback when evidence is missing.',
    live: true,
  },
];
</script>
<template>
  <Head title="Getting started" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">A CLEAR PATH FORWARD</p>
      <h1>Make room for what’s next.</h1>
      <p>One workspace. A focused start. A foundation that grows with you.</p>
    </div>
  </div>
  <div class="guide-grid">
    <article v-for="(step, index) in steps" :key="step.title" class="panel guide-card">
      <div class="guide-top">
        <span class="icon-tile"><component :is="step.icon" :size="22" /></span
        ><span class="step-number">0{{ index + 1 }}</span>
      </div>
      <span class="badge" :class="{ 'badge-mint': step.live }">{{
        step.live ? 'Available now' : 'Coming next'
      }}</span>
      <h2>{{ step.title }}</h2>
      <p>{{ step.description }}</p>
      <Link v-if="step.live" href="/settings/profile" class="small-link"
        >Review your profile <ArrowUpRight :size="15"
      /></Link>
    </article>
  </div>
  <div class="note-panel">
    <strong>Starting with AI Assistant</strong>
    <p>
      One Standard monthly plan is planned. Pricing, entitlements and activation will be managed through your
      organization’s subscription. Subscription requests and manual activation are now available. No automatic
      payments are collected.
    </p>
  </div>
</template>
