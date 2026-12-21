export interface PlanChangeQuote {
  scheduled: boolean;
  monthly_upgrade?: boolean;
  additional_responses?: number;
  expires_at?: string;
  quote_token?: string;
  subtotal_minor: number;
  credit_minor: number;
  discount_minor: number;
  tax_minor: number;
  total_minor: number;
  recurring_minor: number;
  currency: string;
  coverage_start: string;
  coverage_end: string;
  limits: Record<string, number | boolean>;
}

export interface BillingSubscription {
  id: string;
  billing_interval: string;
  paid_through: string | null;
  price_minor: number;
  currency: string;
  grace_ends_at: string | null;
  cancel_at_period_end: boolean;
  auto_renew: boolean;
  plan_id: string;
  plan_version_id: string;
  plan_name: string;
  status: string;
  access_kind: string;
  period_end: string | null;
  limits: Record<string, number | boolean> | null;
}
