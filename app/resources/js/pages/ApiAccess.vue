<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { Code2, ShieldCheck } from 'lucide-vue-next';
import type { SharedProps } from '@/types';
const page = usePage<SharedProps>();
</script>
<template>
  <Head title="API access" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">BUILT TO CONNECT</p>
      <h1>Your knowledge. Your integrations.</h1>
      <p>A versioned API for the products you build.</p>
    </div>
  </div>
  <section class="panel api-panel">
    <span class="icon-tile"><Code2 :size="24" /></span><span class="badge">Private AI Assistant API</span>
    <h2>A clear boundary for every request.</h2>
    <p>
      Private API access uses scoped bearer keys connected to your organization. Dashboard sessions do not
      authorize private API calls. Organization owners and admins can select usage, chat and knowledge access
      scopes when issuing a key.
    </p>
    <div class="code-block">
      <span>API base URL</span><code>{{ page.props.apiUrl }}/v1</code>
    </div>
    <h3>Available now</h3>
    <p>
      Usage, model discovery, grounded chat completions and manual knowledge management are implemented. Chat
      requires configured local AI models and a ready knowledge index. Keep API keys on your server; an
      idempotency key is required for each completion.
    </p>
    <div class="security-note">
      <ShieldCheck :size="20" />
      <p>Keep private API keys on your server. Website widgets will use separate, limited public sessions.</p>
    </div>
  </section>
</template>
