<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
const props = defineProps<{ expiresAt: string }>();
const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
  timer = setInterval(() => (now.value = Date.now()), 30000);
});
onUnmounted(() => clearInterval(timer));
const remaining = computed(() =>
  Math.max(0, Math.ceil((new Date(props.expiresAt).getTime() - now.value) / 60000)),
);
</script>
<template>
  <p role="status" class="notice">
    {{
      remaining
        ? `${Math.floor(remaining / 1440)} days ${Math.floor((remaining % 1440) / 60)} hours ${remaining % 60} minutes remaining in your trial`
        : 'Trial expired. Your account and billing settings remain available.'
    }}
  </p>
</template>
