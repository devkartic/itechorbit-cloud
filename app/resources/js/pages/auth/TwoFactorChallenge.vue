<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { computed, nextTick, onMounted, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ShieldCheck } from 'lucide-vue-next';
const recovery = ref(false);
const form = useForm({ code: '', recovery_code: '' });
const input = ref<HTMLInputElement | null>(null);
const error = computed(() => form.errors.code || form.errors.recovery_code);
onMounted(() => input.value?.focus());
async function switchMode() {
  recovery.value = !recovery.value;
  form.reset();
  form.clearErrors();
  await nextTick();
  input.value?.focus();
}
function submit() {
  form.post('/two-factor-challenge', {
    onFinish: () => {
      form.reset();
      input.value?.focus();
    },
  });
}
</script>
<template>
  <Head title="Verify sign-in" />
  <span class="auth-symbol"><ShieldCheck :size="26" /></span>
  <p class="eyebrow">ACCOUNT SECURITY</p>
  <h2>Verify your sign-in.</h2>
  <p class="auth-description">
    {{
      recovery
        ? 'Enter one of your saved recovery codes.'
        : 'Enter the six-digit code from your authenticator app.'
    }}
  </p>
  <form :aria-busy="form.processing" @submit.prevent="submit">
    <div class="field">
      <label :for="recovery ? 'recovery-code' : 'challenge-code'">{{
        recovery ? 'Recovery code' : 'Authenticator code'
      }}</label
      ><input
        :key="recovery ? 'recovery' : 'authenticator'"
        ref="input"
        :id="recovery ? 'recovery-code' : 'challenge-code'"
        :name="recovery ? 'recovery_code' : 'code'"
        v-model="form[recovery ? 'recovery_code' : 'code']"
        :inputmode="recovery ? 'text' : 'numeric'"
        :autocomplete="recovery ? 'off' : 'one-time-code'"
        :pattern="recovery ? undefined : '[0-9]{6}'"
        :aria-invalid="!!error"
        :aria-describedby="error ? 'challenge-error' : undefined"
        required
      />
      <PageNotice v-if="error" id="challenge-error" class="field-error" role="alert">{{ error }}</PageNotice>
    </div>
    <button class="button button-primary full-width" :disabled="form.processing">
      {{ form.processing ? 'Verifying…' : 'Verify' }}
    </button>
  </form>
  <p class="auth-bottom">
    <button type="button" class="small-link" :disabled="form.processing" @click="switchMode">
      {{ recovery ? 'Use authenticator' : 'Use recovery code' }}
    </button>
    <span aria-hidden="true"> · </span>
    <Link
      href="/two-factor-challenge/cancel"
      method="post"
      as="button"
      class="small-link"
      :disabled="form.processing"
      >Back to login</Link
    >
  </p>
</template>
