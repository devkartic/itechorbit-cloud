<script setup lang="ts">
import SearchSelect from '@/components/SearchSelect.vue';
import { computed } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
const props = defineProps<{
  organization: { id: string; name: string };
  branding: {
    theme: string;
    primary_color: string;
    secondary_color: string;
    background_color: string;
    text_color: string;
  };
  canUpdate: boolean;
  logoUrl: string | null;
  faviconUrl: string | null;
}>();
const form = useForm({ ...props.branding, logo: null as File | null, favicon: null as File | null });
const colors = [
  { key: 'primary_color', label: 'Primary' },
  { key: 'secondary_color', label: 'Secondary' },
  { key: 'background_color', label: 'Background' },
  { key: 'text_color', label: 'Text' },
] as const;
const preview = computed(() => ({
  backgroundColor: form.background_color,
  color: form.text_color,
  padding: '32px',
  borderRadius: '16px',
}));
</script>
<template>
  <Head title="Organization branding" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">ORGANIZATION IDENTITY</p>
      <h1>{{ organization.name }}</h1>
      <p>Branding remains available when your product trial expires.</p>
    </div>
  </div>
  <div class="organization-grid">
    <section class="panel settings-panel">
      <form
        @submit.prevent="form.post(`/organizations/${organization.id}/branding`, { forceFormData: true })"
      >
        <div class="field">
          <label for="brand-theme">Theme</label
          ><SearchSelect id="brand-theme" v-model="form.theme" :disabled="!canUpdate">
            <option value="dark">Dark</option>
            <option value="light">Light</option>
          </SearchSelect>
        </div>
        <div class="guide-grid">
          <div v-for="color in colors" :key="color.key" class="field">
            <label :for="color.key">{{ color.label }} color</label
            ><input :id="color.key" v-model="form[color.key]" type="color" :disabled="!canUpdate" /><span>{{
              form[color.key]
            }}</span>
          </div>
        </div>
        <div class="field">
          <label for="brand-logo">Logo (PNG/JPEG/WebP, 2 MB)</label
          ><input
            id="brand-logo"
            type="file"
            accept="image/png,image/jpeg,image/webp"
            :disabled="!canUpdate"
            @change="form.logo = ($event.target as HTMLInputElement).files?.[0] || null"
          />
        </div>
        <div class="field">
          <label for="brand-favicon">Favicon (PNG, 256 KB)</label
          ><input
            id="brand-favicon"
            type="file"
            accept="image/png"
            :disabled="!canUpdate"
            @change="form.favicon = ($event.target as HTMLInputElement).files?.[0] || null"
          />
        </div>
        <FormErrors :errors="form.errors" />
        <div class="button-row">
          <button v-if="canUpdate" class="button button-primary" :disabled="form.processing">
            Save branding
          </button>
        </div>
      </form>
    </section>
    <section class="panel settings-panel">
      <h2>Preview</h2>
      <div :style="preview">
        <img
          v-if="logoUrl"
          :src="logoUrl"
          alt="Organization logo"
          style="max-width: 180px; max-height: 80px"
        />
        <h2>{{ organization.name }}</h2>
        <p>Clear answers, in your organization’s style.</p>
        <span :style="{ color: form.primary_color }">Primary accent</span> ·
        <span :style="{ color: form.secondary_color }">Secondary accent</span>
      </div>
      <p>
        Text/background combinations must meet a 4.5:1 contrast ratio. Images are stored privately and require
        organization access.
      </p>
    </section>
  </div>
</template>
