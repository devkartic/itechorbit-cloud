<script setup lang="ts">
import SearchSelect from '@/components/SearchSelect.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
defineProps<{
  organization: { id: string; name: string };
  isOwner: boolean;
  userId: number;
  members: { id: number; name: string; email: string }[];
  transfers: {
    id: string;
    state: string;
    expires_at: string;
    recipient_id: number;
    recipient: string;
    initiator: string;
  }[];
}>();
const form = useForm({ recipient_id: null as number | null });
const decision = useForm({ accept: false });
function decide(org: string, id: string, accept: boolean) {
  if (
    !window.confirm(
      accept
        ? 'Accept ownership? The initiating owner will become an organization admin.'
        : 'Cancel this ownership transfer?',
    )
  )
    return;
  decision.accept = accept;
  decision.post(`/organizations/${org}/ownership/${id}`);
}
</script>
<template>
  <Head title="Organization ownership" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">ORGANIZATION SECURITY</p>
      <h1>Ownership · {{ organization.name }}</h1>
      <p>Ownership changes require the recipient’s acceptance within 24 hours.</p>
    </div>
    <Link href="/user/confirm-password" class="button button-outline">Confirm password</Link>
  </div>
  <section v-if="isOwner" class="panel settings-panel">
    <h2>Transfer ownership</h2>
    <p>
      The recipient must already be an active, verified member. Existing product data and subscriptions stay
      with the organization.
    </p>
    <form @submit.prevent="form.post(`/organizations/${organization.id}/ownership`)">
      <div class="field">
        <label for="owner-recipient">New owner</label
        ><SearchSelect id="owner-recipient" v-model="form.recipient_id" required>
          <option :value="null">Choose a member</option>
          <option
            v-for="member in members.filter((m) => m.id !== userId)"
            :key="member.id"
            :value="member.id"
          >
            {{ member.name }} · {{ member.email }}
          </option>
        </SearchSelect>
      </div>
      <FormErrors :errors="form.errors" />
      <div class="button-row">
        <button class="button button-primary" :disabled="form.processing">Request transfer</button>
      </div>
    </form>
  </section>
  <section class="panel tenant-section">
    <div class="panel-heading"><h2>Transfer history</h2></div>
    <FormErrors :errors="decision.errors" />
    <div v-for="transfer in transfers" :key="transfer.id" class="tenant-section-body">
      <p>
        <strong>{{ transfer.initiator }}</strong> → {{ transfer.recipient }}
        <span class="badge">{{ transfer.state }}</span>
      </p>
      <p>Expires {{ new Date(transfer.expires_at).toLocaleString() }}</p>
      <div
        class="button-row"
        v-if="transfer.state === 'pending' && new Date(transfer.expires_at) > new Date()"
      >
        <button
          v-if="transfer.recipient_id === userId"
          class="button button-primary"
          @click="decide(organization.id, transfer.id, true)"
        >
          Accept ownership</button
        ><button
          v-if="isOwner"
          class="button button-outline"
          @click="decide(organization.id, transfer.id, false)"
        >
          Cancel transfer
        </button>
      </div>
    </div>
    <p v-if="!transfers.length" class="inline-empty">No ownership transfers.</p>
  </section>
</template>
