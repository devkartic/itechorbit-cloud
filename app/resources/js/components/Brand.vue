<script setup lang="ts">
import { Cloud } from 'lucide-vue-next';
defineProps<{ compact?: boolean }>();
</script>
<template>
  <span class="brand" aria-label="iTechOrbit Cloud">
    <span class="brand-word"
      >iTech<span class="brand-orbit">Orbit</span
      ><Cloud class="brand-cloud" :size="23" :stroke-width="1.7" aria-hidden="true"
    /></span>
    <span v-if="!compact" class="brand-tagline">CLOUD · ENGINEERING WITH AI</span>
  </span>
</template>
