<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { Building2, ArrowUpRight, Plus } from 'lucide-vue-next';
import ActionIcon from '@/components/management/ActionIcon.vue';
import InputField from '@/components/InputField.vue';
import type { SharedProps } from '@/types';
import FormErrors from '@/components/FormErrors.vue';
defineProps<{
  organizations: { id: string; name: string; role: string; onboarding_status: string; can_edit: boolean }[];
}>();
const page = usePage<SharedProps>();
const form = useForm({ name: '' });
</script>
<template>
  <Head title="Organizations" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">A SPACE FOR EACH BUSINESS</p>
      <h1>Your organizations</h1>
      <p>Keep each team’s websites, knowledge and usage in its own workspace.</p>
    </div>
  </div>
  <div class="organization-grid">
    <section class="panel organization-list">
      <div class="panel-heading">
        <div class="section-title">
          <span class="icon-tile"><Building2 :size="20" /></span>
          <div>
            <h2>Your workspaces</h2>
            <p>Choose the business you want to work with.</p>
          </div>
        </div>
      </div>
      <div v-if="!organizations.length" class="empty-state">
        <Building2 :size="30" />
        <h2>Give your ideas a home.</h2>
        <p>
          {{
            page.props.auth.user?.email_verified_at
              ? 'Create your first organization to get started.'
              : 'Verify your email before creating your first organization.'
          }}
        </p>
      </div>
      <div class="organization-rows">
        <div v-for="organization in organizations" :key="organization.id" class="organization-row">
          <Link :href="`/organizations/${organization.id}/overview`"
            ><span class="avatar">{{ organization.name.charAt(0).toUpperCase() }}</span
            ><span
              ><strong>{{ organization.name }}</strong
              ><small>{{
                organization.onboarding_status === 'draft'
                  ? 'Draft · email verification required'
                  : organization.role
              }}</small></span
            ><ArrowUpRight :size="18"
          /></Link>
          <ActionIcon
            v-if="organization.can_edit"
            :action="{
              label: 'Edit organization',
              icon: 'pencil',
              href: `/organizations/${organization.id}/settings`,
            }"
            :back="page.url"
            :context="organization.name"
          />
        </div>
      </div>
    </section>
    <section v-if="page.props.auth.user?.email_verified_at" class="panel settings-panel">
      <span class="icon-tile"><Plus :size="21" /></span>
      <h2>A new organization</h2>
      <p>
        You’ll become its owner. A subscription request comes next; creating a workspace does not start
        billing.
      </p>
      <form @submit.prevent="form.post('/organizations')">
        <InputField
          id="name"
          v-model="form.name"
          label="Organization name"
          autocomplete="organization"
          :error="form.errors.name"
        /><FormErrors
          :errors="Object.fromEntries(Object.entries(form.errors).filter(([key]) => key !== 'name'))"
        /><button class="button button-primary" :disabled="form.processing">Create organization</button>
      </form>
    </section>
    <section v-else class="panel settings-panel">
      <h2>Verify your email to get started</h2>
      <p>Confirm your email ownership before creating an organization or making changes.</p>
      <Link href="/email/verify" class="button button-outline">Review verification steps</Link>
    </section>
  </div>
</template>
