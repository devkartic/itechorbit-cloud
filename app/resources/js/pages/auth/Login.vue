<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { ArrowRight, ShieldCheck } from 'lucide-vue-next';
import InputField from '@/components/InputField.vue';
import type { SharedProps } from '@/types';
const page = usePage<SharedProps>();
const form = useForm({ email: '', password: '', remember: false });
const submit = () => form.post('/login', { onFinish: () => form.reset('password') });
</script>
<template>
  <Head title="Welcome back" /><span class="auth-symbol"><ShieldCheck :size="26" /></span>
  <p class="eyebrow">YOUR CLOUD WORKSPACE</p>
  <h2>Welcome back.</h2>
  <p class="auth-description">A clear space for your next big idea.</p>
  <PageNotice v-if="page.props.flash.status" class="notice" role="status">{{
    page.props.flash.status
  }}</PageNotice>
  <form novalidate @submit.prevent="submit">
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
      label="Password"
      type="password"
      autocomplete="current-password"
      :error="form.errors.password"
    />
    <div class="form-row">
      <label class="checkbox-label"
        ><input v-model="form.remember" type="checkbox" name="remember" /> Remember me</label
      ><Link href="/forgot-password" class="small-link">Forgot password?</Link>
    </div>
    <button class="button button-primary full-width" :disabled="form.processing">
      {{ form.processing ? 'Signing in…' : 'Sign in to your workspace' }}<ArrowRight :size="17" />
    </button>
  </form>
  <p class="auth-bottom">New here? <Link href="/register">Create an account</Link></p>
</template>
