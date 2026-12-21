<script setup lang="ts">
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import type { SharedProps } from '@/types';
const page = usePage<SharedProps>();
const props = defineProps<{
  modelValue: string[];
  catalog: Record<string, string>;
  eligible: string[];
  readOnly?: boolean;
  search?: string;
}>();
const emit = defineEmits<{ 'update:modelValue': [value: string[]] }>();
const rows = computed(() =>
  [...new Set(Object.keys(props.catalog).map((code) => code.slice(0, code.lastIndexOf('.'))))].filter(
    (row) =>
      !props.search ||
      feature(row).toLowerCase().includes(props.search.toLowerCase()) ||
      row.toLowerCase().includes(props.search.toLowerCase()) ||
      Object.entries(props.catalog).some(
        ([code, label]) =>
          code.slice(0, code.lastIndexOf('.')) === row &&
          label.toLowerCase().includes(props.search!.toLowerCase()),
      ),
  ),
);
const actions = ['view', 'create', 'update', 'delete'];
const additional = (row: string) =>
  Object.keys(props.catalog).filter(
    (entry) => entry.slice(0, entry.lastIndexOf('.')) === row && !actions.includes(entry.split('.').at(-1)!),
  );
const feature = (row: string) =>
  page.props.permissionFeatures?.[row]?.label ||
  row
    .replace(/^platform\./, '')
    .replaceAll('.', ' / ')
    .replaceAll('-', ' ');
const purpose = (row: string) => page.props.permissionFeatures?.[row]?.description || '';
const code = (row: string, action: string) => `${row}.${action}`;
const rowCodes = (row: string) =>
  Object.keys(props.catalog).filter(
    (entry) =>
      entry.startsWith(row + '.') &&
      entry.slice(0, entry.lastIndexOf('.')) === row &&
      props.eligible.includes(entry),
  );
const selected = (row: string) =>
  rowCodes(row).length > 0 && rowCodes(row).every((entry) => props.modelValue.includes(entry));
function toggle(entries: string[], enabled: boolean) {
  if (props.readOnly) return;
  const next = new Set(props.modelValue);
  for (const entry of entries) {
    if (!props.eligible.includes(entry)) continue;
    if (enabled) next.add(entry);
    else next.delete(entry);
  }
  emit('update:modelValue', [...next]);
}
</script>
<template>
  <div class="permission-matrix">
    <div class="panel-heading">
      <strong>{{ modelValue.length }} permissions selected</strong
      ><button
        v-if="!readOnly"
        type="button"
        class="small-link"
        @click="
          emit(
            'update:modelValue',
            modelValue.filter((entry) => !eligible.includes(entry)),
          )
        "
      >
        Clear eligible selection
      </button>
    </div>
    <div class="table-scroll" role="region" aria-label="Permission actions" tabindex="0">
      <table class="resource-table">
        <caption class="sr-only">
          Permissions by module and action. Unavailable actions cannot be selected.
        </caption>
        <thead>
          <tr>
            <th scope="col">Feature</th>
            <th v-for="action in actions" :key="action" scope="col">
              {{ action === 'update' ? 'Edit' : action.charAt(0).toUpperCase() + action.slice(1) }}
            </th>
            <th scope="col">Additional permissions</th>
            <th scope="col">All</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row">
            <th scope="row">
              <span>{{ feature(row) }}</span
              ><small v-if="purpose(row)" class="permission-feature-help">{{ purpose(row) }}</small>
            </th>
            <td v-for="action in actions" :key="action">
              <input
                v-if="catalog[code(row, action)]"
                type="checkbox"
                :checked="modelValue.includes(code(row, action))"
                :disabled="readOnly || !eligible.includes(code(row, action))"
                :aria-label="catalog[code(row, action)]"
                :title="
                  eligible.includes(code(row, action))
                    ? catalog[code(row, action)]
                    : 'Outside your eligible delegation scope'
                "
                @change="toggle([code(row, action)], ($event.target as HTMLInputElement).checked)"
              /><span v-else aria-label="Not available">—</span>
            </td>
            <td class="permission-additional">
              <div v-if="additional(row).length" class="permission-extra-list">
                <label v-for="entry in additional(row)" :key="entry"
                  ><input
                    type="checkbox"
                    :checked="modelValue.includes(entry)"
                    :disabled="readOnly || !eligible.includes(entry)"
                    :aria-label="catalog[entry]"
                    @change="toggle([entry], ($event.target as HTMLInputElement).checked)"
                  /><span>{{ catalog[entry] }}</span></label
                >
              </div>
              <span v-else>—</span>
            </td>
            <td>
              <input
                type="checkbox"
                :indeterminate="!selected(row) && rowCodes(row).some((entry) => modelValue.includes(entry))"
                :checked="selected(row)"
                :disabled="readOnly || !rowCodes(row).length"
                :aria-label="`Select all available ${feature(row)} actions`"
                @change="toggle(rowCodes(row), ($event.target as HTMLInputElement).checked)"
              />
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="!rows.length" class="inline-empty">No matching features. Try another search.</p>
    <p class="access-secondary">
      Only registered actions are shown. Subscription eligibility, platform limits and server authorization
      are still enforced when an action runs.
    </p>
  </div>
</template>
