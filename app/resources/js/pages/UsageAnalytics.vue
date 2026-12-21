<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
defineProps<{
  organization: { id: string; name: string } | null;
  periods: {
    data: {
      id: string;
      organization_id: string;
      organization_name: string;
      starts_at: string;
      ends_at: string;
      response_limit: number;
      used: number;
      reserved: number;
    }[];
    prev_page_url: string | null;
    next_page_url: string | null;
  };
  summary: {
    runs: number;
    reported_input_tokens: number;
    reported_output_tokens: number;
    unreported_token_runs: number;
    cost: string;
  };
}>();
</script>
<template>
  <Head title="Inference analytics" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization?.name || 'CLOUD AGGREGATES' }}</p>
      <h1>Inference analytics</h1>
      <p>
        Commercial responses and internal model tokens are measured separately. These reports contain no
        conversation text.
      </p>
    </div>
  </div>
  <div class="guide-grid">
    <section class="panel settings-panel">
      <h2>{{ summary.runs }}</h2>
      <p>Recorded inference operations</p>
    </section>
    <section class="panel settings-panel">
      <h2>{{ summary.reported_input_tokens }} / {{ summary.reported_output_tokens }}</h2>
      <p>
        Reported input / output tokens. {{ summary.unreported_token_runs }} runs did not report input tokens.
      </p>
    </section>
    <section class="panel settings-panel">
      <h2>{{ summary.cost }}</h2>
      <p>CPU/provider costs remain unknown until an explicit rate model is configured.</p>
    </section>
  </div>
  <section class="panel settings-panel">
    <h2>Response usage periods</h2>
    <div class="table-scroll">
      <table class="resource-table">
        <thead>
          <tr>
            <th v-if="!organization">Organization</th>
            <th>Period</th>
            <th>Responses used</th>
            <th>Reserved</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="period in periods.data" :key="period.id">
            <td v-if="!organization">{{ period.organization_name }}</td>
            <td>
              {{ new Date(period.starts_at).toLocaleString() }}<br />{{
                new Date(period.ends_at).toLocaleString()
              }}
            </td>
            <td>
              {{ period.used }} / {{ period.response_limit
              }}<progress
                :value="period.used"
                :max="Math.max(1, period.response_limit)"
                aria-label="Response usage"
              />
            </td>
            <td>{{ period.reserved }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="!periods.data.length">No recorded usage periods.</p>
    <Link v-if="periods.prev_page_url" :href="periods.prev_page_url">Previous</Link
    ><Link v-if="periods.next_page_url" :href="periods.next_page_url">Next</Link>
  </section>
</template>
