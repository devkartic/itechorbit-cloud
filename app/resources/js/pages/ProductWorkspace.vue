<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Globe, Sparkles, ArrowUpRight } from 'lucide-vue-next';
import InputField from '@/components/InputField.vue';
import FormErrors from '@/components/FormErrors.vue';
import WebsiteCoverageNotice from '@/components/WebsiteCoverageNotice.vue';
import type { WebsiteSyncProgress } from '@/types';
const props = defineProps<{
  organization: { id: string; name: string };
  product: {
    base: string;
    name: string;
    websites: { id: string; name: string; origin: string }[];
    current: { id: string; name: string; origin: string } | null;
  };
  assistant: { id: string; name: string; status: string } | null;
  subscription: {
    id: string;
    status: string;
    access_kind: string;
    period_end: string | null;
    plan: string;
  } | null;
  syncProgress: WebsiteSyncProgress | null;
  canRegister: boolean;
  canCreateAssistant: boolean;
  canViewAssistant: boolean;
  canPurchase: boolean;
  canViewSubscription: boolean;
}>();
const base = `/organizations/${props.organization.id}`;
const website = useForm({ name: '', origin: '' });
const assistantForm = useForm({
  website_id: props.product.current?.id || '',
  name: `${props.product.current?.name || 'Website'} AI Assistant`,
  welcome_message: 'How can I help?',
  brand_color: '#9270d3',
});
</script>
<template>
  <Head title="AI Assistant" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization.name }} · PRODUCT WORKSPACE</p>
      <h1>AI Assistant</h1>
      <p>
        One purchase, one website. Each website has its own assistant, knowledge, subscription and allowance.
      </p>
    </div>
  </div>
  <section v-if="!product.current && product.websites.length" class="panel settings-panel">
    <h2>Choose a website</h2>
    <p>Select a website below or use the website switcher under AI Assistant in the sidebar.</p>
    <div class="management-shortcuts">
      <Link
        v-for="site in product.websites"
        :key="site.id"
        :href="`${product.base}?product_website=${site.id}`"
        class="button button-secondary"
        ><Globe :size="16" />{{ site.name }}<ArrowUpRight :size="16"
      /></Link>
    </div>
  </section>
  <template v-if="product.current">
    <WebsiteCoverageNotice
      :progress="syncProgress"
      :billing-url="canViewSubscription ? `${base}/billing?product_website=${product.current.id}` : null"
    />
    <section class="panel settings-panel">
      <p class="eyebrow">SELECTED WEBSITE</p>
      <h2>{{ product.current.name }}</h2>
      <p>{{ product.current.origin }}</p>
      <p v-if="subscription">
        {{ subscription.plan }} · {{ subscription.status }} · {{ subscription.access_kind }}
      </p>
      <p v-else>This website needs its own purchase before AI Assistant can be used.</p>
      <div class="button-row" role="group" aria-label="Website actions">
        <Link
          v-if="canViewSubscription"
          :href="`${base}/billing?product_website=${product.current.id}`"
          class="button button-primary"
          >{{ subscription ? 'Subscription & billing' : 'Purchase for this website' }}</Link
        >
        <Link
          :href="`${base}/manage/websites?product_website=${product.current.id}`"
          class="button button-secondary"
          >Website & verification</Link
        >
        <Link
          v-if="assistant && canViewAssistant"
          :href="`${base}/chatbots/${assistant.id}`"
          class="button button-secondary"
          ><Sparkles :size="16" />Open assistant</Link
        >
      </div>
    </section>
    <section v-if="!assistant && canCreateAssistant" class="panel settings-panel">
      <h2>Create this website’s assistant</h2>
      <form @submit.prevent="assistantForm.post(`${base}/chatbots`)">
        <FormErrors :errors="assistantForm.errors" /><InputField
          id="assistant-name"
          v-model="assistantForm.name"
          label="Assistant name"
          disabled
        /><button class="button button-primary" :disabled="assistantForm.processing">
          Create AI Assistant
        </button>
      </form>
    </section>
  </template>
  <section v-if="canRegister" class="panel settings-panel">
    <h2>{{ product.websites.length ? 'Register another website' : 'Register your website' }}</h2>
    <p>Registration does not activate service. Every website needs a separate purchase.</p>
    <form @submit.prevent="website.post(`${base}/websites`, { onSuccess: () => website.reset() })">
      <FormErrors :errors="website.errors" />
      <div class="form-grid">
        <InputField id="website-name" v-model="website.name" label="Website name" /><InputField
          id="website-origin"
          v-model="website.origin"
          label="Website URL"
          placeholder="https://example.com"
        />
      </div>
      <button class="button button-primary" :disabled="website.processing">Register website</button>
    </form>
  </section>
</template>
