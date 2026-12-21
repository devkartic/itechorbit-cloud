<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormErrors from '@/components/FormErrors.vue';
const props = defineProps<{
  organization: { id: string; name: string };
  chatbot: { id: string; name: string; welcome_message: string; brand_color: string; status: string };
  canUpdate: boolean;
}>();
const form = useForm({
  name: props.chatbot.name,
  welcome_message: props.chatbot.welcome_message,
  brand_color: props.chatbot.brand_color,
});
</script>
<template>
  <Head title="AI Assistant settings" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization.name }}</p>
      <h1>AI Assistant settings</h1>
      <p>{{ chatbot.status }} · one approved website per organization.</p>
    </div>
    <Link :href="`/organizations/${organization.id}/chatbots/${chatbot.id}`" class="button button-outline"
      >Back to studio</Link
    >
  </div>
  <section class="panel settings-panel">
    <PageNotice v-if="!canUpdate" class="notice">
      Settings are read-only for your current role or subscription state.
    </PageNotice>
    <form @submit.prevent="form.patch(`/organizations/${organization.id}/chatbots/${chatbot.id}/settings`)">
      <div class="field">
        <label for="chatbot-name">Name</label
        ><input id="chatbot-name" v-model="form.name" readonly aria-describedby="assistant-name-hint" />
        <p id="assistant-name-hint">The assistant name follows its website name.</p>
      </div>
      <div class="field">
        <label for="chatbot-welcome">Welcome message</label
        ><textarea
          id="chatbot-welcome"
          v-model="form.welcome_message"
          maxlength="500"
          :disabled="!canUpdate"
          required
        />
      </div>
      <div class="field">
        <label for="chatbot-color">Widget primary color</label
        ><input id="chatbot-color" v-model="form.brand_color" type="color" :disabled="!canUpdate" />
      </div>
      <FormErrors :errors="form.errors" />
      <div class="button-row">
        <button v-if="canUpdate" class="button button-primary" :disabled="form.processing">
          Save settings
        </button>
      </div>
    </form>
  </section>
</template>
