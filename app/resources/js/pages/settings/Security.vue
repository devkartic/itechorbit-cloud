<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { privateJson } from '@/lib/privateJson';
const props = defineProps<{ security: { enabled: boolean; required: boolean } }>();
const enabled = ref(props.security.enabled);
const qr = ref('');
const recovery = ref<string[]>([]);
const code = ref('');
const error = ref('');
const status = ref('');
const busy = ref(false);
async function read(url: string) {
  const response = await fetch(url, {
    headers: { Accept: 'application/json' },
    credentials: 'same-origin',
    cache: 'no-store',
  });
  if (!response.ok)
    throw new Error(
      response.status === 423
        ? 'Confirm your password before continuing.'
        : 'Unable to load security information.',
    );
  return response.json();
}
async function run(operation: () => Promise<void>) {
  busy.value = true;
  error.value = '';
  status.value = '';
  try {
    await operation();
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : 'Unable to complete this request.';
  } finally {
    busy.value = false;
  }
}
function setup() {
  return run(async () => {
    await privateJson('/user/two-factor-authentication', {});
    const result = await read('/user/two-factor-qr-code');
    qr.value = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(result.svg);
  });
}
function confirm() {
  return run(async () => {
    await privateJson('/user/confirmed-two-factor-authentication', { code: code.value });
    enabled.value = true;
    qr.value = '';
    code.value = '';
    recovery.value = await read('/user/two-factor-recovery-codes');
    status.value = 'Authenticator enabled. Save your recovery codes privately.';
  });
}
function showRecovery(regenerate = false) {
  if (regenerate && !window.confirm('Replace your recovery codes? Previously saved codes will stop working.'))
    return;
  return run(async () => {
    if (regenerate) await privateJson('/user/two-factor-recovery-codes', {});
    recovery.value = await read('/user/two-factor-recovery-codes');
    if (regenerate) status.value = 'New recovery codes generated. Previous codes are no longer valid.';
  });
}
function disable() {
  if (!window.confirm('Disable your authenticator? Your next sign-in will use your password only.')) return;
  return run(async () => {
    await privateJson('/user/two-factor-authentication', {}, 'DELETE');
    enabled.value = false;
    recovery.value = [];
    qr.value = '';
    status.value = 'Two-factor authentication disabled.';
  });
}
</script>
<template>
  <Head title="Account security" />
  <section class="panel settings-panel">
    <p class="eyebrow">ACCOUNT SECURITY</p>
    <h1>Protect your account</h1>
    <p>
      <strong>Authenticator: {{ enabled ? 'Enabled' : 'Disabled' }}</strong>
    </p>
    <p>
      {{
        security.required
          ? 'Your Cloud role requires an authenticator before administration. You cannot disable it while holding a Cloud role.'
          : 'Two-factor authentication is optional. Enable it to add an authenticator check to sign-in.'
      }}
    </p>
    <p>Confirm your password before managing your authenticator or recovery codes.</p>
    <div class="button-row security-actions">
      <Link href="/settings/security/confirm" class="button button-outline">Confirm password</Link>
      <button v-if="!enabled" class="button button-primary" :disabled="busy" @click="setup">
        Set up authenticator
      </button>
      <template v-else>
        <button class="button button-outline" :disabled="busy" @click="showRecovery()">
          Show recovery codes
        </button>
        <button class="button button-outline" :disabled="busy" @click="showRecovery(true)">
          Regenerate recovery codes
        </button>
        <button v-if="!security.required" class="button button-outline" :disabled="busy" @click="disable">
          Disable authenticator
        </button>
      </template>
      <Link href="/logout" method="post" as="button" class="button button-outline" :disabled="busy"
        >Sign out and return to login</Link
      >
    </div>
    <PageNotice v-if="error" role="alert" class="notice">{{ error }}</PageNotice>
    <PageNotice v-if="status" role="status" class="notice">{{ status }}</PageNotice>
    <template v-if="qr">
      <p>Scan this QR code with your authenticator app, then enter its current six-digit code.</p>
      <img :src="qr" alt="Authenticator enrollment QR code" width="220" height="220" />
      <form @submit.prevent="confirm">
        <div class="field">
          <label for="mfa-code">Authenticator code</label
          ><input
            id="mfa-code"
            v-model="code"
            inputmode="numeric"
            autocomplete="one-time-code"
            pattern="[0-9]{6}"
            maxlength="6"
            required
          />
        </div>
        <button class="button button-primary" :disabled="busy">Confirm enrollment</button>
      </form>
    </template>
    <div v-if="recovery.length">
      <h2>Save your recovery codes privately</h2>
      <p>Each code works once in place of your authenticator. These codes are not emailed to you.</p>
      <ul>
        <li v-for="item in recovery" :key="item">
          <code>{{ item }}</code>
        </li>
      </ul>
      <button class="button button-outline" @click="recovery = []">Hide recovery codes</button>
    </div>
  </section>
  <section class="panel settings-panel">
    <h2>Understand account recovery</h2>
    <p>
      Forgot password sends a password-reset link to your email. Resetting your password keeps your
      authenticator enabled.
    </p>
    <p>
      If your authenticator is unavailable, choose a saved recovery code at sign-in. If you lose both, contact
      your platform operator for identity verification and assisted recovery.
    </p>
    <Link href="/dashboard" class="button button-outline">Return to Cloud workspace</Link>
  </section>
</template>
