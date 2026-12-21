<script setup lang="ts">
import FormErrors from '@/components/FormErrors.vue';
import { watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
interface Menu {
  key: string;
  label: string;
  section: string;
  position: number;
  enabled: boolean;
  protected: boolean;
}
const props = defineProps<{ row: Menu; editable: boolean; busy: boolean }>();
const emit = defineEmits<{ dirty: [key: string, value: boolean]; saving: [value: boolean] }>();
const form = useForm({ label: props.row.label, position: props.row.position, enabled: props.row.enabled });
watch(
  () => form.isDirty,
  (value) => emit('dirty', props.row.key, value),
  { immediate: true },
);
function save() {
  if (!props.editable || props.busy || form.processing) return;
  emit('saving', true);
  form.patch(`/administration/access/menus/${props.row.key}`, {
    preserveScroll: true,
    onSuccess: () => {
      form.defaults();
    },
    onFinish: () => emit('saving', false),
  });
}
function discard() {
  form.reset();
  form.clearErrors();
}
</script>
<template>
  <tr :aria-busy="form.processing">
    <th scope="row">{{ row.label }}</th>
    <td>{{ row.section }}</td>
    <td>
      <input
        :aria-label="`Label for ${row.label}`"
        :id="`nav-label-${row.key}`"
        v-model="form.label"
        class="navigation-label"
        required
        maxlength="60"
        :disabled="!editable || busy"
      />
    </td>
    <td>
      <input
        :aria-label="`Position for ${row.label}`"
        :id="`nav-position-${row.key}`"
        v-model.number="form.position"
        class="navigation-position"
        type="number"
        min="0"
        max="65535"
        required
        :disabled="!editable || busy"
      />
    </td>
    <td>
      <label class="checkbox-label"
        ><input
          v-model="form.enabled"
          type="checkbox"
          :disabled="!editable || busy || row.protected"
          :aria-label="`Visible: ${row.label}`"
        />{{ row.protected ? 'Required' : 'Visible when authorized' }}</label
      >
    </td>
    <td>
      <div class="button-row button-row--inline">
        <button
          type="button"
          class="button button-primary"
          :disabled="!editable || busy || !form.isDirty"
          @click="save"
        >
          {{ form.processing ? 'Saving…' : 'Save' }}</button
        ><button
          type="button"
          class="button button-outline"
          :disabled="busy || !form.isDirty"
          @click="discard"
        >
          Discard
        </button>
      </div>
      <FormErrors :errors="form.errors" />
    </td>
  </tr>
</template>
