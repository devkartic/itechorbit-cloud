<script setup lang="ts">
import { onMounted, ref, useAttrs } from 'vue';
defineOptions({ inheritAttrs: false });
const attrs = useAttrs();
const targetReady = ref(false);
onMounted(() => {
  targetReady.value = !!document.getElementById('page-notices');
});
</script>
<template>
  <Teleport to="#page-notices" :disabled="!targetReady"
    ><div class="notice page-notice" role="status" v-bind="attrs"><slot /></div
  ></Teleport>
</template>
