<script setup lang="ts">
import SearchSelect from '@/components/SearchSelect.vue';
import { reactive, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
import { readableLabel, type Filter, type Filters } from '@/lib/management';
const props = defineProps<{
  base: string;
  filters: Filters;
  states: string[];
  extraFilters: Filter[];
  busy: boolean;
  searchLabel?: string;
}>();
const page = usePage();
const defaults = () =>
  Object.fromEntries(
    ['search', 'state', 'from', 'to', ...props.extraFilters.map((item) => item.key)].map((key) => [key, '']),
  );
const data = reactive<Filters>({ ...defaults(), ...props.filters });
watch(
  () => props.filters,
  (value) => {
    for (const key of Object.keys(data)) delete data[key];
    Object.assign(data, defaults(), value);
  },
  { deep: true },
);
function apply() {
  const query = Object.fromEntries(
    Object.entries(data).filter(([, value]) => value !== '' && value !== null && value !== undefined),
  );
  delete query.page;
  router.get(props.base, query, { preserveState: true, preserveScroll: true });
}
</script>
<template>
  <form class="panel management-filters" aria-label="List filters" @submit.prevent="apply">
    <div class="management-filter-grid">
      <div class="field">
        <label for="list-search">{{ searchLabel || 'Search' }}</label
        ><input
          id="list-search"
          v-model="data.search"
          type="search"
          maxlength="100"
          :placeholder="searchLabel || 'Search records…'"
        />
      </div>
      <div v-if="states.length" class="field">
        <label for="list-state">Status</label
        ><SearchSelect id="list-state" v-model="data.state">
          <option value="">All statuses</option>
          <option v-for="state in states" :key="state" :value="state">
            {{ readableLabel(state) }}
          </option>
        </SearchSelect>
      </div>
      <div v-for="filter in extraFilters" :key="filter.key" class="field">
        <label :for="`filter-${filter.key}`">{{ filter.label }}</label
        ><SearchSelect v-if="filter.options" :id="`filter-${filter.key}`" v-model="data[filter.key]">
          <option value="">All</option>
          <option v-for="option in filter.options" :key="option.value" :value="option.value">
            {{ option.label }}
          </option></SearchSelect
        ><input v-else :id="`filter-${filter.key}`" v-model="data[filter.key]" />
      </div>
      <div class="field">
        <label for="filter-from">From date (UTC)</label
        ><input id="filter-from" v-model="data.from" type="date" />
      </div>
      <div class="field">
        <label for="filter-to">To date (UTC)</label><input id="filter-to" v-model="data.to" type="date" />
      </div>
      <div class="field">
        <label for="filter-size">Rows per page</label
        ><SearchSelect id="filter-size" v-model="data.per_page">
          <option :value="25">25</option>
          <option :value="50">50</option>
          <option :value="100">100</option>
        </SearchSelect>
      </div>
    </div>
    <FormErrors :errors="(page.props.errors || {}) as Record<string, string>" />
    <div class="button-row">
      <button class="button button-primary" :disabled="busy">Apply filters</button
      ><button
        type="button"
        class="button button-outline"
        :disabled="busy"
        @click="router.get(base, {}, { preserveScroll: true })"
      >
        Reset
      </button>
    </div>
  </form>
</template>
