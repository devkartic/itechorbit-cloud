<script setup lang="ts">
import FormErrors from '@/components/FormErrors.vue';
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import {
  Eye,
  Trash2,
  Pencil,
  Archive,
  Ban,
  Pause,
  CircleX,
  Play,
  BookOpen,
  RefreshCw,
  MailCheck,
  Check,
  ShieldCheck,
  Upload,
  Settings2,
} from 'lucide-vue-next';
import { contextualUrl, type Action } from '@/lib/management';
const props = defineProps<{ action: Action; back: string; context?: string }>();
const icons = {
  eye: Eye,
  trash: Trash2,
  pencil: Pencil,
  archive: Archive,
  ban: Ban,
  pause: Pause,
  'circle-x': CircleX,
  play: Play,
  book: BookOpen,
  refresh: RefreshCw,
  mail: MailCheck,
  check: Check,
  shield: ShieldCheck,
  upload: Upload,
  settings: Settings2,
};
const icon = computed(() => icons[props.action.icon as keyof typeof icons] || Settings2);
const form = useForm<Record<string, string | boolean | number>>({});
const label = computed(() => props.action.label + (props.context ? ` · ${props.context}` : ''));
const tooltipVisible = ref(false);
const tooltip = ref<HTMLElement | null>(null);
const tooltipPosition = ref({ left: '0px', top: '0px' });
function hideTooltip() {
  tooltipVisible.value = false;
  window.removeEventListener('scroll', hideTooltip, true);
  window.removeEventListener('resize', hideTooltip);
}
async function showTooltip(event: Event) {
  const anchor = event.currentTarget as HTMLElement;
  tooltipVisible.value = true;
  await nextTick();
  if (!tooltipVisible.value || !tooltip.value || !anchor.isConnected) return;
  const rect = anchor.getBoundingClientRect();
  const box = tooltip.value.getBoundingClientRect();
  const left = Math.max(
    8,
    Math.min(rect.left + rect.width / 2 - box.width / 2, window.innerWidth - box.width - 8),
  );
  const above = rect.top - box.height - 8;
  const top = above >= 8 ? above : Math.min(rect.bottom + 8, window.innerHeight - box.height - 8);
  tooltipPosition.value = { left: `${left}px`, top: `${Math.max(8, top)}px` };
  window.addEventListener('scroll', hideTooltip, true);
  window.addEventListener('resize', hideTooltip);
}
onBeforeUnmount(hideTooltip);
function confirmed(event?: Event) {
  if (props.action.confirmation && !window.confirm(`${props.action.label}?`)) {
    event?.preventDefault();
    return false;
  }
  return true;
}
function perform() {
  if (form.processing || !confirmed()) return;
  form
    .transform(() => props.action.data || {})
    .submit(props.action.method || 'post', props.action.url!, { preserveScroll: true });
}
</script>
<template>
  <span
    class="action-icon-wrap"
    @mouseenter="showTooltip"
    @mouseleave="hideTooltip"
    @focusin="showTooltip"
    @focusout="hideTooltip"
    @pointerdown="hideTooltip"
    @keydown.esc="hideTooltip"
  >
    <Link
      v-if="action.href"
      :href="contextualUrl(action.href, back)"
      class="action-icon"
      :class="{ 'is-destructive': action.destructive }"
      :aria-label="label"
      @click="confirmed"
      ><component :is="icon" :size="14" aria-hidden="true"
    /></Link>
    <button
      v-else
      type="button"
      class="action-icon"
      :class="{ 'is-destructive': action.destructive }"
      :aria-label="label"
      :disabled="form.processing"
      @click="perform"
    >
      <component :is="icon" :size="14" aria-hidden="true" />
    </button>
    <Teleport to="body">
      <span
        v-if="tooltipVisible"
        ref="tooltip"
        class="action-tooltip action-tooltip--floating"
        :style="tooltipPosition"
        role="tooltip"
        >{{ action.label }}</span
      >
    </Teleport>
    <FormErrors :errors="form.errors" />
  </span>
</template>
