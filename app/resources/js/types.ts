import type { PageProps } from '@inertiajs/core';
export interface User {
  id: number;
  name: string;
  email: string;
  email_verified_at: string | null;
  created_at: string;
  role_label: string;
}
export interface SharedProps extends PageProps {
  auth: { user: User | null };
  flash: { status: string | null };
  apiUrl: string;
  unreadNotifications?: number;
  organizationBranding?: {
    theme: string;
    primary_color: string;
    secondary_color: string;
    background_color: string;
    text_color: string;
    organization_name: string;
    logo_url: string | null;
    favicon_url: string | null;
  } | null;
  workspaceContext?: {
    cloudWorkspace: boolean;
    mode: 'cloud' | 'organization';
    current: { id: string; name: string; onboarding_status: 'draft' | 'ready' } | null;
    organizations: { id: string; name: string; onboarding_status: 'draft' | 'ready' }[];
  } | null;
  productWorkspace?: {
    name: string;
    code: string;
    base: string;
    websites: { id: string; name: string; origin: string }[];
    current: { id: string; name: string; origin: string } | null;
  } | null;
  organizationAssistant?: {
    enabled: boolean;
    organization: { id: string; name: string } | null;
    chatbot: {
      id: string;
      name: string;
      website_name: string;
      website_origin: string;
      welcome_message: string;
    } | null;
    canChat: boolean;
    setupUrl: string;
    notice: string;
  } | null;
  pendingInvitations?: { workspace: string; expires_at: string }[];
  permissionFeatures?: Record<string, { label: string; description: string }>;
  navigation: { key: string; label: string; href: string; icon: string; section: string }[];
}

export interface PlanLimits {
  websites: number;
  chatbots: number;
  monthly_responses: number;
  indexed_pages: number;
  sync_interval_hours: number;
  api_access: boolean;
  widget: boolean;
  conversation_history: boolean;
}

export interface WebsiteSyncProgress {
  coverage?: { skipped: number; failed: number; truncated: number };
  state: string;
  percent: number | null;
  poll: boolean;
  checked: number;
  discovered: number;
  saved: number;
  limit: number | null;
  crawl_percent: number | null;
  updated_at: string | null;
  index: { total: number; ready: number; pending: number; failed: number; waiting: number; percent: number };
}
