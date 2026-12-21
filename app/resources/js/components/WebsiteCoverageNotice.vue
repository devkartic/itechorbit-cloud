<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { TriangleAlert } from 'lucide-vue-next';
import type { WebsiteSyncProgress } from '@/types';
const props = defineProps<{ progress: WebsiteSyncProgress | null; billingUrl?: string | null }>();
const remaining = computed(() =>
  Math.max(0, (props.progress?.discovered || 0) - (props.progress?.checked || 0)),
);
</script>
<template>
  <section
    v-if="progress?.state === 'limited'"
    class="notice notice--warning coverage-notice"
    role="status"
    aria-label="Website coverage incomplete"
  >
    <div class="coverage-notice-heading">
      <TriangleAlert :size="20" aria-hidden="true" />
      <h3>Website coverage incomplete</h3>
    </div>
    <p>
      The crawl reached its current limit before checking all discovered URLs. Your AI Assistant can answer
      from ready pages, but information on unchecked pages may be missing.
    </p>
    <dl class="coverage-notice-metrics">
      <div>
        <dt>URLs checked</dt>
        <dd>{{ progress.checked }} of {{ progress.discovered }}</dd>
      </div>
      <div>
        <dt>URLs not yet checked</dt>
        <dd>{{ remaining }}</dd>
      </div>
      <div>
        <dt>Saved pages ready</dt>
        <dd>{{ progress.index.ready }} of {{ progress.index.total }}</dd>
      </div>
      <div v-if="progress.limit !== null">
        <dt>Current crawl limit</dt>
        <dd>{{ progress.limit }} URL checks per run</dd>
      </div>
    </dl>
    <p>
      <strong>Next step:</strong> Contact your Cloud administrator to upgrade this website’s subscription
      plan. After the upgrade is active, synchronize the website again.
    </p>
    <p class="coverage-notice-detail">
      100% indexing applies only to saved pages; it does not mean the entire website is covered. Discovered
      URLs may include pages excluded by your crawl rules.
    </p>
    <div v-if="billingUrl" class="button-row">
      <Link :href="billingUrl" class="button button-outline">View subscription &amp; billing</Link>
    </div>
  </section>
</template>
<style scoped>
.coverage-notice-heading {
  display: flex;
  gap: 10px;
  align-items: center;
}
.coverage-notice-heading svg {
  flex-shrink: 0;
}
.coverage-notice-heading h3 {
  margin: 0;
  font-size: 16px;
  line-height: 1.4;
}
.coverage-notice p {
  margin: 12px 0 0;
}
.coverage-notice-metrics {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 160px), 1fr));
  gap: 16px;
  margin: 16px 0;
}
.coverage-notice-metrics dt {
  font-size: 13px;
}
.coverage-notice-metrics dd {
  margin: 4px 0 0;
  color: var(--text);
  font-weight: 650;
}
.coverage-notice-detail {
  font-size: 13px;
}
</style>
