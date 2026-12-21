<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
defineProps<{
  administration: boolean;
  mailCaptureUrl: string | null;
  deliveries: {
    data: {
      id: string;
      type: string;
      organization_id: string | null;
      state: string;
      read_at: string | null;
      sent_at: string | null;
      failed_at: string | null;
      created_at: string;
      attempts: number;
      recipient: string | null;
    }[];
    prev_page_url: string | null;
    next_page_url: string | null;
  };
}>();
const form = useForm({});
</script>
<template>
  <Head title="Notifications" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ administration ? 'DELIVERY OPERATIONS' : 'YOUR UPDATES' }}</p>
      <h1>Notifications</h1>
      <p>Account, subscription, security, and usage updates.</p>
    </div>
    <a
      v-if="mailCaptureUrl"
      :href="mailCaptureUrl"
      target="_blank"
      rel="noopener noreferrer"
      class="button button-outline"
      >Email inbox</a
    >
  </div>
  <section class="panel tenant-section">
    <FormErrors :errors="form.errors" />
    <article v-for="row in deliveries.data" :key="row.id" class="tenant-section-body">
      <h2>{{ row.type.replaceAll('.', ' ') }}</h2>
      <p>
        {{ new Date(row.created_at).toLocaleString() }} · <span class="badge">{{ row.state }}</span>
      </p>
      <p v-if="administration">{{ row.recipient }} · {{ row.attempts }} attempts</p>
      <div class="button-row">
        <Link
          v-if="row.organization_id"
          :href="`/organizations/${row.organization_id}/billing`"
          class="small-link"
          >Open organization</Link
        ><button
          v-if="!administration && !row.read_at"
          class="button button-outline"
          :disabled="form.processing"
          @click="form.post(`/notifications/${row.id}/read`)"
        >
          Mark read</button
        ><button
          v-if="administration && row.state === 'failed'"
          class="button button-outline"
          :disabled="form.processing"
          @click="form.post(`/administration/notifications/${row.id}/retry`)"
        >
          Retry delivery
        </button>
      </div>
    </article>
    <p v-if="!deliveries.data.length" class="inline-empty">No notifications yet.</p>
    <nav class="button-row" aria-label="Notification pages">
      <Link v-if="deliveries.prev_page_url" :href="deliveries.prev_page_url">Previous</Link>
      <Link v-if="deliveries.next_page_url" :href="deliveries.next_page_url">Next</Link>
    </nav>
  </section>
</template>
