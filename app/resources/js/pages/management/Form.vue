<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import SearchSelect from '@/components/SearchSelect.vue';
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeading from '@/components/management/PageHeading.vue';
import PermissionMatrix from '@/components/PermissionMatrix.vue';
import { formatPlanPrice } from '@/lib/planPrice';
import FormErrors from '@/components/FormErrors.vue';
import { privateJson } from '@/lib/privateJson';
import type { Option } from '@/lib/management';
type Value = string | number | boolean | null | File | string[];
interface Field {
  name: string;
  label: string;
  type: string;
  required: boolean;
  step?: string;
  min?: number;
  max?: number;
  disabled?: boolean;
  accept?: string;
  options?: Option[];
  catalog?: Record<string, string>;
  eligible?: string[];
  when?: Record<string, string>;
  omitWhenHidden?: boolean;
  help?: string;
}
const props = defineProps<{
  title: string;
  context?: { label: string; value: string }[];
  backLabel?: string | null;
  submitLabel?: string;
  stayOnSuccess?: boolean;
  organization: { id: string; name: string } | null;
  fields: Field[];
  values: Record<string, Value>;
  target: string;
  method: 'post' | 'patch';
  json: boolean;
  back: string;
  help: string;
}>();
const form = useForm<Record<string, Value>>({ ...props.values });
const busy = ref(false);
const error = ref('');
const notice = ref('');
const secret = ref('');
function visible(field: Field) {
  return !field.when || Object.entries(field.when).every(([key, value]) => form[key] === value);
}
async function submit() {
  if (form.processing || busy.value) return;
  error.value = '';
  const values: Record<string, Value> = { ...form.data() };
  for (const field of props.fields) if (field.omitWhenHidden && !visible(field)) delete values[field.name];
  for (const field of props.fields)
    if (field.type === 'datetime-local' && values[field.name])
      values[field.name] = new Date(String(values[field.name])).toISOString();
  let target = props.target.replace('{chatbot_id}', encodeURIComponent(String(values.chatbot_id || '')));
  if (props.json) {
    busy.value = true;
    try {
      const result = await privateJson(target, values);
      if (typeof result.token === 'string') {
        secret.value = result.token;
        notice.value = 'Key created. Copy it now; it is shown only once.';
      } else {
        router.visit(props.back);
      }
    } catch (failure) {
      error.value = failure instanceof Error ? failure.message : 'Unable to save.';
    } finally {
      busy.value = false;
    }
    return;
  }
  form
    .transform(() => values)
    .submit(props.method, target, {
      preserveScroll: true,
      onSuccess: (page) => {
        if (props.stayOnSuccess) return;
        const flash = page.props.flash as { status?: string } | undefined;
        if (flash?.status && !['auth/ConfirmPassword', 'management/Index'].includes(page.component))
          router.visit(props.back);
      },
    });
}
</script>
<template>
  <Head :title="title" /><PageHeading
    :title="title"
    :organization="organization"
    :back="back"
    :back-label="backLabel || undefined"
  />
  <section class="panel settings-panel management-editor">
    <dl v-if="context?.length" class="management-editor-context" aria-label="Record details">
      <div v-for="item in context" :key="item.label">
        <dt>{{ item.label }}</dt>
        <dd>{{ item.value }}</dd>
      </div>
    </dl>
    <p v-if="help">{{ help }}</p>
    <p class="management-password-hint">
      Sensitive changes may require
      <Link href="/user/confirm-password" class="small-link">password confirmation</Link>.
    </p>
    <PageNotice v-if="notice" class="notice" role="status">{{ notice }}</PageNotice>
    <div v-if="secret" class="key-reveal">
      <p>Store this key privately.</p>
      <code>{{ secret }}</code
      ><Link :href="back" class="button button-outline">Return to list</Link>
    </div>
    <form v-else :aria-busy="form.processing || busy" @submit.prevent="submit">
      <template v-for="field in fields" :key="field.name"
        ><div v-if="visible(field)" class="field">
          <fieldset v-if="field.type === 'permissions'">
            <legend>{{ field.label }}</legend>
            <PermissionMatrix
              :model-value="form[field.name] as string[]"
              :catalog="field.catalog || {}"
              :eligible="field.eligible || []"
              @update:model-value="form[field.name] = $event"
            />
          </fieldset>
          <fieldset v-else-if="field.type === 'multi'" class="management-choices">
            <legend>{{ field.label }}</legend>
            <label v-for="option in field.options" :key="option.value"
              ><input v-model="form[field.name]" type="checkbox" :value="option.value" />{{
                option.label
              }}</label
            >
          </fieldset>
          <label v-else-if="field.type === 'checkbox'" class="checkbox-label"
            ><input v-model="form[field.name]" type="checkbox" />{{ field.label }}</label
          ><template v-else
            ><label :for="`editor-${field.name}`">{{ field.label }}</label
            ><SearchSelect
              v-if="field.type === 'select'"
              :id="`editor-${field.name}`"
              :model-value="form[field.name] as string | number | null"
              @update:model-value="form[field.name] = $event"
              :required="field.required"
              :disabled="field.disabled"
            >
              <option value="">Choose…</option>
              <option v-for="option in field.options" :key="option.value" :value="option.value">
                {{ option.label }}
              </option></SearchSelect
            ><textarea
              v-else-if="field.type === 'textarea'"
              :id="`editor-${field.name}`"
              :value="form[field.name] as string"
              @input="form[field.name] = ($event.target as HTMLTextAreaElement).value"
              :required="field.required"
              :minlength="field.min"
              :maxlength="field.max"
              rows="5" /><input
              v-else-if="field.type === 'file'"
              :id="`editor-${field.name}`"
              type="file"
              :accept="field.accept"
              :required="field.required"
              @change="form[field.name] = ($event.target as HTMLInputElement).files?.[0] || null" /><input
              v-else-if="field.step === '0.01'"
              :id="`editor-${field.name}`"
              :value="form[field.name] as string"
              @input="form[field.name] = ($event.target as HTMLInputElement).value"
              @blur="form[field.name] = formatPlanPrice(form[field.name] as string)"
              type="number"
              inputmode="decimal"
              :required="field.required"
              :disabled="field.disabled"
              :min="field.min"
              :max="field.max"
              :step="field.step"
              :aria-invalid="!!form.errors[field.name]"
              :aria-describedby="
                [
                  field.help ? `help-${field.name}` : null,
                  form.errors[field.name] ? `error-${field.name}` : null,
                ]
                  .filter(Boolean)
                  .join(' ') || undefined
              " /><input
              v-else
              :id="`editor-${field.name}`"
              v-model="form[field.name]"
              :type="field.type"
              :aria-invalid="!!form.errors[field.name]"
              :aria-describedby="
                [
                  field.help ? `help-${field.name}` : null,
                  form.errors[field.name] ? `error-${field.name}` : null,
                ]
                  .filter(Boolean)
                  .join(' ') || undefined
              "
              :required="field.required"
              :disabled="field.disabled"
              :min="field.min"
              :max="field.max"
              :maxlength="field.type === 'text' ? field.max : undefined"
          /></template>
          <p v-if="field.help" :id="`help-${field.name}`" class="field-hint">{{ field.help }}</p>
        </div></template
      ><FormErrors :errors="form.errors" />
      <PageNotice v-if="error" class="form-errors" role="alert">{{ error }}</PageNotice>
      <div class="button-row">
        <button class="button button-primary" :disabled="form.processing || busy">
          {{ form.processing || busy ? 'Saving…' : submitLabel || 'Save' }}</button
        ><Link :href="back" class="button button-outline">Cancel</Link>
      </div>
    </form>
  </section>
</template>
