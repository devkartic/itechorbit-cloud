<script setup lang="ts">
import { readableLabel } from '@/lib/management';
defineProps<{ value: string }>();
</script>
<template>
  <span class="badge management-status" :data-status="value">{{ readableLabel(value) }}</span>
</template>
