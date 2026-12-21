<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
defineProps<{
  title: string;
  organization?: { id: string; name: string } | null;
  back?: string;
  backLabel?: string;
}>();
</script>
<template>
  <div class="page-heading management-heading">
    <div>
      <nav class="management-breadcrumbs" aria-label="Breadcrumb">
        <Link href="/dashboard">Workspace</Link>
        <template v-if="organization"
          ><span aria-hidden="true">/</span
          ><Link :href="`/organizations/${organization.id}/overview`">{{ organization.name }}</Link></template
        >
        <template v-if="back"
          ><span aria-hidden="true">/</span
          ><Link :href="back">{{ backLabel || 'Back to list' }}</Link></template
        >
      </nav>
      <h1>{{ title }}</h1>
    </div>
    <div class="button-row button-row--inline"><slot /></div>
  </div>
</template>
