<script setup lang="ts">
import PageFeedback from '@/components/PageFeedback.vue';
import SearchSelect from '@/components/SearchSelect.vue';
import OrganizationAssistant from '@/components/OrganizationAssistant.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
  LayoutDashboard,
  Cloud,
  Bell,
  Sparkles,
  BookOpen,
  Code2,
  Globe,
  Settings2,
  KeyRound,
  Users,
  CreditCard,
  ArrowUpRight,
  LogOut,
  Menu,
  X,
  Sun,
  Moon,
  ChevronRight,
  ShieldCheck,
  Search,
} from 'lucide-vue-next';
import SidebarGroup from '@/components/SidebarGroup.vue';
import SidebarLink from '@/components/SidebarLink.vue';
import Brand from '@/components/Brand.vue';
import VerificationBanner from '@/components/VerificationBanner.vue';
import type { SharedProps } from '@/types';
const page = usePage<SharedProps>();
const user = computed(() => page.props.auth.user);
const workspaceLabel = computed(() => {
  const context = page.props.workspaceContext;
  if (context?.current) return context.current.name;
  if (context?.cloudWorkspace) return 'Cloud workspace';
  return (context?.organizations.length || 0) > 1
    ? 'All organizations'
    : context?.organizations[0]?.name || 'Your workspace';
});
const singleOrganization = computed(() => {
  const organizations = page.props.workspaceContext?.organizations || [];
  return organizations.length === 1 ? organizations[0] : null;
});
const open = ref(false);
const theme = ref<'dark' | 'light'>('dark');
const personalTheme = ref(false);
const search = ref('');
const groups = ref<Record<string, boolean>>({});
function groupChanged(section: string, event: Event) {
  groups.value[section] = (event.target as HTMLDetailsElement).open;
  try {
    localStorage.setItem(`itoc-nav-groups:${user.value?.id}`, JSON.stringify(groups.value));
  } catch {
    /* Storage may be unavailable. */
  }
}
onMounted(() => {
  try {
    groups.value = JSON.parse(localStorage.getItem(`itoc-nav-groups:${user.value?.id}`) || '{}');
    if (groups.value.Workspace === undefined && groups.value.Overview !== undefined)
      groups.value.Workspace = groups.value.Overview;
  } catch {
    groups.value = {};
  }
  for (const item of page.props.navigation) {
    if (platformItem(item) && active(item.href)) {
      groups.value['Cloud Administration'] = true;
      groups.value[`cloud:${item.section}`] = true;
    }
  }
});
watch(
  () => page.url,
  () => {
    open.value = false;
    for (const item of page.props.navigation)
      if (active(item.href)) {
        groups.value[platformItem(item) ? `cloud:${item.section}` : item.section] = true;
        if (platformItem(item)) groups.value['Cloud Administration'] = true;
      }
  },
);
function switchProductWebsite(event: Event) {
  const id = (event.target as HTMLSelectElement).value;
  const workspace = page.props.productWorkspace;
  if (workspace) router.visit(workspace.base + (id ? `?product_website=${id}` : ''));
}
function switchOrganization(event: Event) {
  const id = (event.target as HTMLSelectElement).value;
  search.value = '';
  router.visit(id ? `/organizations/${id}/overview` : '/dashboard');
}

