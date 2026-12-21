<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useEmailVerification } from '@/lib/useEmailVerification';
import { MailCheck } from 'lucide-vue-next';
defineProps<{ status?: string }>();
const { busy, status: resendStatus, error, resend } = useEmailVerification();
</script>
<template>
  <Head title="Verify your email" /><span class="auth-symbol"><MailCheck :size="28" /></span>
  <h2>One small step.</h2>
  <p class="auth-description">
    Open the verification link in your email to finish setting up your account. Check your spam folder if it
    hasn’t arrived.
  </p>
  <PageNotice v-if="resendStatus || status === 'verification-link-sent'" class="notice" role="status">
    {{ resendStatus || 'A new verification email has been requested. Check your inbox shortly.' }}
  </PageNotice>
  <form @submit.prevent="resend">
    <button class="button button-primary full-width" :disabled="busy">
      {{ busy ? 'Sending…' : 'Resend verification email' }}
    </button>
    <PageNotice v-if="error" class="field-error" role="alert">
      {{ error }}
    </PageNotice>
  </form>
  <p class="auth-bottom">
    <Link href="/dashboard">Continue exploring</Link> ·
    <Link href="/settings/profile">Check your email address</Link> ·
    <Link href="/logout" method="post" as="button">Sign out</Link>
  </p>
</template>
