export function formatPlanPrice(value: string | number | null): string {
  const text = String(value ?? '');
  if (!/^[0-9]+(?:\.[0-9]{1,2})?$/.test(text)) return text;
  const [whole, fraction = ''] = text.split('.');
  return `${whole}.${fraction.padEnd(2, '0')}`;
}

export function planPriceFromMinor(value: number | null): string {
  if (value === null) return '';
  return `${Math.floor(value / 100)}.${String(value % 100).padStart(2, '0')}`;
}