const navigation = ref<HTMLElement | null>(null);
const navigationToggle = ref<HTMLButtonElement | null>(null);
watch(search, async (value) => {
  if (!value.trim()) return;
  await nextTick();
  // Native details can close before their queued toggle event updates Vue's open prop.
  // Reveal matching groups on each search update even when that prop's value stayed true.
  navigation.value?.querySelectorAll<HTMLDetailsElement>('details').forEach((group) => {
    group.open = true;
  });
});
function closeNavigation() {
  open.value = false;
}
function keepNavigationFocus(event: KeyboardEvent) {
  if (!open.value) return;
  if (event.key === 'Escape' && !document.querySelector('[data-search-select-menu]')) {
    event.preventDefault();
    closeNavigation();
  } else if (event.key === 'Tab') {
    const items = [
      ...(navigation.value?.querySelectorAll<HTMLElement>('a[href], button, input, select, summary') || []),
      ...document.querySelectorAll<HTMLElement>('[data-search-select-menu] input'),
    ].filter(
      (item) =>
        item.getClientRects().length > 0 &&
        !item.hasAttribute('disabled') &&
        item.getAttribute('aria-hidden') !== 'true',
    );
    if (!items?.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  }
}
watch(open, async (visible) => {
  await nextTick();
  if (visible) navigation.value?.querySelector<HTMLInputElement>('input')?.focus();
  else if (window.matchMedia('(max-width: 850px)').matches) navigationToggle.value?.focus();
});
function closeDesktopNavigation() {
  if (window.innerWidth > 850) closeNavigation();
}
onMounted(() => window.addEventListener('resize', closeDesktopNavigation));
onBeforeUnmount(() => window.removeEventListener('resize', closeDesktopNavigation));
const icons: Record<string, typeof LayoutDashboard> = {
  Sparkles,
  Cloud,
  Bell,
  LayoutDashboard,
  ShieldCheck,
  KeyRound,
  Users,
  CreditCard,
  Globe,
  BookOpen,
  Code2,
  Settings2,
};
const platformItem = (item: { href: string }) =>
  item.href === '/administration' || item.href.startsWith('/administration/');
const filteredNavigation = computed(() =>
  page.props.navigation.filter(
    (item) =>
      item.label.toLowerCase().includes(search.value.toLowerCase()) ||
      item.section.toLowerCase().includes(search.value.toLowerCase()) ||
      (platformItem(item) && 'cloud administration'.includes(search.value.toLowerCase())),
  ),
);
const personalNavigation = computed(() => filteredNavigation.value.filter((item) => !platformItem(item)));
const platformNavigation = computed(() => filteredNavigation.value.filter(platformItem));
const personalSections = computed(() => [...new Set(personalNavigation.value.map((item) => item.section))]);
const platformSections = computed(() => [
  ...new Set(
    platformNavigation.value.filter((item) => item.key !== 'administration').map((item) => item.section),
  ),
]);
function toggleTheme() {
  theme.value = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
  personalTheme.value = true;
  try {
    localStorage.setItem(`itoc-theme:${user.value?.id}`, theme.value);
  } catch {
    /* Storage can be disabled. */
  }
  applyBranding();
}
onMounted(() => {
  try {
    const stored = localStorage.getItem(`itoc-theme:${user.value?.id}`);
    personalTheme.value = stored === 'light' || stored === 'dark';
    theme.value = stored === 'light' ? 'light' : 'dark';
  } catch {
    theme.value = 'dark';
  }
  applyBranding();
});
const branded = computed(() => page.props.organizationBranding);
function applyBranding() {
  const root = document.documentElement;
  for (const key of ['--bg', '--text', '--brand-primary', '--brand-secondary', '--brand-on-primary'])
    root.style.removeProperty(key);
  root.dataset.theme = personalTheme.value ? theme.value : branded.value?.theme || theme.value;
  if (!personalTheme.value) theme.value = root.dataset.theme === 'light' ? 'light' : 'dark';
  if (branded.value) {
    const brand = branded.value;
    if (!personalTheme.value || theme.value === brand.theme) {
      root.style.setProperty('--bg', brand.background_color);
      root.style.setProperty('--text', brand.text_color);
    }
    root.style.setProperty('--brand-primary', brand.primary_color);
    root.style.setProperty('--brand-secondary', brand.secondary_color);
    const rgb = brand.primary_color
      .slice(1)
      .match(/.{2}/g)
      ?.map((v) => {
        const n = parseInt(v, 16) / 255;
        return n <= 0.04045 ? n / 12.92 : ((n + 0.055) / 1.055) ** 2.4;
      }) || [0, 0, 0];
    const luminance = 0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2];
    root.style.setProperty('--brand-on-primary', luminance > 0.179 ? '#000000' : '#ffffff');
  }
}
onMounted(applyBranding);
watch(() => page.props.organizationBranding, applyBranding);
const active = (href: string) => {
  const current = new URL(page.url, 'http://workspace.local');
  const matches = (candidate: string) => {
    const target = new URL(candidate, current.origin);
    return (
      (current.pathname === target.pathname || current.pathname.startsWith(target.pathname + '/')) &&
      [...target.searchParams].every(([key, value]) => current.searchParams.get(key) === value)
    );
  };
  if (!matches(href)) return false;
  return !page.props.navigation.some((item) => item.href.length > href.length && matches(item.href));
};
</script>
<template>
  <Head
    ><link
      head-key="favicon"
      rel="icon"
      :type="branded?.favicon_url ? 'image/png' : 'image/svg+xml'"
      :href="branded?.favicon_url || '/favicon.svg?v=orbit-transparent'"
  /></Head>
  <div
    class="workspace"
    :class="{
      'tenant-branded': !!branded,
      'access-workspace': ['management/Access', 'management/PlatformControls'].includes(page.component),
    }"
    @keydown="keepNavigationFocus"
  >
    <a href="#main" class="skip-link">Skip to content</a>
    <button
      v-if="open"
      class="sidebar-scrim"
      tabindex="-1"
      aria-label="Close navigation"
      @click="closeNavigation"
    ></button>
    <aside
      id="workspace-navigation"
      ref="navigation"
      class="sidebar"
      :class="{ 'is-open': open }"
      :role="open ? 'dialog' : undefined"
      :aria-modal="open ? true : undefined"
      aria-label="Cloud workspace sidebar"
    >
      <button v-if="open" class="icon-button" aria-label="Close navigation" @click="closeNavigation">
        <X :size="20" />
      </button>
      <Link href="/dashboard" class="brand-link" @click="open = false"
        ><img
          v-if="branded?.logo_url"
          :src="branded.logo_url"
          :alt="branded.organization_name"
          class="organization-logo" /><Brand v-else
      /></Link>
      <label class="nav-search"
        ><Search :size="16" /><input
          v-model="search"
          type="search"
          placeholder="Search features and pages…"
          aria-label="Find a page"
      /></label>
      <nav aria-label="Workspace navigation">
        <section v-if="search.trim()" class="nav-results" aria-label="Matching pages">
          <p class="nav-section-label">{{ filteredNavigation.length }} matching pages</p>
          <div v-for="item in filteredNavigation" :key="item.key" class="nav-search-result">
            <small>{{ platformItem(item) ? 'Administration · ' : '' }}{{ item.section }}</small>
            <SidebarLink :item="item" :icons="icons" :active="active" @navigate="open = false" />
          </div>
        </section>
        <div v-show="!search.trim()" class="nav-directory">
          <div class="nav-directory-heading">
            <span>Explore workspace</span
            ><button
              type="button"
              class="nav-expand"
              @click="
                navigation?.querySelectorAll('details').forEach((group) => {
                  group.open = true;
                })
              "
            >
              Show all
            </button>
          </div>
          <SidebarGroup
            v-for="section in personalSections.filter((value) => value === 'Workspace')"
            :key="section"
            :section="section"
            :items="personalNavigation.filter((item) => item.section === section)"
            :open="!!search || (groups[section] ?? true)"
            :icons="icons"
            :active="active"
            @toggle="groupChanged(section, $event)"
            @navigate="open = false"
          />
          <details
            v-if="platformNavigation.length"
            class="nav-parent"
            :open="!!search || (groups['Cloud Administration'] ?? true)"
            @toggle="groupChanged('Cloud Administration', $event)"
          >
            <summary>
              <ShieldCheck :size="18" /><span>Cloud Administration</span><ChevronRight :size="14" />
            </summary>
            <SidebarLink
              v-for="item in platformNavigation.filter((item) => item.key === 'administration')"
              :key="item.key"
              :item="item"
              :icons="icons"
              :active="active"
              @navigate="open = false"
            />
            <SidebarGroup
              v-for="section in platformSections"
              :key="section"
              :section="section"
              :items="
                platformNavigation.filter((item) => item.key !== 'administration' && item.section === section)
              "
              :open="!!search || (groups[`cloud:${section}`] ?? true)"
              :icons="icons"
              :active="active"
              @toggle="groupChanged(`cloud:${section}`, $event)"
              @navigate="open = false"
            />
          </details>
          <details
            v-if="personalNavigation.some((item) => item.section === 'AI Assistant')"
            class="nav-parent"
            :open="!!search || (groups.Products ?? true)"
            @toggle="groupChanged('Products', $event)"
          >
            <summary><Sparkles :size="18" /><span>Products</span><ChevronRight :size="14" /></summary>
            <SidebarGroup
              section="AI Assistant"
              :items="personalNavigation.filter((item) => item.section === 'AI Assistant')"
              :open="!!search || (groups['product:ai-assistant'] ?? true)"
              :icons="icons"
              :active="active"
              @toggle="groupChanged('product:ai-assistant', $event)"
              @navigate="open = false"
            >
              <div v-if="page.props.productWorkspace" class="product-website-picker">
                <label for="product-website-switcher">AI Assistant website</label>
                <SearchSelect
                  v-if="page.props.productWorkspace.websites.length > 1"
                  id="product-website-switcher"
                  :value="page.props.productWorkspace.current?.id || ''"
                  @change="switchProductWebsite"
                >
                  <option value="" disabled>Choose website</option>
                  <option
                    v-for="site in page.props.productWorkspace.websites"
                    :key="site.id"
                    :value="site.id"
                  >
                    {{ site.name }}
                  </option>
                </SearchSelect>
                <span v-else>{{ page.props.productWorkspace.current?.name || 'Register your website' }}</span>
              </div>
            </SidebarGroup>
          </details>
          <SidebarGroup
            v-for="section in personalSections.filter(
              (value) => value !== 'Workspace' && value !== 'AI Assistant',
            )"
            :key="section"
            :section="section"
            :items="personalNavigation.filter((item) => item.section === section)"
            :open="!!search || (groups[section] ?? true)"
            :icons="icons"
            :active="active"
            @toggle="groupChanged(section, $event)"
            @navigate="open = false"
          />
        </div>
        <p v-if="!filteredNavigation.length" class="nav-empty">No matching pages.</p>
      </nav>
      <div class="sidebar-bottom">
        <a href="https://itechorbit.com/home" target="_blank" rel="noopener noreferrer"
          ><Globe :size="16" /> iTechOrbit workspace <ArrowUpRight :size="14" /></a
        ><span><ShieldCheck :size="13" /> Thoughtful engineering.</span>
      </div>
    </aside>
    <div class="workspace-content" :inert="open">
      <header class="topbar">
        <div class="breadcrumbs">
          <button
            class="icon-button mobile-menu"
            ref="navigationToggle"
            :aria-expanded="open"
            aria-controls="workspace-navigation"
            aria-label="Toggle navigation"
            @click="open = !open"
          >
            <X v-if="open" :size="20" /><Menu v-else :size="20" /></button
          ><LayoutDashboard :size="17" /><ChevronRight :size="14" /><span>{{ workspaceLabel }}</span>
        </div>
        <div class="topbar-actions">
          <Link
            href="/manage/notifications"
            class="small-link header-notifications"
            :aria-label="`Notifications: ${page.props.unreadNotifications || 0} unread`"
            ><Bell :size="18" aria-hidden="true" /><span class="notification-label">Notifications</span>
            <span v-if="page.props.unreadNotifications" class="badge">{{
              page.props.unreadNotifications
            }}</span></Link
          >
          <button
            class="theme-button"
            :aria-label="theme === 'dark' ? 'Switch to light theme' : 'Switch to dark theme'"
            @click="toggleTheme"
          >
            <Sun :size="16" :class="{ selected: theme === 'light' }" /><Moon
              :size="16"
              :class="{ selected: theme === 'dark' }"
            />
          </button>
          <div class="workspace-switch">
            <div>
              <Link
                v-if="singleOrganization"
                :href="`/organizations/${singleOrganization.id}/overview`"
                class="workspace-organization-name"
                :title="singleOrganization.name"
                >{{ singleOrganization.name }}</Link
              >
              <strong v-else>{{ workspaceLabel }}</strong>
              <label
                v-if="page.props.workspaceContext && page.props.workspaceContext.organizations.length > 1"
                class="sr-only"
                for="organization-switcher"
                >Organization workspace</label
              >
              <SearchSelect
                v-if="page.props.workspaceContext && page.props.workspaceContext.organizations.length > 1"
                id="organization-switcher"
                :value="page.props.workspaceContext.current?.id || ''"
                @change="switchOrganization"
              >
                <option value="">All organizations</option>
                <option
                  v-for="org in page.props.workspaceContext.organizations"
                  :key="org.id"
                  :value="org.id"
                >
                  {{ org.name }}
                </option>
              </SearchSelect>
              <Link
                v-else-if="!singleOrganization && user?.email_verified_at"
                href="/organizations"
                class="small-link"
                >Create organization</Link
              >
            </div>
          </div>
          <span class="header-separator"></span
          ><Link href="/settings/profile" class="account-link"
            ><span class="avatar">{{ user?.name.charAt(0).toUpperCase() }}</span
            ><span
              ><strong>{{ user?.name }}</strong
              ><small>{{ user?.role_label }}</small></span
            ></Link
          ><Link href="/logout" method="post" as="button" class="icon-button" aria-label="Sign out"
            ><LogOut :size="18"
          /></Link>
        </div>
      </header>
      <main id="main" tabindex="-1" class="main-content">
        <VerificationBanner v-if="user && !user.email_verified_at" />
        <section
          v-if="page.props.pendingInvitations?.length && !page.props.workspaceContext?.current"
          class="notice"
          aria-label="Pending invitations"
        >
          <strong>You have pending invitations</strong>
          <p v-for="invite in page.props.pendingInvitations" :key="invite.workspace + invite.expires_at">
            {{ invite.workspace }} · expires {{ new Date(invite.expires_at).toLocaleDateString() }}
          </p>
          <p>Open the invitation link in your email to review and accept.</p>
        </section>
        <PageFeedback />
        <slot />
      </main>
      <footer class="workspace-footer">
        <div class="workspace-footer-inner">
          <span>iTechOrbit <strong>Cloud</strong></span
          ><span>Thoughtful engineering. Clear operations.</span>
        </div>
      </footer>
    </div>
    <OrganizationAssistant
      v-if="user?.email_verified_at && page.props.organizationAssistant?.enabled"
      :key="`${user?.id}:${page.props.organizationAssistant.organization?.id || ''}:${page.props.productWorkspace?.current?.id || ''}:${page.props.organizationAssistant.chatbot?.id || ''}`"
      :configuration="page.props.organizationAssistant"
    />
  </div>
</template>
