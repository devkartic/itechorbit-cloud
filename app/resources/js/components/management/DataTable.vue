<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import ActionIcon from './ActionIcon.vue';
import StatusBadge from './StatusBadge.vue';
import { display, type Column, type Filters, type Pagination } from '@/lib/management';
const props = defineProps<{
  title: string;
  columns: Column[];
  rows: Pagination;
  base: string;
  filters: Filters;
  busy: boolean;
}>();
const page = usePage();
function summary(value: unknown, key: string): string {
  const text = display(value, key).replace(/\s+/g, ' ').trim();
  return text.length > 140 ? text.slice(0, 137) + '…' : text;
}
function isDate(value: unknown, key: string): value is string {
  return typeof value === 'string' && /(_at|_end)$/.test(key) && !Number.isNaN(Date.parse(value));
}
function sort(column: Column) {
  router.get(
    props.base,
    {
      ...props.filters,
      page: 1,
      sort: column.key,
      direction: props.filters.sort === column.key && props.filters.direction === 'asc' ? 'desc' : 'asc',
    },
    { preserveState: true, preserveScroll: true },
  );
}
</script>
<template>
  <section class="panel management-table" :aria-busy="busy">
    <div class="panel-heading">
      <h2>{{ title }}</h2>
      <span class="muted-small">{{ rows.total }} matching records</span>
    </div>
    <p v-if="busy" class="management-loading" role="status">Loading records…</p>
    <div class="table-scroll" role="region" :aria-label="`${title} table`" tabindex="0">
      <table class="resource-table">
        <caption class="sr-only">
          {{
            title
          }}
        </caption>
        <thead>
          <tr>
            <th
              v-for="column in columns"
              :key="column.key"
              scope="col"
              :aria-sort="
                filters.sort === column.key
                  ? filters.direction === 'asc'
                    ? 'ascending'
                    : 'descending'
                  : undefined
              "
            >
              <button v-if="column.sortable" type="button" class="management-sort" @click="sort(column)">
                {{ column.label
                }}<span aria-hidden="true">{{
                  filters.sort === column.key ? (filters.direction === 'asc' ? ' ↑' : ' ↓') : ' ↕'
                }}</span></button
              ><span v-else>{{ column.label }}</span>
            </th>
            <th scope="col">Actions</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows.data" :key="row.id">
            <td v-for="column in columns" :key="column.key" :class="`management-column-${column.key}`">
              <StatusBadge v-if="column.key === 'state' && row.state" :value="String(row.state)" />
              <time
                v-else-if="isDate(row[column.key], column.key)"
                :datetime="String(row[column.key])"
                class="management-date"
                :title="display(row[column.key], column.key)"
              >
                {{ new Date(String(row[column.key])).toLocaleDateString() }}
                <small>{{
                  new Date(String(row[column.key])).toLocaleTimeString([], {
                    hour: '2-digit',
                    minute: '2-digit',
                  })
                }}</small> </time
              ><span v-else class="management-cell">{{ summary(row[column.key], column.key) }}</span>
            </td>
            <td>
              <div class="management-row-actions" aria-label="Record actions">
                <ActionIcon
                  v-for="action in row.actions"
                  :key="action.label"
                  :action="action"
                  :back="page.url"
                  :context="String(row.name || row.title || row.id)"
                />
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-if="!rows.data.length" class="management-empty">
      <h3>
        {{
          Object.entries(filters).some(
            ([key, value]) => !['sort', 'direction', 'per_page'].includes(key) && value,
          )
            ? 'No matching records'
            : 'No records yet'
        }}
      </h3>
      <p>Adjust your filters or use the available create action.</p>
    </div>
    <nav class="management-pagination" aria-label="Table pagination">
      <span>{{ rows.from || 0 }}–{{ rows.to || 0 }} of {{ rows.total }}</span>
      <div class="button-row button-row--inline">
        <Link
          v-if="rows.prev_page_url"
          :href="rows.prev_page_url"
          class="button button-outline"
          preserve-scroll
          >Previous</Link
        ><span>Page {{ rows.current_page }} of {{ rows.last_page }}</span
        ><Link
          v-if="rows.next_page_url"
          :href="rows.next_page_url"
          class="button button-outline"
          preserve-scroll
          >Next</Link
        >
      </div>
    </nav>
  </section>
</template>
