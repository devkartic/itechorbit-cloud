<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Trash2 } from 'lucide-vue-next';
import FormErrors from '@/components/FormErrors.vue';
import InputField from '@/components/InputField.vue';
const props = defineProps<{
  organization: { id: string; name: string };
  website: { id: string; name: string; origin: string };
  references: Record<string, number>;
}>();
const form = useForm({ confirmation: '' });
const base = `/organizations/${props.organization.id}/websites/${props.website.id}`;
</script>
<template>
  <PageNotice class="notice">
    If this website is verified, its global ownership claim remains reserved for your organization after
    deletion. Registering it again requires fresh proof; another organization must use the ownership-transfer
    process.
  </PageNotice>
  <Head title="Delete website" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization.name }} · WEBSITE MANAGEMENT</p>
      <h1>Delete website</h1>
      <p>{{ website.name }} · {{ website.origin }}</p>
    </div>
    <Link
      :href="`/organizations/${organization.id}/products/ai-assistant?product_website=${website.id}`"
      class="button button-outline"
      >Cancel</Link
    >
  </div>
  <section class="panel settings-panel">
    <h2>This permanently removes the website and its associated data.</h2>
    <p>
      Its assistants, knowledge, conversations, API keys, subscriptions, usage, purchase/payment records and
      related notifications will be deleted. This cannot be undone. Other websites and your organization’s
      members remain available. File and search-index cleanup may finish in the background. Unlinked payment
      and trial fingerprints remain to prevent payment reuse and repeated free trials.
    </p>
    <div class="table-scroll">
      <table class="resource-table">
        <thead>
          <tr>
            <th>Linked data</th>
            <th>Records</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(count, table) in references" :key="table">
            <td>{{ table.replaceAll('_', ' ') }}</td>
            <td>{{ count }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <form @submit.prevent="form.delete(base)">
      <FormErrors :errors="form.errors" /><InputField
        id="website-delete-confirmation"
        v-model="form.confirmation"
        label="Enter the exact website URL to confirm"
        :placeholder="website.origin"
      /><button
        class="button button-danger"
        :disabled="form.processing || form.confirmation !== website.origin"
      >
        <Trash2 :size="16" />{{ form.processing ? 'Deleting…' : 'Permanently delete website' }}
      </button>
    </form>
  </section>
</template>
