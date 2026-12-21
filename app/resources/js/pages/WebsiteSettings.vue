<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import PageHeading from '@/components/management/PageHeading.vue';
import InputField from '@/components/InputField.vue';
import FormErrors from '@/components/FormErrors.vue';
const props = defineProps<{
  organization: { id: string; name: string };
  website: { id: string; name: string; origin: string; excluded_paths: string[] };
  knowledgeUrl: string | null;
}>();
const paths = ref(props.website.excluded_paths.join('\n'));
const form = useForm({ name: props.website.name, excluded_paths: props.website.excluded_paths });
function save() {
  form.excluded_paths = paths.value
    .split('\n')
    .map((path) => path.trim())
    .filter(Boolean);
  form.patch(`/organizations/${props.organization.id}/websites/${props.website.id}/settings`);
}
</script>
<template>
  <Head title="Website settings" />
  <PageHeading
    title="Website settings"
    :organization="organization"
    :back="`/organizations/${organization.id}/manage/websites`"
    back-label="Websites"
  />
  <section class="panel settings-panel">
    <h2>Website identity and public pages</h2>
    <p>
      Verified website: <strong>{{ website.origin }}</strong>
    </p>
    <form @submit.prevent="save">
      <InputField id="website-display-name" v-model="form.name" label="Website name" :maxlength="100" />
      <p>
        This display name appears as “{{ form.name || 'Website name' }} AI Assistant”. The verified website
        address stays the same.
      </p>
      <div class="field">
        <label for="website-exclusions">Excluded paths</label>
        <textarea
          id="website-exclusions"
          v-model="paths"
          class="input"
          rows="6"
          placeholder="/internal&#10;/drafts"
          style="width: 100%; margin-block: 8px"
        />
      </div>
      <p>
        Enter one path per line. Each path also excludes its subpages. Leave empty to use the standard
        public-page rules.
      </p>
      <FormErrors :errors="form.errors" />
      <div class="button-row">
        <button class="button button-primary" :disabled="form.processing">
          {{ form.processing ? 'Saving…' : 'Save changes' }}
        </button>
        <Link v-if="knowledgeUrl" :href="knowledgeUrl" class="button button-outline"
          >Review collected pages</Link
        >
      </div>
    </form>
  </section>
  <section class="panel settings-panel">
    <h2>How your website is used</h2>
    <p>
      Google indexing is not required. The assistant uses public pages from this verified website only,
      respecting robots.txt and noindex directives. Login, account, administration, cart and checkout paths
      are excluded.
    </p>
    <p>
      Review collected pages to disable individual sources. Crawl rule changes withdraw current website
      answers until you synchronize the website again. To restore an excluded or disabled page, remove its
      exclusion, enable the page, then synchronize.
    </p>
    <p>
      Scheduled refreshes check public availability and ownership. Answers remain isolated to this
      organization and website.
    </p>
  </section>
</template>
