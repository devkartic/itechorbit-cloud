<script setup lang="ts">
import { computed } from 'vue';
import { Pencil } from 'lucide-vue-next';
import { Head, Link, usePage } from '@inertiajs/vue3';
import PageHeading from '@/components/management/PageHeading.vue';
import type { SharedProps } from '@/types';
const props = defineProps<{
  organization: { id: string; name: string };
  canEditOrganization: boolean;
  counts: { label: string; value: number }[];
  subscription: { plan: string; status: string; access_kind: string; period_end: string | null } | null;
}>();
const page = usePage<SharedProps>();
const links = computed(() =>
  page.props.navigation.filter(
    (item) =>
      item.href.startsWith(`/organizations/${props.organization.id}/`) && !item.href.endsWith('/overview'),
  ),
);
</script>
<template>
  <Head :title="`Dashboard · ${organization.name}`" /><PageHeading
    title="Dashboard"
    :organization="organization"
    ><Link
      v-if="canEditOrganization"
      :href="`/organizations/${organization.id}/settings`"
      class="button button-outline"
      ><Pencil :size="16" />Edit organization</Link
    ></PageHeading
  >
  <div class="summary-grid management-overview">
    <section v-for="count in counts" :key="count.label" class="panel settings-panel">
      <p>{{ count.label }}</p>
      <strong class="summary-value">{{ count.value }}</strong>
    </section>
  </div>
  <section v-if="subscription" class="panel settings-panel">
    <h2>{{ subscription.plan }} · {{ subscription.access_kind }}</h2>
    <p>
      {{ subscription.status
      }}<span v-if="subscription.period_end">
        · period ends {{ new Date(subscription.period_end).toLocaleString() }}</span
      >
    </p>
    <Link :href="`/organizations/${organization.id}/billing`" class="button button-outline"
      >Manage subscription</Link
    >
  </section>
  <section class="panel settings-panel">
    <h2>Manage your organization</h2>
    <div class="management-shortcuts">
      <Link v-for="item in links" :key="item.key" :href="item.href"
        ><strong>{{ item.label }}</strong
        ><span>{{ item.section }}</span></Link
      >
    </div>
  </section>
</template>
