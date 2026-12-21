<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
const props = defineProps<{
  organization: { id: string; name: string } | null;
  transfers: {
    data: {
      id: string;
      hostname: string;
      status: string;
      review_after: string;
      expires_at: string;
      outgoing: boolean;
      incumbent: boolean;
    }[];
    prev_page_url: string | null;
    next_page_url: string | null;
  };
  conflicts: {
    hostname: string;
    legacy_websites: { website_id: string; organization_id: string }[] | null;
  }[];
}>();
const form = useForm({ decision: '', reason: '' });
function decide(id: string, decision: string) {
  if (
    !window.confirm(
      'Record this ownership decision? Approvals transfer only the website claim; billing and customer data stay separate.',
    )
  )
    return;
  form.decision = decision;
  const base = props.organization
    ? `/organizations/${props.organization.id}/website-claims`
    : '/administration/website-claims';
  form.post(`${base}/${id}`);
}
</script>
<template>
  <Head title="Website ownership claims" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization?.name || 'PLATFORM OWNERSHIP REVIEW' }}</p>
      <h1>Website ownership claims</h1>
      <p>
        One verified organization per hostname. Transfers preserve each organization's billing, assistants and
        knowledge.
      </p>
    </div>
  </div>
  <section class="panel settings-panel">
    <h2>Transfer decisions</h2>
    <p>
      Incumbent owners can approve or dispute a request. Administrative recovery requires a seven-day dispute
      window and fresh proof. A disputed request requires explicit resolution. Confirm your password before
      submitting.
    </p>
    <Link href="/user/confirm-password" class="small-link">Confirm password</Link>
    <div class="field">
      <label for="claim-reason">Decision reason (do not include credentials)</label
      ><textarea id="claim-reason" v-model="form.reason" minlength="10" maxlength="500" />
    </div>
    <FormErrors :errors="form.errors" />
    <article v-for="transfer in transfers.data" :key="transfer.id" class="resource-row">
      <h3>{{ transfer.hostname }} · {{ transfer.status }}</h3>
      <p>
        Administrative review after {{ new Date(transfer.review_after).toLocaleString() }}. Request expires
        {{ new Date(transfer.expires_at).toLocaleString() }}.
      </p>
      <div v-if="['pending', 'disputed'].includes(transfer.status)" class="button-row">
        <template v-if="transfer.outgoing"
          ><button
            class="button button-outline"
            :disabled="form.processing || form.reason.length < 10"
            @click="decide(transfer.id, 'cancel')"
          >
            Cancel request
          </button>
          <p>Recheck proof on the website verification page before final approval.</p></template
        >
        <template v-else>
          <button
            v-if="!organization || transfer.incumbent"
            class="button button-primary"
            :disabled="form.processing || form.reason.length < 10"
            @click="decide(transfer.id, 'approve')"
          >
            Approve transfer
          </button>
          <button
            v-if="organization"
            class="button button-outline"
            :disabled="form.processing || form.reason.length < 10"
            @click="decide(transfer.id, 'dispute')"
          >
            Dispute request
          </button>
          <button
            v-if="!organization || transfer.incumbent"
            class="button button-outline"
            :disabled="form.processing || form.reason.length < 10"
            @click="decide(transfer.id, 'reject')"
          >
            Reject request
          </button>
          <button
            v-if="!organization && transfer.status === 'disputed'"
            class="button button-outline"
            :disabled="form.processing || form.reason.length < 10"
            @click="decide(transfer.id, 'resolve')"
          >
            Resolve dispute and transfer
          </button>
        </template>
      </div>
    </article>
    <p v-if="!transfers.data.length">No ownership transfer requests.</p>
    <nav class="button-row">
      <Link v-if="transfers.prev_page_url" :href="transfers.prev_page_url">Previous</Link
      ><Link v-if="transfers.next_page_url" :href="transfers.next_page_url">Next</Link>
    </nav>
  </section>
  <section v-if="conflicts.length" class="panel settings-panel">
    <h2>Legacy conflicts requiring review</h2>
    <article v-for="claim in conflicts" :key="claim.hostname">
      <h3>{{ claim.hostname }}</h3>
      <p v-for="candidate in claim.legacy_websites || []" :key="candidate.website_id">
        Organization {{ candidate.organization_id }} · website {{ candidate.website_id }}
      </p>
    </article>
    <p>A claimant must provide fresh proof and request a transfer. No winner is assigned automatically.</p>
  </section>
</template>
