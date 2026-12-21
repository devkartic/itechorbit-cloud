import { ref } from 'vue';
import { privateJson, PrivateRequestError } from '@/lib/privateJson';

export function useEmailVerification() {
  const busy = ref(false);
  const status = ref('');
  const error = ref('');

  async function resend() {
    if (busy.value) return;
    busy.value = true;
    status.value = '';
    error.value = '';
    try {
      await privateJson('/email/verification-notification', {});
      status.value = 'Verification email requested. Check your inbox and spam folder.';
    } catch (failure) {
      error.value =
        failure instanceof PrivateRequestError && failure.status === 429
          ? 'Too many requests. Please wait a minute before requesting another verification email.'
          : 'Unable to request a verification email. Please try again shortly.';
    } finally {
      busy.value = false;
    }
  }

  return { busy, status, error, resend };
}
