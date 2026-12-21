<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import InputField from '@/components/InputField.vue';
import FormErrors from '@/components/FormErrors.vue';
import type { SharedProps } from '@/types';
const props = defineProps<{ organization: { id: string; name: string } | null; needsMfa: boolean }>();
const page = usePage<SharedProps>();
const form = useForm({ name: props.organization?.name || '' });
function save() {
  if (props.organization) form.patch(`/organizations/${props.organization.id}/draft`);
  else form.post('/organizations');
}
</script>
<template>
  <Head :title="organization ? 'Organization setup' : 'Dashboard'" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">CLOUD WORKSPACE</p>
      <h1>{{ organization ? 'Organization setup' : 'Dashboard' }}</h1>
      <p>{{ organization?.name || 'Set up your account and explore what you can build.' }}</p>
    </div>
  </div>
  <section v-if="needsMfa" class="panel settings-panel">
    <h2>Protect your Cloud administration access</h2>
    <p>
      Your Cloud role requires an authenticator. Confirm enrollment and save your recovery codes before
      administration.
    </p>
    <Link href="/settings/security" class="button button-primary">Set up account security</Link>
  </section>
  <section v-else-if="!page.props.auth.user?.email_verified_at" class="panel settings-panel">
    <h2>Complete your email verification</h2>
    <p>Once verified, you can create an organization, add your website and choose a subscription.</p>
    <Link href="/email/verify" class="button button-outline">Review verification steps</Link>
  </section>
  <section v-else class="panel settings-panel">
    <h2>{{ organization ? 'Organization draft' : 'Start with your organization' }}</h2>
    <p>
      Create an organization to manage your websites and services. Creating an organization does not start
      billing.
    </p>
    <form v-if="organization || !page.props.workspaceContext?.organizations.length" @submit.prevent="save">
      <InputField
        id="draft-name"
        v-model="form.name"
        label="Organization name"
        autocomplete="organization"
        :error="form.errors.name"
      />
      <FormErrors
        :errors="Object.fromEntries(Object.entries(form.errors).filter(([key]) => key !== 'name'))"
      />
      <button class="button button-primary" :disabled="form.processing">
        {{ organization ? 'Save draft' : 'Create organization' }}
      </button>
    </form>
    <Link v-else href="/organizations" class="button button-primary">Open your organization draft</Link>
  </section>
  <section class="panel settings-panel">
    <h2>Find the right service</h2>
    <p>Browse available plans while you finish setting up. Browsing does not start billing.</p>
    <Link href="/plans" class="button button-outline">Browse plans</Link>
  </section>
</template>
