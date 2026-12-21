<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import InputField from '@/components/InputField.vue';
const props = defineProps<{ email: string; token: string }>();
const form = useForm({ email: props.email, token: props.token, password: '', password_confirmation: '' });
</script>
<template>
  <Head title="Choose a new password" />
  <h2>A fresh start.</h2>
  <p class="auth-description">Choose a strong password for your workspace.</p>
  <form
    @submit.prevent="
      form.post('/reset-password', { onFinish: () => form.reset('password', 'password_confirmation') })
    "
  >
    <InputField
      id="email"
      v-model="form.email"
      label="Email address"
      type="email"
      autocomplete="username"
      :error="form.errors.email"
    /><InputField
      id="password"
      v-model="form.password"
      label="New password"
      type="password"
      autocomplete="new-password"
      :error="form.errors.password"
    />
    <p class="input-hint">At least 12 characters, uppercase, lowercase, a number and a symbol.</p>
    <InputField
      id="password_confirmation"
      v-model="form.password_confirmation"
      label="Confirm new password"
      type="password"
      autocomplete="new-password"
    /><button class="button button-primary full-width" :disabled="form.processing">
      {{ form.processing ? 'Updating…' : 'Reset password' }}
    </button>
  </form>
</template>
