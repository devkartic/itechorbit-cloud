<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import SearchSelect from '@/components/SearchSelect.vue';
import { computed, onMounted, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ShieldCheck, Users, KeyRound, Mail, Search, Copy, Archive, Pencil, Ban } from 'lucide-vue-next';
import FormErrors from '@/components/FormErrors.vue';
import PermissionMatrix from '@/components/PermissionMatrix.vue';
import { privateJson } from '@/lib/privateJson';
interface Role {
  id: number;
  key: string;
  name: string;
  description: string | null;
  rank: number;
  permissions: string[];
  delegable_permissions: string[];
  is_system: boolean;
  archived: boolean;
  assignable: boolean;
  editable: boolean;
  assigned_count: number;
}
interface Account {
  id: number;
  name: string;
  email: string;
  role_id: number | null;
  active: boolean;
  verified: boolean;
}
interface Invitation {
  id: string;
  email: string;
  expires_at: string;
  accepted_at: string | null;
  revoked_at: string | null;
}
interface Audit {
  id: string;
  actor_id: number | null;
  action: string;
  subject_id: string | null;
  metadata: Record<string, unknown>;
  created_at: string;
}
interface Pagination<T> {
  data: T[];
  prev_page_url: string | null;
  next_page_url: string | null;
}
interface Menu {
  key: string;
  label: string;
  position: number;
  enabled: boolean;
}
interface Organization {
  id: string;
  name: string;
  is_active: boolean;
  permissions: string[];
}
const props = defineProps<{
  context: { id: string; name: string } | null;
  can: Record<string, boolean>;
  roles: Role[];
  accounts: Pagination<Account> | null;
  invitations: Pagination<Invitation> | null;
  audit: Pagination<Audit> | null;
  catalog: Record<string, string>;
  organizationCatalog: Record<string, string>;
  budget: string[];
  minimumRank: number;
  search: string;
  needsPasswordConfirmation: boolean;
  menus: Menu[];
  organizations: Organization[];
}>();
const base = computed(() =>
  props.context ? `/organizations/${props.context.id}/access` : '/administration/access',
);
const tabs = computed(() =>
  [
    { key: 'users', label: props.context ? 'Team' : 'Users', allowed: props.can.viewUsers },
    { key: 'roles', label: 'Roles', allowed: props.can.viewRoles },
    { key: 'permissions', label: 'Access', allowed: props.can.viewRoles },
    { key: 'invitations', label: 'Invitations', allowed: props.can.invite },
    { key: 'audit', label: 'Audit activity', allowed: props.can.viewAudit },
    { key: 'settings', label: 'Platform controls', allowed: props.can.menus || props.can.restrict },
  ].filter((tab) => tab.allowed),
);
const requestedTab = new URLSearchParams(usePage().url.split('?')[1] || '').get('tab');
const tab = ref(
  tabs.value.some((item) => item.key === requestedTab) ? requestedTab! : tabs.value[0]?.key || 'roles',
);
function navigateSection(key: string) {
  if (key === 'roles' || key === 'permissions') {
    router.visit(
      (props.context ? `/organizations/${props.context.id}` : '/administration') +
        `/manage/${key === 'roles' ? 'roles' : 'access'}`,
    );
  } else tab.value = key;
}
onMounted(() => {
  if (['roles', 'permissions'].includes(tab.value)) navigateSection(tab.value);
});
const search = ref(props.search);
const role = useForm({
  id: null as number | null,
  key: '',
  name: '',
  description: '',
  rank: Math.max(20, props.minimumRank),
  permissions: [] as string[],
  delegable_permissions: [] as string[],
});
function edit(item: Role, duplicate = false) {
  role.clearErrors();
  Object.assign(role, {
    id: duplicate ? null : item.id,
    key: duplicate ? '' : item.key,
    name: duplicate ? `${item.name} copy` : item.name,
    description: item.description || '',
    rank: Math.max(item.rank, props.minimumRank),
    permissions: [...item.permissions],
    delegable_permissions: duplicate ? [] : [...item.delegable_permissions],
  });
}
function saveRole() {
  if (role.id) {
    if (window.confirm('Apply these permission changes to every account assigned this role?'))
      role.patch(`${base.value}/roles/${role.id}`);
  } else role.post(`${base.value}/roles`, { onSuccess: () => role.reset() });
}
const mutation = useForm({ role_id: null as number | null, active: true });
const selected = ref<Record<number, number | null>>({});
function assign(account: Account) {
  if (!window.confirm(`Change the role assigned to ${account.email}?`)) return;
  mutation.role_id = selected.value[account.id] ?? account.role_id;
  mutation.patch(`${base.value}/accounts/${account.id}`);
}
function status(account: Account) {
  if (!window.confirm(`${account.active ? 'Suspend' : 'Reactivate'} access for ${account.email}?`)) return;
  mutation.active = !account.active;
  mutation.patch(`${base.value}/accounts/${account.id}/status`);
}
function archive(item: Role) {
  if (
    window.confirm(`Archive ${item.name}? Assigned users and pending invitations must be reassigned first.`)
  )
    mutation.post(`${base.value}/roles/${item.id}/archive`);
}
const invite = ref({ email: '', role_id: null as number | null });
const invitationBusy = ref(false);
const invitationError = ref('');
const localLink = ref('');
async function sendInvitation() {
  invitationBusy.value = true;
  invitationError.value = '';
  localLink.value = '';
  try {
    const result = await privateJson(`${base.value}/invitations`, invite.value);
    localLink.value = result.local_url || '';
    invite.value.email = '';
    router.reload({ only: ['invitations'] });
  } catch (error) {
    invitationError.value = error instanceof Error ? error.message : 'Unable to invite user.';
  } finally {
    invitationBusy.value = false;
  }
}
const invitationAction = useForm({ resend: false });
function invitationChange(item: Invitation, resend: boolean) {
  if (window.confirm(resend ? 'Revoke the old link and send a new invitation?' : 'Revoke this invitation?')) {
    invitationAction.resend = resend;
    invitationAction.post(`${base.value}/invitations/${item.id}`);
  }
}
const menu = useForm({ key: '', label: '', position: 10, enabled: true });
function chooseMenu() {
  const chosen = props.menus.find((item) => item.key === menu.key);
  if (chosen) Object.assign(menu, chosen);
}
const restriction = useForm({ organization_id: '', active: true, permissions: [] as string[] });
function chooseOrganization() {
  const chosen = props.organizations.find((item) => item.id === restriction.organization_id);
  if (chosen) Object.assign(restriction, { active: chosen.is_active, permissions: [...chosen.permissions] });
}
function restrict() {
  if (
    window.confirm(
      'Apply these platform limits? Customer role permissions cannot override them. Existing organization API keys will be revoked.',
    )
  )
    restriction.patch(`/administration/access/organizations/${restriction.organization_id}/restrictions`);
}
</script>
<template>
  <Head :title="context ? `${context.name} · Team & access` : 'Access management'" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ context ? 'ORGANIZATION ACCESS' : 'PLATFORM ACCESS' }}</p>
      <h1>{{ context ? context.name : 'People, roles & trust.' }}</h1>
      <p>
        {{
          context
            ? 'An independent team and permission library for this organization.'
            : 'Manage people and delegate clear responsibilities across Cloud.'
        }}
      </p>
    </div>
    <span class="badge"><ShieldCheck :size="14" /> Scoped · audited</span>
  </div>
  <div v-if="needsPasswordConfirmation" class="notice" role="status">
    Sensitive changes require password confirmation.
    <Link href="/user/confirm-password" class="small-link">Confirm your password</Link> before continuing.
  </div>
  <nav class="tenant-nav" aria-label="Access management sections">
    <button
      v-for="item in tabs"
      :key="item.key"
      class="access-tab"
      :class="{ 'is-selected': tab === item.key }"
      :aria-pressed="tab === item.key"
      @click="navigateSection(item.key)"
    >
      {{ item.label }}
    </button>
  </nav>
  <section v-if="tab === 'users' && accounts" class="panel settings-panel">
    <div class="panel-heading">
      <div class="section-title">
        <Users :size="22" />
        <h2>{{ context ? 'Organization team' : 'Cloud accounts' }}</h2>
      </div>
      <form class="access-search" @submit.prevent="router.get(base, { search }, { preserveState: true })">
        <label class="sr-only" for="account-search">Search accounts</label
        ><input
          id="account-search"
          v-model="search"
          type="search"
          placeholder="Search name or email"
        /><button class="button button-outline" aria-label="Search"><Search :size="16" /></button>
      </form>
    </div>
    <FormErrors :errors="mutation.errors" />
    <div class="table-scroll">
      <table class="resource-table">
        <thead>
          <tr>
            <th>Person</th>
            <th>Role</th>
            <th>Status</th>
            <th>Manage</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="account in accounts.data" :key="account.id">
            <td>
              <strong>{{ account.name }}</strong
              ><small class="access-secondary">{{ account.email }}</small>
            </td>
            <td>
              <template v-if="can.assign"
                ><SearchSelect
                  :value="selected[account.id] ?? account.role_id"
                  :aria-label="`Role for ${account.name}`"
                  @change="
                    selected[account.id] = ($event.target as HTMLSelectElement).value
                      ? Number(($event.target as HTMLSelectElement).value)
                      : null
                  "
                >
                  <option v-if="!context" value="">Customer · no platform role</option>
                  <option
                    v-for="item in roles.filter((entry) => entry.assignable || entry.id === account.role_id)"
                    :key="item.id"
                    :value="item.id"
                  >
                    {{ item.name }}{{ item.archived ? ' (archived)' : '' }}
                  </option>
                </SearchSelect></template
              ><span v-else>{{ roles.find((item) => item.id === account.role_id)?.name || 'Customer' }}</span>
            </td>
            <td>
              <span class="badge">{{ account.active ? 'Active' : 'Suspended' }}</span
              ><small class="access-secondary">{{
                account.verified ? 'Email verified' : 'Verification pending'
              }}</small>
            </td>
            <td>
              <div class="button-row">
                <button
                  v-if="can.assign"
                  class="small-link"
                  :disabled="mutation.processing || needsPasswordConfirmation"
                  @click="assign(account)"
                >
                  Save role</button
                ><button
                  v-if="can.suspend"
                  class="small-link"
                  :disabled="mutation.processing || needsPasswordConfirmation"
                  @click="status(account)"
                >
                  {{ account.active ? 'Suspend' : 'Reactivate' }}
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-if="!accounts.data.length" class="inline-empty">No matching accounts.</p>
    </div>
    <div class="button-row">
      <Link v-if="accounts.prev_page_url" :href="accounts.prev_page_url" class="small-link">Previous</Link
      ><Link v-if="accounts.next_page_url" :href="accounts.next_page_url" class="small-link">Next</Link
      ><button v-if="can.invite" class="button button-primary" @click="tab = 'invitations'">
        Invite a person
      </button>
    </div>
  </section>
  <div v-if="tab === 'roles'" class="organization-grid">
    <section class="panel settings-panel">
      <h2>Role library</h2>
      <p>
        {{
          context
            ? 'These roles belong only to this organization.'
            : 'Lower roles can receive only permissions within your delegation budget.'
        }}
      </p>
      <div class="access-roles">
        <article v-for="item in roles" :key="item.id" class="access-role">
          <div>
            <strong>{{ item.name }}</strong
            ><small>{{ item.key }} · {{ item.assigned_count }} assigned · rank {{ item.rank }}</small
            ><small>{{
              item.is_system ? 'Protected system role' : item.archived ? 'Archived' : 'Customizable role'
            }}</small>
            <div class="button-row">
              <button
                v-if="can.editRoles && item.editable && !item.is_system"
                class="action-icon"
                :aria-label="`Edit ${item.name}`"
                title="Edit"
                @click="edit(item)"
              >
                <Pencil :size="18" aria-hidden="true" /></button
              ><button v-if="can.editRoles" class="small-link" @click="edit(item, true)">
                <Copy :size="13" /> Duplicate</button
              ><button
                v-if="can.editRoles && item.editable && !item.is_system"
                class="action-icon is-destructive"
                :aria-label="`Archive ${item.name}`"
                title="Archive role"
                :disabled="needsPasswordConfirmation"
                @click="archive(item)"
              >
                <Archive :size="18" aria-hidden="true" />
              </button>
            </div>
            <details>
              <summary>Effective role permissions</summary>
              <ul>
                <li v-for="code in item.permissions" :key="code">
                  {{ catalog[code] || code
                  }}<small v-if="!budget.includes(code)">Outside your delegation budget</small>
                </li>
              </ul>
            </details>
          </div>
        </article>
      </div>
    </section>
    <section v-if="can.editRoles" class="panel settings-panel">
      <div class="panel-heading">
        <h2>{{ role.id ? 'Edit role' : 'Create role' }}</h2>
        <button
          class="small-link"
          @click="
            role.reset();
            role.clearErrors();
          "
        >
          New role
        </button>
      </div>
      <form @submit.prevent="saveRole">
        <div class="field">
          <label for="role-name">Role name</label
          ><input id="role-name" v-model="role.name" required maxlength="80" />
        </div>
        <div class="guide-grid">
          <div class="field">
            <label for="role-key">Stable key</label
            ><input
              id="role-key"
              v-model="role.key"
              :disabled="role.id !== null"
              required
              maxlength="16"
              pattern="[a-z][a-z0-9_]{2,15}"
              placeholder="support_agent"
            />
          </div>
          <div class="field">
            <label for="role-rank">Authority rank</label
            ><input
              id="role-rank"
              v-model.number="role.rank"
              type="number"
              :min="Math.max(1, minimumRank)"
              max="1000000"
              required
            />
          </div>
        </div>
        <p>Higher numbers represent lower authority. You cannot modify your own role or a peer.</p>
        <div class="field">
          <label for="role-description">Description</label
          ><textarea id="role-description" v-model="role.description" maxlength="500" />
        </div>
        <p class="muted-small">
          {{ role.permissions.filter((code) => budget.includes(code)).length }} selected permissions are
          currently delegable. Retained unavailable permissions do not enable access.
        </p>
        <PermissionMatrix v-model="role.permissions" :catalog="catalog" :eligible="budget" />
        <fieldset v-if="!context" class="access-permissions">
          <legend>May delegate to lower roles</legend>
          <label v-for="code in role.permissions" :key="code"
            ><input v-model="role.delegable_permissions" type="checkbox" :value="code" /><span>{{
              catalog[code]
            }}</span></label
          >
        </fieldset>
        <FormErrors :errors="role.errors" />
        <div class="button-row">
          <button class="button button-primary" :disabled="role.processing || needsPasswordConfirmation">
            <KeyRound :size="16" /> Save role
          </button>
        </div>
      </form>
    </section>
  </div>
  <section v-if="tab === 'invitations' && can.invite" class="panel settings-panel">
    <div class="section-title">
      <Mail :size="22" />
      <h2>Invite someone to {{ context?.name || 'Cloud' }}</h2>
    </div>
    <p>
      They choose their own password. Existing accounts must sign in and accept; passwords and other
      organizations stay unchanged.
    </p>
    <form class="resource-form" @submit.prevent="sendInvitation">
      <div class="field">
        <label for="invite-email">Email</label
        ><input id="invite-email" v-model="invite.email" type="email" autocomplete="off" required />
      </div>
      <div class="field">
        <label for="invite-role">Initial role</label
        ><SearchSelect id="invite-role" v-model="invite.role_id" :required="!!context">
          <option :value="null">{{ context ? 'Select a role' : 'Customer · no platform access' }}</option>
          <option
            v-for="item in roles.filter((entry) => entry.assignable && !entry.archived)"
            :key="item.id"
            :value="item.id"
          >
            {{ item.name }}
          </option>
        </SearchSelect>
      </div>
      <PageNotice v-if="invitationError" class="notice" role="alert">{{ invitationError }}</PageNotice>
      <button class="button button-primary" :disabled="invitationBusy || needsPasswordConfirmation">
        {{ invitationBusy ? 'Sending…' : 'Send invitation' }}
      </button>
    </form>
    <PageNotice v-if="localLink" class="notice">
      Local development preview:
      <a :href="localLink" target="_blank" rel="noopener noreferrer">Open private invitation</a>. This link is
      not retained in browser storage.
    </PageNotice>
    <FormErrors :errors="invitationAction.errors" />
    <div class="table-scroll">
      <table class="resource-table">
        <thead>
          <tr>
            <th>Email</th>
            <th>Status</th>
            <th>Expires</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in invitations?.data" :key="item.id">
            <td>{{ item.email }}</td>
            <td>
              {{
                item.accepted_at
                  ? 'Accepted'
                  : item.revoked_at
                    ? 'Revoked'
                    : new Date(item.expires_at).getTime() <= Date.now()
                      ? 'Expired'
                      : 'Pending'
              }}
            </td>
            <td>{{ new Date(item.expires_at).toLocaleString() }}</td>
            <td>
              <div v-if="!item.accepted_at" class="button-row">
                <button
                  class="small-link"
                  :disabled="needsPasswordConfirmation || invitationAction.processing"
                  @click="invitationChange(item, true)"
                >
                  Resend</button
                ><button
                  v-if="!item.revoked_at"
                  class="action-icon is-destructive"
                  :aria-label="`Revoke invitation for ${item.email}`"
                  title="Revoke invitation"
                  :disabled="needsPasswordConfirmation || invitationAction.processing"
                  @click="invitationChange(item, false)"
                >
                  <Ban :size="18" aria-hidden="true" />
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="button-row">
      <Link v-if="invitations?.prev_page_url" :href="invitations.prev_page_url">Previous invitations</Link
      ><Link v-if="invitations?.next_page_url" :href="invitations.next_page_url">Next invitations</Link>
    </div>
  </section>
  <section v-if="tab === 'audit' && audit" class="panel settings-panel">
    <h2>Access activity</h2>
    <p>Permission and identity changes, scoped to {{ context?.name || 'the platform' }}.</p>
    <div v-for="event in audit.data" :key="event.id" class="access-audit">
      <div>
        <strong>{{ event.action }}</strong
        ><small class="access-secondary"
          >Actor {{ event.actor_id || 'operator' }} · {{ new Date(event.created_at).toLocaleString() }} ·
          {{ event.subject_id }}</small
        >
      </div>
      <details>
        <summary>Change details</summary>
        <pre>{{ JSON.stringify(event.metadata, null, 2) }}</pre>
      </details>
    </div>
    <div class="button-row">
      <Link v-if="audit.prev_page_url" :href="audit.prev_page_url">Previous activity</Link
      ><Link v-if="audit.next_page_url" :href="audit.next_page_url">Next activity</Link>
    </div>
  </section>
  <div v-if="tab === 'settings'" class="organization-grid">
    <section v-if="can.menus" class="panel settings-panel">
      <h2>Registered navigation</h2>
      <p>Visibility never replaces authorization. Core access and profile links remain available.</p>
      <form @submit.prevent="menu.patch(`${base}/menus/${menu.key}`)">
        <div class="field">
          <label for="menu-key">Module</label
          ><SearchSelect id="menu-key" v-model="menu.key" required @change="chooseMenu">
            <option value="" disabled>Select module</option>
            <option v-for="item in menus" :key="item.key" :value="item.key">{{ item.label }}</option>
          </SearchSelect>
        </div>
        <div class="field">
          <label for="menu-label">Label</label
          ><input id="menu-label" v-model="menu.label" required maxlength="60" />
        </div>
        <div class="field">
          <label for="menu-position">Position</label
          ><input
            id="menu-position"
            v-model.number="menu.position"
            type="number"
            min="0"
            max="65535"
            required
          />
        </div>
        <label><input v-model="menu.enabled" type="checkbox" /> Visible when authorized</label
        ><FormErrors :errors="menu.errors" />
        <div class="button-row">
          <button class="button button-primary" :disabled="!menu.key || needsPasswordConfirmation">
            Save navigation
          </button>
        </div>
      </form>
    </section>
    <section v-if="can.restrict" class="panel settings-panel">
      <h2>Organization access ceiling</h2>
      <p>These platform limits apply even when a customer role grants the action.</p>
      <form @submit.prevent="restrict">
        <div class="field">
          <label for="restriction-org">Organization</label
          ><SearchSelect
            id="restriction-org"
            v-model="restriction.organization_id"
            required
            @change="chooseOrganization"
          >
            <option value="" disabled>Select organization</option>
            <option v-for="item in organizations" :key="item.id" :value="item.id">{{ item.name }}</option>
          </SearchSelect>
        </div>
        <label><input v-model="restriction.active" type="checkbox" /> Organization active</label>
        <fieldset class="access-permissions">
          <legend>Allowed modules and actions</legend>
          <label v-for="(label, code) in organizationCatalog" :key="code"
            ><input v-model="restriction.permissions" type="checkbox" :value="code" /><span>{{
              label
            }}</span></label
          >
        </fieldset>
        <FormErrors :errors="restriction.errors" />
        <div class="button-row">
          <button
            class="button button-primary"
            :disabled="!restriction.organization_id || needsPasswordConfirmation"
          >
            Apply access limits
          </button>
        </div>
      </form>
    </section>
  </div>
</template>
