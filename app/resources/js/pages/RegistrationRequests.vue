<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import SearchSelect from '@/components/SearchSelect.vue';
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { privateJson } from '@/lib/privateJson';
defineProps<{
  requests: {
    data: { id: string; name: string; contact_email: string; state: string }[];
    prev_page_url: string | null;
    next_page_url: string | null;
  };
  plans: { id: string; name: string }[];
  matches: { id: string; name: string; contact_email: string }[];
  search: string;
}>();
const form = ref({ name: '', contact_email: '', plan_id: null as string | null });
const error = ref('');
const busy = ref(false);
const local = ref('');
const searchText = ref('');
async function invite() {
  busy.value = true;
  error.value = '';
  local.value = '';
  try {
    const result = await privateJson('/administration/registration-requests', form.value);
    local.value = result.local_url || '';
    form.value.name = form.value.contact_email = '';
    router.reload({ only: ['requests'] });
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : 'Unable to invite owner.';
  } finally {
    busy.value = false;
  }
}
</script>
<template>
  <Head title="Organization registration" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">ADMIN-ASSISTED ONBOARDING</p>
      <h1>A secure start for each customer.</h1>
      <p>
        Invite the protected owner without knowing their password. Matching emails never merge organizations
        or activate a subscription.
      </p>
    </div>
  </div>
  <div class="organization-grid">
    <section class="panel settings-panel">
      <h2>Check existing organizations</h2>
      <form
        @submit.prevent="
          router.get('/administration/registration-requests', { search: searchText }, { preserveState: true })
        "
      >
        <div class="field">
          <label for="organization-search">Name or contact email</label
          ><input id="organization-search" v-model="searchText" maxlength="100" />
        </div>
        <button class="button button-outline">Check duplicates</button>
      </form>
      <p v-for="item in matches" :key="item.id">{{ item.name }} · {{ item.contact_email }}</p>
      <h2>Registration requests</h2>
      <article v-for="item in requests.data" :key="item.id" class="access-audit">
        <strong>{{ item.name }}</strong>
        <p>{{ item.contact_email }} · {{ item.state }}</p>
      </article>
      <Link v-if="requests.prev_page_url" :href="requests.prev_page_url">Previous</Link
      ><Link v-if="requests.next_page_url" :href="requests.next_page_url">Next</Link>
    </section>
    <section class="panel settings-panel">
      <h2>Create organization & invite owner</h2>
      <Link href="/user/confirm-password" class="small-link">Confirm password before inviting</Link>
      <form @submit.prevent="invite">
        <div class="field">
          <label for="registration-name">Organization name</label
          ><input id="registration-name" v-model="form.name" maxlength="100" required />
        </div>
        <div class="field">
          <label for="registration-email">Owner/contact email</label
          ><input id="registration-email" v-model="form.contact_email" type="email" required />
        </div>
        <div class="field">
          <label for="registration-plan">Requested plan</label
          ><SearchSelect id="registration-plan" v-model="form.plan_id">
            <option :value="null">Select later</option>
            <option v-for="plan in plans" :key="plan.id" :value="plan.id">{{ plan.name }}</option>
          </SearchSelect>
        </div>
        <PageNotice v-if="error" role="alert" class="notice">{{ error }}</PageNotice>
        <button class="button button-primary" :disabled="busy">
          {{ busy ? 'Creating…' : 'Create & invite owner' }}
        </button>
      </form>
      <PageNotice v-if="local" class="notice">
        <a :href="local" target="_blank" rel="noopener noreferrer">Private local invitation preview</a>
      </PageNotice>
    </section>
  </div>
</template>
