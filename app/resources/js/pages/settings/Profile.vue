<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { Head, Link, usePage, useForm } from '@inertiajs/vue3';
import { UserRound, LockKeyhole } from 'lucide-vue-next';
import InputField from '@/components/InputField.vue';
import type { SharedProps } from '@/types';
const page = usePage<SharedProps>();
const profile = useForm({ name: page.props.auth.user?.name || '', email: page.props.auth.user?.email || '' });
const password = useForm({ current_password: '', password: '', password_confirmation: '' });
</script>
<template>
  <Head title="Profile & security" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">YOUR ACCOUNT, IN ORDER</p>
      <h1>Profile & security</h1>
      <p>A few thoughtful details. A more secure workspace.</p>
    </div>
  </div>
  <PageNotice class="notice">
    <Link href="/settings/security" class="small-link">Manage two-factor security and recovery codes</Link>
  </PageNotice>
  <div class="settings-grid">
    <section class="panel settings-panel">
      <span class="icon-tile"><UserRound :size="21" /></span>
      <h2>Your profile</h2>
      <p>
        {{
          page.props.auth.user?.email_verified_at
            ? 'Changing your email will require verification again.'
            : 'You can correct your email address now. Verify it before changing other profile details.'
        }}
      </p>
      <form @submit.prevent="profile.patch('/settings/profile')">
        <InputField
          id="name"
          v-model="profile.name"
          label="Name"
          autocomplete="name"
          :error="profile.errors.name"
          :disabled="!page.props.auth.user?.email_verified_at"
        /><InputField
          id="email"
          v-model="profile.email"
          label="Email address"
          type="email"
          autocomplete="email"
          :error="profile.errors.email"
        /><button class="button button-primary" :disabled="profile.processing">
          {{
            profile.processing
              ? 'Saving…'
              : page.props.auth.user?.email_verified_at
                ? 'Save profile'
                : 'Update email address'
          }}
        </button>
      </form>
    </section>
    <section class="panel settings-panel">
      <span class="icon-tile"><LockKeyhole :size="21" /></span>
      <h2>A strong foundation</h2>
      <p>Use a unique password you don’t use anywhere else.</p>
      <form @submit.prevent="password.put('/settings/password', { onSuccess: () => password.reset() })">
        <InputField
          id="current_password"
          v-model="password.current_password"
          label="Current password"
          type="password"
          autocomplete="current-password"
          :error="password.errors.current_password"
        /><InputField
          id="password"
          v-model="password.password"
          label="New password"
          type="password"
          autocomplete="new-password"
          :error="password.errors.password"
        />
        <p class="input-hint">At least 12 characters, uppercase, lowercase, a number and a symbol.</p>
        <InputField
          id="password_confirmation"
          v-model="password.password_confirmation"
          label="Confirm new password"
          type="password"
          autocomplete="new-password"
        /><button class="button button-primary" :disabled="password.processing">
          {{ password.processing ? 'Updating…' : 'Update password' }}
        </button>
      </form>
    </section>
  </div>
</template>
