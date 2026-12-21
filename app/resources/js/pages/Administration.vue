<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import type { PlanLimits } from '@/types';
defineProps<{
  canManagePlan: boolean;
  canReviewWebsiteClaims?: boolean;
  canActivateSubscriptions: boolean;
  canReviewPayments: boolean;
  plan: { id: string; name: string; price_minor: number | null; currency: string | null; limits: PlanLimits };
  subscriptions: {
    id: string;
    organization_id: string;
    organization_name: string;
    status: string;
    period_end: string | null;
  }[];
}>();
</script>
<template>
  <Head title="Platform summary" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">PLATFORM ADMINISTRATION</p>
      <h1>Platform summary</h1>
      <p>Manage subscription terms and review product access through the commercial workspace.</p>
    </div>
    <span class="badge">Privileged · audited</span>
  </div>
  <Link
    v-if="canManagePlan || canActivateSubscriptions || canReviewPayments"
    href="/administration/commerce"
    class="button button-outline"
    >Billing lifecycle dashboard</Link
  >
  <Link v-if="canReviewWebsiteClaims" href="/administration/website-claims" class="small-link"
    >Website ownership review</Link
  >
  <section class="panel settings-panel">
    <h2>AI Assistant · Standard monthly</h2>
    <p>
      Changes apply to future activations. Active billing periods retain their original price and limit
      snapshot.
    </p>
    <p>
      Fixed capabilities: one website, one AI Assistant, six-hour synchronization, API access, and branding.
    </p>
    <p>
      Current plan defaults: {{ plan.limits.monthly_responses }} monthly responses and
      {{ plan.limits.indexed_pages }} indexed pages.
    </p>
    <Link v-if="canManagePlan" href="/administration/manage/plans" class="button button-primary"
      >Manage plan versions</Link
    >
  </section>
  <section class="panel tenant-section">
    <div class="panel-heading">
      <div>
        <h2>Recent subscription requests</h2>
        <p class="muted-small">
          Most recent 50 · paid access requires verified payment or an authorized complimentary grant.
        </p>
      </div>
    </div>
    <div class="tenant-section-body">
      <div class="table-scroll">
        <table class="resource-table">
          <thead>
            <tr>
              <th>Organization</th>
              <th>Status</th>
              <th>Period end</th>
              <th>Access review</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="subscription in subscriptions" :key="subscription.id">
              <td>{{ subscription.organization_name }}</td>
              <td>{{ subscription.status }}</td>
              <td>
                {{ subscription.period_end ? new Date(subscription.period_end).toLocaleDateString() : '—' }}
              </td>
              <td>
                <div class="button-row button-row--inline">
                  <Link v-if="canReviewPayments" href="/administration/manage/approvals" class="small-link"
                    >Review submitted payments</Link
                  >
                  <Link
                    v-if="canActivateSubscriptions"
                    href="/administration/manage/subscriptions"
                    class="small-link"
                    >Manage subscription access</Link
                  >
                  <span v-if="!canReviewPayments && !canActivateSubscriptions" class="muted-small"
                    >Restricted</span
                  >
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="!subscriptions.length" class="inline-empty">No subscription requests yet.</p>
    </div>
  </section>
</template>
