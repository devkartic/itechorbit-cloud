export interface CatalogProduct {
  id: string;
  code: string;
  name: string;
}
export interface CatalogPlan {
  id: string;
  name: string;
  code: string;
  product: CatalogProduct;
  billing_cycle: string;
  version_id: string | null;
  yearly_price_minor?: number | null;
  price_minor: number | null;
  currency: string | null;
  is_active: boolean;
  is_public: boolean;
  is_purchasable: boolean;
  limits: Record<string, number | boolean>;
}

export function groupPlans(plans: CatalogPlan[]) {
  const products = new Map<string, { product: CatalogProduct; plans: CatalogPlan[] }>();
  for (const plan of plans) {
    if (!products.has(plan.product.id)) products.set(plan.product.id, { product: plan.product, plans: [] });
    products.get(plan.product.id)!.plans.push(plan);
  }
  return Array.from(products.values())
    .sort((a, b) => a.product.name.localeCompare(b.product.name))
    .map((group) => ({
      ...group,
      plans: group.plans.sort(
        (a, b) => (a.price_minor ?? Infinity) - (b.price_minor ?? Infinity) || a.name.localeCompare(b.name),
      ),
    }));
}

export function formatMoney(value: number | null, currency: string | null): string {
  if (value === null || !currency) return 'Pricing unavailable';
  try {
    return new Intl.NumberFormat(currency === 'USD' ? 'en-US' : undefined, {
      style: 'currency',
      currency,
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(value / 100);
  } catch {
    return `${currency} ${(value / 100).toFixed(2)}`;
  }
}

export function canPurchasePlan(plan: CatalogPlan): boolean {
  return !!(
    plan.version_id &&
    plan.is_active &&
    plan.is_public &&
    plan.is_purchasable &&
    plan.price_minor !== null &&
    plan.currency
  );
}
