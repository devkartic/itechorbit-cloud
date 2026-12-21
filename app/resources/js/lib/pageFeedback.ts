import { computed, onBeforeUnmount, reactive, watch, type Ref } from 'vue';
const sources = reactive(new Map<symbol, string[]>());
export const reportedErrors = computed(() => [...new Set([...sources.values()].flat())]);
export function reportErrors(errors: Ref<Record<string, string | undefined>>) {
  const id = Symbol('form-errors');
  watch(
    errors,
    (values) =>
      sources.set(
        id,
        Object.values(values).filter((value): value is string => !!value),
      ),
    { immediate: true, deep: true },
  );
  onBeforeUnmount(() => sources.delete(id));
}
