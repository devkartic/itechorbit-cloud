<script setup lang="ts">
const model = defineModel<string>({ required: true });
withDefaults(
  defineProps<{
    id: string;
    label: string;
    type?: string;
    error?: string;
    autocomplete?: string;
    disabled?: boolean;
    maxlength?: number;
  }>(),
  { type: 'text' },
);
</script>
<template>
  <div class="field">
    <label :for="id">{{ label }}</label>
    <input
      :id="id"
      v-model="model"
      :name="id"
      :type="type"
      :autocomplete="autocomplete"
      :disabled="disabled"
      :maxlength="maxlength"
      required
      :aria-invalid="!!error"
      :aria-describedby="error ? `${id}-error` : undefined"
    />
    <p v-if="error" :id="`${id}-error`" class="field-error" role="alert">{{ error }}</p>
  </div>
</template>
