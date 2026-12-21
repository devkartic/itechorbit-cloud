<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
const form = useForm({ password: '' });
</script>
<template>
  <Head title="Confirm your password" />
  <p class="eyebrow">PROTECTED ACTION</p>
  <h2>Confirm it’s you.</h2>
  <p class="auth-description">Confirm your password to continue to the requested action.</p>
  <form @submit.prevent="form.post('/user/confirm-password', { onFinish: () => form.reset('password') })">
    <div class="field">
      <label for="confirm-password">Current password</label
      ><input
        id="confirm-password"
        v-model="form.password"
        name="password"
        type="password"
        autocomplete="current-password"
        :aria-invalid="!!form.errors.password"
        autofocus
        required
      />
    </div>
    <FormErrors :errors="form.errors" />
    <button class="button button-primary full-width" :disabled="form.processing">
      {{ form.processing ? 'Confirming…' : 'Confirm password' }}
    </button>
  </form>
</template>
