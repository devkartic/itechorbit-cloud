<script setup lang="ts">
import { toRef } from 'vue';
import { reportErrors } from '@/lib/pageFeedback';
const props = defineProps<{ errors: Record<string, string | undefined> }>();
reportErrors(toRef(props, 'errors'));
</script>
<template></template>
