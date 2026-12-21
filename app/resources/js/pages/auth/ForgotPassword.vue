<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Mail } from 'lucide-vue-next';
import InputField from '@/components/InputField.vue';
defineProps<{ status?: string }>();
const form = useForm({ email: '' });
</script>
<template>
  <Head title="Reset your password" /><span class="auth-symbol"><Mail :size="26" /></span>
  <h2>Let’s get you back in.</h2>
  <p class="auth-description">
    Enter your email and we’ll send a password reset link if an eligible account exists.
  </p>
  <PageNotice v-if="status" class="notice" role="status">{{ status }}</PageNotice>
  <form @submit.prevent="form.post('/forgot-password')">
    <InputField
      id="email"
      v-model="form.email"
      label="Email address"
      type="email"
      autocomplete="email"
      :error="form.errors.email"
    /><button class="button button-primary full-width" :disabled="form.processing">
      {{ form.processing ? 'Sending…' : 'Send reset link' }}
    </button>
  </form>
  <p class="auth-bottom"><Link href="/login">Back to sign in</Link></p>
</template>
