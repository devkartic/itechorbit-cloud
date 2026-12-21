<script setup lang="ts">
import { computed, nextTick, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck } from 'lucide-vue-next';
import { reportedErrors } from '@/lib/pageFeedback';
const page = usePage();
const errors = computed(() => [
  ...new Set([
    ...reportedErrors.value,
    ...Object.values((page.props.errors || {}) as Record<string, string | string[]>)
      .flat()
      .filter((value): value is string => typeof value === 'string' && !!value),
  ]),
]);
const status = computed(() => {
  const flash = page.props.flash as { status?: string } | undefined;
  return flash?.status === 'verification-link-sent'
    ? 'Verification email requested. Check your inbox shortly.'
    : flash?.status;
});
watch(
  () => errors.value.join('|'),
  async (value) => {
    if (!value) return;
    await nextTick();
    document.getElementById('page-feedback-errors')?.focus({ preventScroll: true });
    document.getElementById('page-feedback')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  },
);
</script>
<template>
  <div id="page-feedback" class="page-feedback" aria-label="Page notifications">
    <section
      v-if="errors.length"
      id="page-feedback-errors"
      class="page-alert page-alert--error"
      role="alert"
      tabindex="-1"
    >
      <CircleAlert :size="20" aria-hidden="true" />
      <div>
        <strong>Please review the following</strong>
        <p v-for="message in errors" :key="message">{{ message }}</p>
      </div>
    </section>
    <section v-if="status && !errors.length" class="page-alert page-alert--success" role="status">
      <CircleCheck :size="20" aria-hidden="true" />
      <p>{{ status }}</p>
    </section>
    <div id="page-notices"></div>
  </div>
</template>
