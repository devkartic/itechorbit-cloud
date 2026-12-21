<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeading from '@/components/management/PageHeading.vue';
import SearchSelect from '@/components/SearchSelect.vue';
import PermissionMatrix from '@/components/PermissionMatrix.vue';
import NavigationRow from '@/components/management/NavigationRow.vue';
import FormErrors from '@/components/FormErrors.vue';
import type { Option } from '@/lib/management';
interface Menu {
  key: string;
  label: string;
  section: string;
  position: number;
  enabled: boolean;
  protected: boolean;
}
interface Organization {
  id: string;
  name: string;
  active: boolean;
  permissions: string[];
}
const props = defineProps<{
  canNavigation: boolean;
  canRestrict: boolean;
  tab: string;
  module: string;
  menus: Menu[];
  organizations: Option[];
  selected: Organization | null;
  catalog: Record<string, string>;
  passwordConfirmed: boolean;
}>();
const base = '/administration/manage/platform-controls';
const form = useForm({
  active: props.selected?.active ?? true,
  permissions: [...(props.selected?.permissions || [])],
});
const dirtyRows = ref<Record<string, boolean>>({});
const saving = ref(false);
const search = ref('');
const dirty = computed(() => form.isDirty || Object.values(dirtyRows.value).some(Boolean));
const menus = computed(() => props.menus.filter((row) => !props.module || row.key === props.module));
const query = computed(() => ({
  tab: props.tab,
  ...(props.module && props.tab === 'navigation' ? { module: props.module } : {}),
  ...(props.selected && props.tab === 'organization' ? { organization_id: props.selected.id } : {}),
}));
const confirmUrl = computed(() => `${base}/confirm?${new URLSearchParams(query.value).toString()}`);
watch(
  () => props.selected,
  (value) => {
    form.defaults({ active: value?.active ?? true, permissions: [...(value?.permissions || [])] });
    form.reset();
    form.clearErrors();
    search.value = '';
  },
);
function selectModule(event: Event) {
  router.get(
    base,
    { tab: 'navigation', module: (event.target as HTMLSelectElement).value },
    { preserveScroll: true },
  );
}
function selectOrganization(event: Event) {
  const id = (event.target as HTMLSelectElement).value;
  router.get(base, { tab: 'organization', ...(id ? { organization_id: id } : {}) }, { preserveScroll: true });
}
function saveOrganization() {
  if (!props.selected || !props.passwordConfirmed || form.processing) return;
  if (
    props.selected.active &&
    !form.active &&
    !window.confirm(
      `Deactivate ${props.selected.name}? Members will lose access and existing API keys will be revoked.`,
    )
  )
    return;
  saving.value = true;
  form.patch(`/administration/access/organizations/${props.selected.id}/restrictions`, {
    preserveScroll: true,
    onSuccess: () => form.defaults(),
    onFinish: () => {
      saving.value = false;
    },
  });
}
function discard() {
  form.reset();
  form.clearErrors();
}
function beforeUnload(event: BeforeUnloadEvent) {
  if (dirty.value) {
    event.preventDefault();
    event.returnValue = '';
  }
}
let removeBefore: (() => void) | undefined;
onMounted(() => {
  removeBefore = router.on('before', (event) => {
    if (
      dirty.value &&
      !(saving.value && event.detail.visit.method !== 'get') &&
      !window.confirm('Discard unsaved platform control changes?')
    )
      event.preventDefault();
  });
  window.addEventListener('beforeunload', beforeUnload);
});
onBeforeUnmount(() => {
  removeBefore?.();
  window.removeEventListener('beforeunload', beforeUnload);
});
</script>
<template>
  <Head title="Platform controls" /><PageHeading title="Platform controls" />
  <nav class="button-row platform-control-tabs" aria-label="Platform control sections">
    <Link
      v-if="canNavigation"
      :href="`${base}?tab=navigation`"
      class="access-tab"
      :class="{ 'is-selected': tab === 'navigation' }"
      :aria-current="tab === 'navigation' ? 'page' : undefined"
      >Navigation</Link
    ><Link
      v-if="canRestrict"
      :href="`${base}?tab=organization`"
      class="access-tab"
      :class="{ 'is-selected': tab === 'organization' }"
      :aria-current="tab === 'organization' ? 'page' : undefined"
      >Organization access</Link
    >
  </nav>
  <div v-if="!passwordConfirmed" class="notice">
    <p>Confirm your password before changing platform controls.</p>
    <Link :href="confirmUrl" class="button button-outline">Confirm password</Link>
  </div>
  <template v-if="tab === 'navigation'">
    <section class="panel settings-panel platform-control-selection">
      <div class="field">
        <label for="controls-module">Select module</label
        ><SearchSelect id="controls-module" :value="module" :disabled="saving" @change="selectModule"
          ><option value="">All navigation items</option>
          <option v-for="row in props.menus" :key="row.key" :value="row.key">
            {{ row.label }}
          </option></SearchSelect
        >
      </div>
      <p>
        Arrange links within each sidebar section. Required links stay visible, and every link still follows
        the user's permissions.
      </p>
    </section>
    <section class="panel settings-panel platform-navigation-panel">
      <h2>Sidebar navigation</h2>
      <p>Save or discard each row independently.</p>
      <div class="table-scroll" role="region" aria-label="Sidebar navigation table" tabindex="0">
        <table class="resource-table">
          <thead>
            <tr>
              <th scope="col">Module</th>
              <th scope="col">Section</th>
              <th scope="col">Label</th>
              <th scope="col">Position</th>
              <th scope="col">Visibility</th>
              <th scope="col">Actions</th>
            </tr>
          </thead>
          <tbody>
            <NavigationRow
              v-for="row in menus"
              :key="row.key"
              :row="row"
              :editable="passwordConfirmed"
              :busy="saving"
              @dirty="(key, value) => (dirtyRows[key] = value)"
              @saving="saving = $event"
            />
          </tbody>
        </table>
      </div>
    </section>
  </template>
  <template v-else>
    <section class="panel settings-panel platform-control-selection">
      <div class="field">
        <label for="controls-organization">Select organization</label
        ><SearchSelect
          id="controls-organization"
          :value="selected?.id || ''"
          :disabled="form.processing"
          @change="selectOrganization"
          ><option value="">Choose an organization…</option>
          <option v-for="organization in organizations" :key="organization.value" :value="organization.value">
            {{ organization.label }}
          </option></SearchSelect
        >
      </div>
      <p>Select an organization to view or change its access limits.</p>
    </section>
    <section v-if="selected" class="panel settings-panel access-permissions-panel">
      <h2>{{ selected.name }} · Organization access</h2>
      <p class="platform-control-explanation">
        These limits restrict which actions are available. They do not grant role permissions or override
        subscription requirements. Saving access limits revokes existing organization API keys.
      </p>
      <div class="access-permissions-toolbar">
        <label class="checkbox-label"
          ><input
            v-model="form.active"
            type="checkbox"
            :disabled="!passwordConfirmed || form.processing"
          />Organization active</label
        >
        <div class="field">
          <label for="controls-feature">Find feature</label
          ><input
            id="controls-feature"
            v-model="search"
            type="search"
            placeholder="Search features or permissions…"
          />
        </div>
      </div>
      <form :aria-busy="form.processing" @submit.prevent="saveOrganization">
        <PermissionMatrix
          v-model="form.permissions"
          :catalog="catalog"
          :eligible="Object.keys(catalog)"
          :read-only="!passwordConfirmed || form.processing"
          :search="search"
        /><FormErrors :errors="form.errors" />
        <div class="button-row access-save-actions">
          <button
            class="button button-primary"
            :disabled="!passwordConfirmed || form.processing || !form.isDirty"
          >
            {{ form.processing ? 'Saving…' : 'Save access limits' }}</button
          ><button
            type="button"
            class="button button-outline"
            :disabled="form.processing || !form.isDirty"
            @click="discard"
          >
            Discard changes</button
          ><span v-if="form.isDirty" class="badge" role="status">Unsaved changes</span>
        </div>
      </form>
    </section>
  </template>
</template>
