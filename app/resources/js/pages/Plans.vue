<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import PlanCard from '@/components/PlanCard.vue';
import { groupPlans, type CatalogPlan } from '@/lib/catalog';
import type { SharedProps } from '@/types';
const props = defineProps<{ plans: CatalogPlan[] }>();
const page = usePage<SharedProps>();
const groups = computed(() => groupPlans(props.plans));
</script>
<template>
  <Head title="Available plans" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">EXPLORE CLOUD SERVICES</p>
      <h1>Available plans</h1>
      <p>Find the right product and plan for your website. Each purchase covers one website.</p>
    </div>
  </div>
  <section
    v-for="group in groups"
    :key="group.product.id"
    class="product-plan-group"
    :aria-label="`${group.product.name} plans`"
  >
    <div class="product-plan-heading">
      <div>
        <p class="eyebrow">PRODUCT PLANS</p>
        <h2>{{ group.product.name }}</h2>
      </div>
      <p>Compare plans before setting up. Browsing does not start billing.</p>
    </div>
    <div class="plan-grid">
      <PlanCard v-for="plan in group.plans" :key="plan.id" :plan="plan">
        <Link
          v-if="page.props.auth.user?.email_verified_at"
          href="/organizations"
          class="button button-outline"
          >Choose organization</Link
        >
        <Link v-else href="/email/verify" class="button button-outline">Verify email to continue</Link>
      </PlanCard>
    </div>
  </section>
  <PageNotice v-if="!plans.length" class="notice">No public plans are currently available.</PageNotice>
</template>
