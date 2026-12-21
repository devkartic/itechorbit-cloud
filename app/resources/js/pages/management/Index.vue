<script setup lang="ts">
import { ref, onMounted, onBeforeUnmount } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import PageHeading from '@/components/management/PageHeading.vue';
import FilterBar from '@/components/management/FilterBar.vue';
import DataTable from '@/components/management/DataTable.vue';
import { contextualUrl, type Column, type Filter, type Filters, type Pagination } from '@/lib/management';
defineProps<{
  title: string;
  note?: string;
  resource: string;
  organization: { id: string; name: string } | null;
  base: string;
  columns: Column[];
  rows: Pagination;
  filters: Filters;
  states: string[];
  extraFilters: Filter[];
  tools: { label: string; href: string }[];
  createUrl: string | null;
}>();
const page = usePage();
const busy = ref(false);
let start: (() => void) | undefined;
let finish: (() => void) | undefined;
onMounted(() => {
  start = router.on('start', () => (busy.value = true));
  finish = router.on('finish', () => (busy.value = false));
});
onBeforeUnmount(() => {
  start?.();
  finish?.();
});
</script>
<template>
  <Head :title="title" /><PageHeading :title="title" :organization="organization"
    ><Link
      v-for="tool in tools"
      :key="tool.label"
      :href="contextualUrl(tool.href, page.url)"
      class="button button-outline"
      >{{ tool.label }}</Link
    ><Link v-if="createUrl" :href="contextualUrl(createUrl, page.url)" class="button button-primary"
      >Create new</Link
    ></PageHeading
  >
  <p v-if="note" class="management-list-note">{{ note }}</p>
  <FilterBar
    :base="base"
    :filters="filters"
    :states="states"
    :extra-filters="extraFilters"
    :busy="busy"
    :search-label="resource === 'conversations' ? 'Conversation ID' : undefined"
  /><DataTable :title="title" :base="base" :filters="filters" :columns="columns" :rows="rows" :busy="busy" />
</template>
