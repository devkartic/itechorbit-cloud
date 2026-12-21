<script setup lang="ts">
import { computed } from 'vue';
import { Check, Sparkles, Package } from 'lucide-vue-next';
import { canPurchasePlan, formatMoney, type CatalogPlan } from '@/lib/catalog';
const props = defineProps<{ plan: CatalogPlan; current?: boolean; administration?: boolean }>();
const period = computed(
  () => ({ monthly: 'month', yearly: 'year' })[props.plan.billing_cycle] || props.plan.billing_cycle,
);
const features = computed(() => {
  const limits = props.plan.limits;
  const items: string[] = [];
  if (limits.websites)
    items.push(`${limits.websites} website${limits.websites === 1 ? '' : 's'} per purchase`);
  if (props.plan.product.code === 'ai-chatbot' && limits.chatbots)
    items.push(`${limits.chatbots} AI Assistant${limits.chatbots === 1 ? '' : 's'}`);
  if (limits.sync_interval_hours) items.push(`Website sync every ${limits.sync_interval_hours} hours`);
  for (const [key, label] of [
    ['widget', 'Website widget'],
    ['api_access', 'Private API access'],
    ['branding', 'Organization branding'],
    ['staff_roles', 'Staff access controls'],
    ['conversation_history', 'Conversation history'],
  ])
    if (limits[key]) items.push(label);
  return items;
});
</script>
<template>
  <article
    class="panel plan-card"
    :class="{ 'plan-card--current': current }"
    :aria-label="`${plan.product.name} · ${plan.name}`"
  >
    <div class="plan-card-top">
      <span class="plan-product"
        ><component
          :is="plan.product.code === 'ai-chatbot' ? Sparkles : Package"
          :size="15"
          aria-hidden="true"
        />{{ plan.product.name }}</span
      >
    </div>
    <div class="plan-card-name">
      <h3>{{ plan.name }}</h3>
      <span v-if="current" class="plan-status">Current plan</span>
      <span
        v-else-if="!canPurchasePlan(plan)"
        class="plan-status plan-status--muted"
        title="Unavailable for purchase"
        >Unavailable</span
      >
    </div>
    <div
      class="plan-price"
      :class="{ 'plan-price--unavailable': plan.price_minor === null || !plan.currency }"
    >
      <strong>{{ formatMoney(plan.price_minor, plan.currency) }}</strong>
      <span v-if="plan.price_minor !== null && plan.currency">/ {{ period }}</span>
    </div>
    <p class="plan-billing-note">
      {{ plan.currency ? `Billed in ${plan.currency}` : 'Price to be configured' }}
    </p>
    <dl v-if="plan.version_id" class="plan-allowances">
      <div v-if="plan.limits.monthly_responses !== undefined">
        <dt>Responses / month</dt>
        <dd>{{ Number(plan.limits.monthly_responses).toLocaleString() }}</dd>
      </div>
      <div v-if="plan.limits.indexed_pages !== undefined">
        <dt>Indexed pages</dt>
        <dd>{{ Number(plan.limits.indexed_pages).toLocaleString() }}</dd>
      </div>
    </dl>
    <ul class="plan-features">
      <li v-for="feature in features" :key="feature">
        <Check :size="16" aria-hidden="true" /><span>{{ feature }}</span>
      </li>
    </ul>
    <p v-if="administration" class="plan-billing-note">
      {{ plan.is_active ? 'Active' : 'Inactive' }} · {{ plan.is_public ? 'Public' : 'Hidden' }}
    </p>
    <footer class="plan-card-actions">
      <p v-if="current" class="plan-billing-note">Your current period keeps its contracted terms.</p>
      <slot />
    </footer>
  </article>
</template>
