<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, onUpdated, ref, useAttrs, useId } from 'vue';
import { Check, ChevronDown, Search } from 'lucide-vue-next';
defineOptions({ inheritAttrs: false });
const props = defineProps<{
  modelValue?: string | number | null;
  value?: string | number | null;
  id?: string;
  disabled?: boolean;
  required?: boolean;
  name?: string;
}>();
const emit = defineEmits<{ 'update:modelValue': [value: string | number]; change: [event: Event] }>();
const attrs = useAttrs();
const uid = useId();
const controlId = computed(() => props.id || `select-${uid}`);
const native = ref<HTMLSelectElement | null>(null);
const trigger = ref<HTMLButtonElement | null>(null);
const searchInput = ref<HTMLInputElement | null>(null);
const panel = ref<HTMLElement | null>(null);
const open = ref(false);
const invalid = ref(false);
const search = ref('');
const active = ref(0);
const position = ref<Record<string, string>>({});
type Choice = { value: string; raw: string | number; label: string; disabled: boolean };
const choices = ref<Choice[]>([]);
const current = computed(() => String(props.modelValue ?? props.value ?? ''));
const selected = computed(() => choices.value.find((item) => item.value === current.value));
const filtered = computed(() =>
  choices.value.filter((item) => item.label.toLocaleLowerCase().includes(search.value.toLocaleLowerCase())),
);
function refresh() {
  const next = Array.from(native.value?.options || []).map((item) => ({
    value: item.value,
    raw: (item as HTMLOptionElement & { _value?: string | number })._value ?? item.value,
    label: item.text.trim(),
    disabled: item.disabled,
  }));
  if (JSON.stringify(next) !== JSON.stringify(choices.value)) choices.value = next;
}
function place() {
  if (!trigger.value || !open.value) return;
  const rect = trigger.value.getBoundingClientRect();
  const below = window.innerHeight - rect.bottom - 12;
  const above = rect.top - 12;
  const height = Math.min(320, Math.max(below, above));
  const upward = below < 240 && above > below;
  const width = Math.min(Math.max(rect.width, 240), window.innerWidth - 24);
  position.value = {
    left: `${Math.max(12, Math.min(rect.left, window.innerWidth - width - 12))}px`,
    width: `${width}px`,
    maxHeight: `${height}px`,
    ...(upward ? { bottom: `${window.innerHeight - rect.top + 6}px` } : { top: `${rect.bottom + 6}px` }),
  };
}
async function show() {
  if (props.disabled) return;
  refresh();
  search.value = '';
  open.value = true;
  active.value = Math.max(
    0,
    choices.value.findIndex((item) => item.value === current.value),
  );
  place();
  await nextTick();
  searchInput.value?.focus();
  scrollActive();
}
function close(restore = false) {
  open.value = false;
  if (restore) trigger.value?.focus();
}
function nativeChange(event: Event) {
  emit('change', event);
}
function select(item: Choice) {
  if (item.disabled) return;
  invalid.value = !!props.required && item.value === '';
  emit('update:modelValue', item.raw);
  if (native.value) {
    native.value.value = item.value;
    native.value.dispatchEvent(new Event('change', { bubbles: true }));
  }
  close(true);
}
function scrollActive() {
  panel.value?.querySelector(`[data-option-index="${active.value}"]`)?.scrollIntoView({ block: 'nearest' });
}
async function keys(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    close(true);
    return;
  }
  if (event.key === 'Tab') {
    close(true);
    return;
  }
  if (event.key === 'Enter') {
    event.preventDefault();
    const item = filtered.value[active.value];
    if (item) select(item);
    return;
  }
  if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
  event.preventDefault();
  const direction = event.key === 'ArrowUp' || event.key === 'End' ? -1 : 1;
  let index =
    event.key === 'Home' ? 0 : event.key === 'End' ? filtered.value.length - 1 : active.value + direction;
  while (index >= 0 && index < filtered.value.length && filtered.value[index].disabled) index += direction;
  if (index >= 0 && index < filtered.value.length) active.value = index;
  await nextTick();
  scrollActive();
}
function outside(event: PointerEvent) {
  if (!trigger.value?.contains(event.target as Node) && !panel.value?.contains(event.target as Node)) close();
}
onMounted(() => {
  refresh();
  document.addEventListener('pointerdown', outside);
  window.addEventListener('resize', place);
  document.addEventListener('scroll', place, true);
});
onUpdated(refresh);
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', outside);
  window.removeEventListener('resize', place);
  document.removeEventListener('scroll', place, true);
});
</script>
<template>
  <div class="search-select" :class="attrs.class">
    <select
      ref="native"
      class="search-select-native"
      :value="modelValue ?? value ?? ''"
      :disabled="disabled"
      :required="required"
      :name="name"
      tabindex="-1"
      aria-hidden="true"
      @change="nativeChange"
      @invalid.prevent="
        invalid = true;
        show();
      "
    >
      <slot />
    </select>
    <button
      :id="controlId"
      ref="trigger"
      v-bind="Object.fromEntries(Object.entries(attrs).filter(([key]) => key !== 'class'))"
      type="button"
      class="search-select-trigger"
      role="combobox"
      aria-haspopup="listbox"
      :aria-expanded="open"
      :aria-controls="`${controlId}-list`"
      :aria-required="required || undefined"
      :aria-invalid="invalid || undefined"
      :aria-describedby="invalid ? `${controlId}-error` : (attrs['aria-describedby'] as string | undefined)"
      :disabled="disabled"
      @click="open ? close() : show()"
      @keydown.down.prevent="show"
      @keydown.up.prevent="show"
    >
      <span>{{ selected?.label || 'Choose…' }}</span
      ><ChevronDown :size="16" aria-hidden="true" />
    </button>
    <p v-if="invalid" :id="`${controlId}-error`" class="field-error" role="alert">Choose an option.</p>
    <Teleport to="body">
      <div
        v-if="open"
        ref="panel"
        class="search-select-menu"
        data-search-select-menu
        :style="position"
        @keydown="keys"
      >
        <div class="search-select-search">
          <Search :size="16" aria-hidden="true" /><input
            ref="searchInput"
            v-model="search"
            type="search"
            role="combobox"
            aria-autocomplete="list"
            aria-expanded="true"
            :aria-label="`Search options for ${attrs['aria-label'] || selected?.label || 'selection'}`"
            :aria-controls="`${controlId}-list`"
            :aria-activedescendant="filtered[active] ? `${controlId}-option-${active}` : undefined"
            placeholder="Search options…"
            autocomplete="off"
            @input="active = 0"
          />
        </div>
        <ul :id="`${controlId}-list`" role="listbox" aria-label="Available options">
          <li
            v-for="(item, index) in filtered"
            :id="`${controlId}-option-${index}`"
            :key="item.value"
            role="option"
            :aria-selected="item.value === current"
            :aria-disabled="item.disabled"
            :data-option-index="index"
            :class="{ 'is-active': active === index, 'is-disabled': item.disabled }"
            @pointermove="active = index"
            @mousedown.prevent
            @click="select(item)"
          >
            <span>{{ item.label }}</span
            ><Check v-if="item.value === current" :size="16" aria-hidden="true" />
          </li>
          <li v-if="!filtered.length" class="search-select-empty" role="presentation">No matching options</li>
        </ul>
      </div>
    </Teleport>
  </div>
</template>
