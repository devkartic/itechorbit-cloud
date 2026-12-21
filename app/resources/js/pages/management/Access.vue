<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeading from '@/components/management/PageHeading.vue';
import SearchSelect from '@/components/SearchSelect.vue';
import PermissionMatrix from '@/components/PermissionMatrix.vue';
import FormErrors from '@/components/FormErrors.vue';
import type { Option } from '@/lib/management';
interface Selected {
  id: number;
  name: string;
  description: string | null;
  rank: number;
  permissions: string[];
  delegable_permissions: string[];
}
const props = defineProps<{
  organization: { id: string; name: string } | null;
  base: string;
  rolesUrl: string;
  roles: Option[];
  selected: Selected | null;
  catalog: Record<string, string>;
  budget: string[];
  editable: boolean;
  passwordConfirmed: boolean;
  readOnlyReason: string | null;
  target: string | null;
}>();
const form = useForm({
  permissions: [...(props.selected?.permissions || [])],
  delegable_permissions: [...(props.selected?.delegable_permissions || [])],
});
const search = ref('');
const tab = ref('permissions');
const saving = ref(false);
const canEdit = computed(() => props.editable && props.passwordConfirmed);
const eligible = computed(() =>
  canEdit.value ? props.budget.filter((code) => code !== 'platform.access.manage') : [],
);
const delegationEligible = computed(() => eligible.value.filter((code) => form.permissions.includes(code)));
watch(
  () => props.selected,
  (role) => {
    form.defaults({
      permissions: [...(role?.permissions || [])],
      delegable_permissions: [...(role?.delegable_permissions || [])],
    });
    form.reset();
    form.clearErrors();
    search.value = '';
    tab.value = 'permissions';
  },
);
function selectRole(event: Event) {
  const role = (event.target as HTMLSelectElement).value;
  router.get(props.base, role ? { role_id: role } : {}, { preserveScroll: true, preserveState: true });
}
function updatePermissions(codes: string[]) {
  form.permissions = codes;
  form.delegable_permissions = form.delegable_permissions.filter((code) => codes.includes(code));
}
function tabKey(event: KeyboardEvent) {
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
  event.preventDefault();
  tab.value =
    event.key === 'Home'
      ? 'permissions'
      : event.key === 'End'
        ? 'delegation'
        : tab.value === 'permissions'
          ? 'delegation'
          : 'permissions';
  document
    .getElementById(tab.value === 'permissions' ? 'role-permissions-tab' : 'delegable-permissions-tab')
    ?.focus();
}
function save() {
  if (!props.target || !canEdit.value || form.processing) return;
  saving.value = true;
  form.patch(props.target, {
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
  if (form.isDirty) {
    event.preventDefault();
    event.returnValue = '';
  }
}
let removeBefore: (() => void) | undefined;
onMounted(() => {
  removeBefore = router.on('before', (event) => {
    if (form.isDirty && !saving.value && !window.confirm('Discard unsaved permission changes?'))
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
  <Head title="Access" />
  <PageHeading title="Access" :organization="organization"
    ><Link :href="rolesUrl" class="button button-outline">Manage roles</Link></PageHeading
  >
  <section class="panel settings-panel access-selection">
    <div class="field">
      <label for="access-role">Select role</label
      ><SearchSelect
        :disabled="form.processing"
        id="access-role"
        :value="selected?.id || ''"
        @change="selectRole"
        ><option value="">Choose a role…</option>
        <option v-for="role in roles" :key="role.value" :value="role.value">
          {{ role.label }}
        </option></SearchSelect
      >
    </div>
    <div v-if="selected" class="access-role-summary">
      <h2>{{ selected.name }}</h2>
      <p v-if="selected.description">{{ selected.description }}</p>
      <p class="muted-small">Authority rank {{ selected.rank }}</p>
    </div>
    <p v-else>Select a role to view or manage its permissions.</p>
  </section>
  <section v-if="selected" class="panel settings-panel access-permissions-panel">
    <div class="access-permissions-heading">
      <div>
        <h2>Permissions</h2>
        <p>Changes apply to everyone assigned this role. Unavailable actions remain protected.</p>
      </div>
      <span v-if="form.isDirty" class="badge" role="status">Unsaved changes</span>
    </div>
    <PageNotice v-if="readOnlyReason" class="notice" role="status">{{ readOnlyReason }}</PageNotice>
    <div v-else-if="!passwordConfirmed" class="notice">
      <p>Confirm your password before changing permissions.</p>
      <Link :href="`${base}/confirm?role_id=${selected.id}`" class="button button-outline"
        >Confirm password</Link
      >
    </div>
    <div class="access-permissions-toolbar">
      <div
        v-if="!organization"
        class="button-row button-row--inline"
        role="tablist"
        aria-label="Permission type"
        @keydown="tabKey"
      >
        <button
          id="role-permissions-tab"
          :tabindex="tab === 'permissions' ? 0 : -1"
          type="button"
          role="tab"
          :aria-selected="tab === 'permissions'"
          aria-controls="role-permissions-panel"
          :class="['access-tab', { 'is-selected': tab === 'permissions' }]"
          @click="tab = 'permissions'"
        >
          Role permissions</button
        ><button
          id="delegable-permissions-tab"
          :tabindex="tab === 'delegation' ? 0 : -1"
          type="button"
          role="tab"
          :aria-selected="tab === 'delegation'"
          aria-controls="role-permissions-panel"
          :class="['access-tab', { 'is-selected': tab === 'delegation' }]"
          @click="tab = 'delegation'"
        >
          Delegable permissions
        </button>
      </div>
      <div class="field">
        <label for="access-feature-search">Find feature</label
        ><input
          id="access-feature-search"
          v-model="search"
          type="search"
          placeholder="Search features or permissions…"
        />
      </div>
    </div>
    <form :aria-busy="form.processing" @submit.prevent="save">
      <div
        id="role-permissions-panel"
        :role="organization ? undefined : 'tabpanel'"
        :aria-labelledby="
          organization
            ? undefined
            : tab === 'permissions'
              ? 'role-permissions-tab'
              : 'delegable-permissions-tab'
        "
      >
        <p v-if="tab === 'delegation'" class="access-secondary">
          Delegable permissions must also be granted to this role. Removing a role permission also removes its
          delegation selection.
        </p>
        <PermissionMatrix
          v-if="tab === 'permissions'"
          :model-value="form.permissions"
          :catalog="catalog"
          :eligible="eligible"
          :read-only="!canEdit || form.processing"
          :search="search"
          @update:model-value="updatePermissions"
        />
        <PermissionMatrix
          v-else
          v-model="form.delegable_permissions"
          :catalog="catalog"
          :eligible="delegationEligible"
          :read-only="!canEdit || form.processing"
          :search="search"
        />
      </div>
      <FormErrors :errors="form.errors" />
      <div v-if="canEdit" class="button-row access-save-actions">
        <button class="button button-primary" :disabled="form.processing || !form.isDirty">
          {{ form.processing ? 'Saving…' : 'Save permissions' }}</button
        ><button
          type="button"
          class="button button-outline"
          :disabled="form.processing || !form.isDirty"
          @click="discard"
        >
          Discard changes
        </button>
      </div>
    </form>
  </section>
</template>
