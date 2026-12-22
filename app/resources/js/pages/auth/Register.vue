<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowRight, Sparkles } from 'lucide-vue-next';
import InputField from '@/components/InputField.vue';
const form = useForm({ name: '', email: '', password: '', password_confirmation: '' });
const submit = () =>
  form.post('/register', { onFinish: () => form.reset('password', 'password_confirmation') });
</script>
<template>
  <Head title="Create your account" /><span class="auth-symbol"><Sparkles :size="26" /></span>
  <p class="eyebrow">ROOM FOR YOUR NEXT IDEA</p>
  <h2>Build what’s next.</h2>
  <p class="auth-description">Create your independent iTechOrbit Cloud account.</p>
  <form novalidate @submit.prevent="submit">
    <InputField
      id="name"
      v-model="form.name"
      label="Your name"
      autocomplete="name"
      :error="form.errors.name"
    /><InputField
      id="email"
      v-model="form.email"
      label="Email address"
      type="email"
      autocomplete="email"
      :error="form.errors.email"
    /><InputField
      id="password"
      v-model="form.password"
      label="Password"
      type="password"
      autocomplete="new-password"
      :error="form.errors.password"
    />
    <p class="input-hint">Use at least 12 characters, with uppercase, lowercase, a number and a symbol.</p>
    <InputField
      id="password_confirmation"
      v-model="form.password_confirmation"
      label="Confirm password"
      type="password"
      autocomplete="new-password"
      :error="form.errors.password_confirmation"
    /><button class="button button-primary full-width" :disabled="form.processing">
      {{ form.processing ? 'Creating account…' : 'Create your account' }}<ArrowRight :size="17" />
    </button>
  </form>
  <p class="auth-bottom">Already have an account? <Link href="/login">Sign in</Link></p>
</template>
