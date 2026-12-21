<script setup lang="ts">
import { Ban } from 'lucide-vue-next';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
interface Session {
  id: string;
  requester: string;
  reason: string;
  scopes: string[];
  approved_at: string | null;
  expires_at: string;
  revoked_at: string | null;
}
const props = defineProps<{
  organization: { id: string; name: string };
  owner: boolean;
  sessions: { data: Session[]; prev_page_url: string | null; next_page_url: string | null };
}>();
const base = `/organizations/${props.organization.id}/support-access`;
const request = useForm({ reason: '', permissions: ['knowledge.view'] });
const decision = useForm({ approve: false });
function decide(id: string, approve: boolean) {
  if (
    window.confirm(
      approve
        ? 'Allow this named administrator to read the selected private content until expiry?'
        : 'Revoke this support access request?',
    )
  ) {
    decision.approve = approve;
    decision.patch(`${base}/${id}`);
  }
}
</script>
<template>
  <Head title="Support access" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">OWNER-APPROVED SUPPORT</p>
      <h1>{{ organization.name }}</h1>
      <p>
        Private content is shared only after a different organization owner approves a scoped support request.
        Requests expire after one hour.
      </p>
    </div>
  </div>
  <section class="panel settings-panel">
    <Link href="/user/confirm-password" class="small-link">Confirm password before changes</Link
    ><FormErrors :errors="decision.errors" />
    <article v-for="session in sessions.data" :key="session.id" class="access-audit">
      <h2>{{ session.requester }}</h2>
      <p>{{ session.reason }}</p>
      <p>{{ session.scopes.join(', ') }} · expires {{ new Date(session.expires_at).toLocaleString() }}</p>
      <span class="badge">{{
        session.revoked_at
          ? 'Revoked'
          : new Date(session.expires_at).getTime() <= Date.now()
            ? 'Expired'
            : session.approved_at
              ? 'Approved'
              : 'Awaiting owner'
      }}</span>
      <div
        v-if="owner && !session.revoked_at && new Date(session.expires_at).getTime() > Date.now()"
        class="button-row"
      >
        <button v-if="!session.approved_at" class="button button-primary" @click="decide(session.id, true)">
          Approve read access</button
        ><button
          class="action-icon is-destructive"
          :aria-label="`Revoke support access for ${session.requester}`"
          title="Revoke support"
          @click="decide(session.id, false)"
        >
          <Ban :size="18" aria-hidden="true" />
        </button>
      </div>
    </article>
    <p v-if="!sessions.data.length">No support requests.</p>
    <nav class="button-row" aria-label="Support request pages">
      <Link v-if="sessions.prev_page_url" :href="sessions.prev_page_url">Previous</Link
      ><Link v-if="sessions.next_page_url" :href="sessions.next_page_url">Next</Link>
    </nav>
  </section>
  <section v-if="!owner" class="panel settings-panel">
    <h2>Request temporary access</h2>
    <form @submit.prevent="request.post(base)">
      <div class="field">
        <label for="support-reason">Why is access needed?</label
        ><textarea id="support-reason" v-model="request.reason" minlength="10" maxlength="500" required />
      </div>
      <fieldset class="access-permissions">
        <legend>Read-only scope</legend>
        <label
          ><input v-model="request.permissions" type="checkbox" value="knowledge.view" /> Knowledge
          documents</label
        ><label
          ><input v-model="request.permissions" type="checkbox" value="conversations.view" /> Conversation
          history</label
        >
      </fieldset>
      <FormErrors :errors="request.errors" />
      <div class="button-row">
        <button class="button button-primary" :disabled="request.processing">Request owner approval</button>
      </div>
    </form>
  </section>
</template>
