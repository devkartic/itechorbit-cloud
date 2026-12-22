<script setup lang="ts">
import { ref } from 'vue';
import { Eye, EyeOff } from 'lucide-vue-next';

const passwordVisible = ref(false);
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
    <div class="input-control">
      <input
        :id="id"
        v-model="model"
        :name="id"
        :type="type === 'password' && passwordVisible ? 'text' : type"
        :class="{ 'password-input': type === 'password' }"
        :autocomplete="autocomplete"
        :disabled="disabled"
        :maxlength="maxlength"
        required
        :aria-invalid="!!error"
        :aria-describedby="error ? `${id}-error` : undefined"
      />
      <button
        v-if="type === 'password'"
        type="button"
        class="password-toggle"
        :disabled="disabled"
        :aria-label="`${passwordVisible ? 'Hide' : 'Show'} ${label.toLowerCase()}`"
        :aria-pressed="passwordVisible"
        :aria-controls="id"
        @click="passwordVisible = !passwordVisible"
      >
        <component :is="passwordVisible ? EyeOff : Eye" :size="18" aria-hidden="true" />
      </button>
    </div>
    <p v-if="error" :id="`${id}-error`" class="field-error" role="alert">{{ error }}</p>
  </div>
</template>

<style scoped>
.input-control {
  position: relative;
}
.input-control .password-input {
  padding-right: 3rem;
}
.password-toggle {
  position: absolute;
  right: 0.5rem;
  top: 50%;
  transform: translateY(-50%);
  display: flex;
  align-items: center;
  justify-content: center;
  width: 2rem;
  height: 2rem;
  padding: 0;
  border: 0;
  border-radius: 4px;
  background: transparent;
  color: inherit;
  cursor: pointer;
}
.password-toggle:disabled {
  cursor: not-allowed;
  opacity: 0.5;
}
</style>
