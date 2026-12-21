<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { formatMoney } from '@/lib/catalog';
defineProps<{
  organization: { id: string; name: string };
  invoice: {
    id: string;
    status: string;
    currency: string;
    subtotal_minor: number;
    credit_minor: number;
    discount_minor: number;
    tax_minor: number;
    total_minor: number;
    created_at: string;
    paid_at: string | null;
    snapshot: {
      plan_name?: string;
      billing_interval?: string;
      coverage_start?: string;
      coverage_end?: string;
      promotion_code?: string | null;
    };
  };
  items: { id: string; description: string; amount_minor: number }[];
}>();
function printInvoice() {
  window.print();
}
</script>
<template>
  <Head :title="`Invoice ${invoice.id}`" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">ITECHORBIT CLOUD · PREPAID BILLING</p>
      <h1>Invoice</h1>
      <p>{{ invoice.id }}</p>
    </div>
    <button class="button button-outline" @click="printInvoice">Print invoice</button>
  </div>
  <section class="panel settings-panel">
    <h2>{{ organization.name }}</h2>
    <p>{{ invoice.snapshot.plan_name }} · {{ invoice.snapshot.billing_interval }}</p>
    <p>Status: {{ invoice.status }} · Issued {{ new Date(invoice.created_at).toLocaleString() }}</p>
    <p v-if="invoice.snapshot.coverage_start && invoice.snapshot.coverage_end">
      Quoted coverage: {{ new Date(invoice.snapshot.coverage_start).toLocaleString() }} –
      {{ new Date(invoice.snapshot.coverage_end).toLocaleString() }}
    </p>
    <p v-if="invoice.paid_at">Payment verified {{ new Date(invoice.paid_at).toLocaleString() }}</p>
    <div class="table-scroll">
      <table class="resource-table">
        <thead>
          <tr>
            <th>Description</th>
            <th>Amount</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in items" :key="item.id">
            <td>{{ item.description }}</td>
            <td>{{ formatMoney(item.amount_minor, invoice.currency) }}</td>
          </tr>
          <tr>
            <td>Tax</td>
            <td>{{ formatMoney(invoice.tax_minor, invoice.currency) }}</td>
          </tr>
          <tr>
            <th>Total</th>
            <th>{{ formatMoney(invoice.total_minor, invoice.currency) }}</th>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="invoice.snapshot.promotion_code">Promotion: {{ invoice.snapshot.promotion_code }}</p>
    <p v-if="invoice.status === 'open'">
      Paid access begins after independent payment verification. Submit payment information from your
      subscription page.
    </p>
    <Link :href="`/organizations/${organization.id}/billing`" class="button button-outline"
      >Subscription &amp; billing</Link
    >
  </section>
</template>
