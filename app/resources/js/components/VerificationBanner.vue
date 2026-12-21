<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useEmailVerification } from '@/lib/useEmailVerification';
const { busy, status, error, resend } = useEmailVerification();
</script>
<template>
  <section class="notice notice--warning verification-banner" aria-label="Email verification">
    <strong>Verify your email to unlock your workspace.</strong>
    <p>
      You can browse available plans. Verify your email before creating an organization or making changes.
    </p>
    <div class="button-row">
      <button class="button button-primary" :disabled="busy" @click="resend">
        {{ busy ? 'Requesting…' : 'Resend verification email' }}
      </button>
      <Link href="/settings/profile" class="button button-outline">Change email</Link>
    </div>
    <p v-if="status" role="status">{{ status }}</p>
    <p v-if="error" class="field-error" role="alert">{{ error }}</p>
  </section>
</template>
