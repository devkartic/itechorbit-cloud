<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { onMounted, ref } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import type { SharedProps } from '@/types';
import { privateJson } from '@/lib/privateJson';
const page = usePage<SharedProps>();
const token = ref('');
const error = ref('');
const busy = ref(false);
const invitation = ref<{ email: string; workspace: string; role: string } | null>(null);
const name = ref('');
const password = ref('');
const confirmation = ref('');
onMounted(async () => {
  token.value = new URLSearchParams(window.location.hash.slice(1)).get('token') || '';
  if (!token.value) {
    error.value = 'Open the complete invitation link from your email.';
    return;
  }
  try {
    invitation.value = await privateJson('/invitations/inspect', { token: token.value });
  } catch {
    error.value = 'This invitation is unavailable, expired or revoked. Ask its sender for a new invitation.';
  }
});
async function accept() {
  busy.value = true;
  error.value = '';
  try {
    const result = await privateJson('/invitations/accept', {
      token: token.value,
      name: name.value,
      password: password.value,
      password_confirmation: confirmation.value,
    });
    password.value = confirmation.value = '';
    window.location.replace(result.redirect);
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : 'Unable to accept invitation.';
  } finally {
    busy.value = false;
  }
}
</script>
<template>
  <Head title="Accept invitation" />
  <section class="panel settings-panel">
    <p class="eyebrow">YOUR NEXT WORKSPACE</p>
    <h1>You’re invited.</h1>
    <PageNotice v-if="error" class="notice" role="alert">{{ error }}</PageNotice>
    <template v-if="invitation"
      ><h2>{{ invitation.workspace }}</h2>
      <p>{{ invitation.email }} · {{ invitation.role }}</p>
      <p>Accepting grants only the access shown for this workspace.</p>
      <form @submit.prevent="accept">
        <template v-if="!page.props.auth.user"
          ><div class="field">
            <label for="invite-name">Your name</label
            ><input id="invite-name" v-model="name" autocomplete="name" required maxlength="100" />
          </div>
          <div class="field">
            <label for="invite-password">Choose password</label
            ><input
              id="invite-password"
              v-model="password"
              type="password"
              autocomplete="new-password"
              required
              minlength="12"
            />
          </div>
          <div class="field">
            <label for="invite-confirmation">Confirm password</label
            ><input
              id="invite-confirmation"
              v-model="confirmation"
              type="password"
              autocomplete="new-password"
              required
            />
          </div>
          <p>Use at least 12 characters with uppercase, lowercase, a number and a symbol.</p>
          <p>
            Already have an account?
            <Link href="/login" target="_blank" rel="noopener">Sign in in another tab</Link>, then refresh
            this invitation.
          </p></template
        >
        <p v-else>Signed in as {{ page.props.auth.user.email }}. The invited email must match.</p>
        <button class="button button-primary" :disabled="busy">
          {{ busy ? 'Accepting…' : 'Accept invitation' }}
        </button>
      </form></template
    >
  </section>
</template>
