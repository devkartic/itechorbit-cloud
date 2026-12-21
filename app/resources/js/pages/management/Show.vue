<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import ActionIcon from '@/components/management/ActionIcon.vue';
import PageHeading from '@/components/management/PageHeading.vue';
import { display, type Action } from '@/lib/management';
const props = defineProps<{
  title: string;
  organization: { id: string; name: string } | null;
  base: string;
  details: { label: string; value: unknown }[];
  actions: Action[];
  attachments: { label: string; href: string }[];
  recordActions: Action[];
}>();
const page = usePage();
const parameter = new URLSearchParams(page.url.split('?')[1] || '').get('return_to');
const back = parameter && parameter.split('?')[0] === props.base ? parameter : props.base;
</script>
<template>
  <Head :title="title" /><PageHeading :title="title" :organization="organization" :back="back"
    ><ActionIcon
      v-for="action in actions.filter((a) => a.label !== 'View')"
      :key="action.label"
      :action="action"
      :back="back"
  /></PageHeading>
  <section class="panel settings-panel management-detail">
    <dl>
      <div v-for="detail in details" :key="detail.label">
        <dt>{{ detail.label }}</dt>
        <dd>
          <pre>{{ display(detail.value) }}</pre>
        </dd>
      </div>
    </dl>
    <p v-for="attachment in attachments" :key="attachment.href">
      <a :href="attachment.href" target="_blank" rel="noopener noreferrer" class="small-link">{{
        attachment.label
      }}</a>
    </p>
    <div class="button-row">
      <ActionIcon v-for="action in recordActions" :key="action.label" :action="action" :back="back" />
    </div>
  </section>
</template>
