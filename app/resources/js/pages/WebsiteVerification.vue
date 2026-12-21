<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Code2, FileText, Copy, Download, ShieldCheck } from 'lucide-vue-next';
import FormErrors from '@/components/FormErrors.vue';
const props = defineProps<{
  organization: { id: string; name: string };
  website: { id: string; name: string; origin: string };
  proof: { meta_tag: string; file_name: string; file_url: string; file_content: string } | null;
  verified: boolean;
  canRequestTransfer?: boolean;
  claimStatus?: string;
  challengeExpiresAt?: string | null;
  proofExpiresAt?: string | null;
}>();
const base = `/organizations/${props.organization.id}/websites/${props.website.id}`;
const operation = useForm({});
const transfer = useForm({});
const copyStatus = ref('');
async function copy(text: string) {
  try {
    if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(text);
    else {
      const field = document.createElement('textarea');
      field.value = text;
      field.style.position = 'fixed';
      field.style.opacity = '0';
      document.body.append(field);
      field.select();
      try {
        if (!document.execCommand('copy')) throw new Error('Copy unavailable');
      } finally {
        field.remove();
      }
    }
    copyStatus.value = 'Copied.';
  } catch {
    copyStatus.value = 'Select and copy the displayed text.';
  }
}
</script>
<template>
  <Head title="Verify website" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization.name }} · AI ASSISTANT</p>
      <h1>Verify your website.</h1>
      <p>{{ website.name }} · {{ website.origin }}</p>
    </div>
    <Link
      :href="`/organizations/${organization.id}/products/ai-assistant?product_website=${website.id}`"
      class="button button-outline"
      >Back to AI Assistant</Link
    >
  </div>
  <section class="panel settings-panel">
    <div class="section-title">
      <ShieldCheck :size="22" />
      <h2>{{ verified ? 'Website verified' : 'Confirm website ownership' }}</h2>
    </div>
    <p>
      Complete either option below. Both are specific to iTechOrbit and can coexist with Google, Bing and
      other verification tags or files.
    </p>
    <p>
      Keep your chosen proof published. Ownership is rechecked before website synchronization and renewed
      periodically.
    </p>
    <p v-if="claimStatus">Claim status: {{ claimStatus.replaceAll('_', ' ') }}.</p>
    <p v-if="challengeExpiresAt && !verified">
      Initial challenge expires {{ new Date(challengeExpiresAt).toLocaleString() }}. Generate fresh
      instructions if it has expired or was consumed.
    </p>
    <p v-if="['claimed_elsewhere', 'conflict'].includes(claimStatus || '')">
      Verification alone cannot replace the existing claim. Publish your own fresh proof, check it, then ask
      your organization owner to request a transfer. Other organizations' private details are not disclosed.
    </p>
    <div
      v-if="canRequestTransfer && ['claimed_elsewhere', 'conflict'].includes(claimStatus || '')"
      class="button-row"
    >
      <button
        class="button button-outline"
        :disabled="transfer.processing || !proofExpiresAt || new Date(proofExpiresAt).getTime() <= Date.now()"
        @click="transfer.post(`${base}/claim-transfer`)"
      >
        Request ownership transfer
      </button>
    </div>
    <Link
      v-if="canRequestTransfer"
      :href="`/organizations/${organization.id}/website-claims`"
      class="small-link"
      >Ownership requests (organization owners)</Link
    >
    <FormErrors :errors="transfer.errors" />
    <FormErrors :errors="operation.errors" />
    <button
      v-if="
        !proof || (!verified && (!challengeExpiresAt || new Date(challengeExpiresAt).getTime() <= Date.now()))
      "
      class="button button-primary"
      :disabled="operation.processing"
      @click="operation.post(`${base}/challenge`)"
    >
      Generate verification instructions
    </button>
  </section>
  <template v-if="proof">
    <div class="guide-grid">
      <section class="panel settings-panel">
        <div class="section-title">
          <Code2 :size="22" />
          <h2>Option 1: HTML meta tag</h2>
        </div>
        <p>
          Add this tag inside the &lt;head&gt; of your public homepage. Publish the change, keeping your
          existing verification tags.
        </p>
        <pre class="knowledge-text">{{ proof.meta_tag }}</pre>
        <button type="button" class="button button-outline" @click="copy(proof.meta_tag)">
          <Copy :size="16" />Copy meta tag
        </button>
      </section>
      <section class="panel settings-panel">
        <div class="section-title">
          <FileText :size="22" />
          <h2>Option 2: root text file</h2>
        </div>
        <p>
          Download the file and upload it unchanged to your website’s root directory. It must be publicly
          available at this exact HTTPS URL:
        </p>
        <pre class="knowledge-text">{{ proof.file_url }}</pre>
        <p>File contents:</p>
        <pre class="knowledge-text">{{ proof.file_content }}</pre>
        <div class="button-row">
          <a :href="`${base}/verification-file`" class="button button-outline" download
            ><Download :size="16" />Download verification file</a
          ><button type="button" class="button button-outline" @click="copy(proof.file_url)">
            <Copy :size="16" />Copy file URL
          </button>
        </div>
      </section>
    </div>
    <section class="panel settings-panel">
      <h2>Ready to check?</h2>
      <p>
        Publish either proof, then verify. The homepage must return HTML, or the root file must return plain
        text, directly from your registered website.
      </p>
      <button
        class="button button-primary"
        :disabled="operation.processing"
        @click="operation.post(`${base}/verify`)"
      >
        {{ operation.processing ? 'Checking ownership…' : 'Check ownership' }}
      </button>
    </section>
  </template>
  <section v-if="verified" class="panel settings-panel">
    <h2>Continue your AI Assistant setup</h2>
    <p>
      Continue to billing to start an eligible free trial or review your subscription. Verification does not
      start your trial clock.
    </p>
    <Link
      class="button button-primary"
      :href="`/organizations/${organization.id}/billing?product_website=${website.id}`"
      >Continue setup</Link
    >
  </section>
  <PageNotice v-if="copyStatus" role="status" class="notice">{{ copyStatus }}</PageNotice>
</template>
