<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeading from '@/components/management/PageHeading.vue';
import InputField from '@/components/InputField.vue';
import FormErrors from '@/components/FormErrors.vue';
const props = defineProps<{
  organization: { id: string; name: string; contact_email: string | null; created_at: string };
  canUpdate: boolean;
}>();
const form = useForm({ name: props.organization.name });
</script>
<template>
  <Head title="Organization details" />
  <PageHeading
    title="Organization details"
    :organization="organization"
    :back="`/organizations/${organization.id}/overview`"
    back-label="Organization dashboard"
  />
  <section class="panel settings-panel organization-details-panel">
    <h2>Organization name</h2>
    <p>This name appears in your workspace, organization selector and billing records.</p>
    <form @submit.prevent="form.patch(`/organizations/${organization.id}/settings`)">
      <InputField
        id="organization-name"
        v-model="form.name"
        label="Organization name"
        autocomplete="organization"
        :error="form.errors.name"
        :disabled="!canUpdate || form.processing"
        :maxlength="100"
      />
      <FormErrors
        :errors="Object.fromEntries(Object.entries(form.errors).filter(([key]) => key !== 'name'))"
      />
      <div class="button-row">
        <button v-if="canUpdate" class="button button-primary" :disabled="form.processing || !form.isDirty">
          {{ form.processing ? 'Saving…' : 'Save changes' }}
        </button>
        <Link :href="`/organizations/${organization.id}/overview`" class="button button-outline"
          >Back to dashboard</Link
        >
      </div>
      <PageNotice v-if="!canUpdate" class="notice">
        You can view these details. Ask an organization owner to grant permission to edit them.
      </PageNotice>
    </form>
  </section>
  <section class="panel settings-panel">
    <h2>Organization information</h2>
    <dl class="organization-facts">
      <div>
        <dt>Created</dt>
        <dd>{{ new Date(organization.created_at).toLocaleDateString() }}</dd>
      </div>
      <div v-if="organization.contact_email">
        <dt>Registration contact</dt>
        <dd>{{ organization.contact_email }}</dd>
      </div>
    </dl>
    <p>
      Manage people and their roles under Team members and Roles. Ownership changes use the Ownership page.
    </p>
  </section>
</template>
