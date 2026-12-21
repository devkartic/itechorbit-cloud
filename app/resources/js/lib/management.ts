export interface Option {
  value: string;
  label: string;
}
export interface Column {
  key: string;
  label: string;
  sortable: boolean;
}
export interface Action {
  label: string;
  icon?: string;
  destructive?: boolean;
  confirmation?: boolean;
  href?: string;
  url?: string;
  method?: 'post' | 'patch';
  data?: Record<string, string | boolean | number>;
}
export interface Row {
  id: string;
  actions: Action[];
  [key: string]: unknown;
}
export interface Pagination {
  data: Row[];
  current_page: number;
  last_page: number;
  from: number | null;
  to: number | null;
  total: number;
  prev_page_url: string | null;
  next_page_url: string | null;
}
export interface Filter {
  key: string;
  label: string;
  options?: Option[];
}
export type Filters = Record<string, string | number | null>;
export function readableLabel(value: string): string {
  const text = value.replace(/[_.]+/g, ' ').trim();
  return text ? text.charAt(0).toUpperCase() + text.slice(1) : '—';
}
export function display(value: unknown, key = ''): string {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'object') return JSON.stringify(value, null, 2);
  if ((key.endsWith('_at') || key.endsWith('_end')) && typeof value === 'string')
    return new Date(value).toLocaleString();
  if (['state', 'status', 'access_kind', 'kind', 'action', 'event'].includes(key))
    return readableLabel(String(value));
  return String(value);
}
export function contextualUrl(href: string, back: string): string {
  const source = new URL(back, 'http://workspace.local');
  const target = new URL(href, source.origin);
  const organization = source.pathname.match(/^\/organizations\/([^/]+)\//)?.[1];
  const website = source.searchParams.get('product_website');
  let scoped = href;
  if (
    organization &&
    website &&
    target.origin === source.origin &&
    target.pathname.startsWith(`/organizations/${organization}/`) &&
    !target.searchParams.has('product_website')
  ) {
    scoped += (scoped.includes('?') ? '&' : '?') + 'product_website=' + encodeURIComponent(website);
  }
  return scoped + (scoped.includes('?') ? '&' : '?') + 'return_to=' + encodeURIComponent(back);
}
