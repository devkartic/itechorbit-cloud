<script setup lang="ts">
import { Cloud } from 'lucide-vue-next';
</script>
<template>
  <div class="orbit-art" aria-hidden="true">
    <div class="orbit orbit-one"></div>
    <div class="orbit orbit-two"></div>
    <div class="orbit orbit-three"></div>
    <div class="orbit-core">
      <Cloud :size="46" :stroke-width="1.5" />
    </div>
    <span class="orbit-satellite"></span>
  </div>
</template>
