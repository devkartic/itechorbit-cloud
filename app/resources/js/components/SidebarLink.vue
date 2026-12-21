<script setup lang="ts">
import type { Component } from 'vue';
import { Link } from '@inertiajs/vue3';
import { LayoutDashboard } from 'lucide-vue-next';
defineProps<{
  item: { key: string; label: string; href: string; icon: string };
  icons: Record<string, Component>;
  active: (href: string) => boolean;
}>();
const emit = defineEmits<{ navigate: [] }>();
</script>
<template>
  <Link
    :href="item.href"
    class="nav-item"
    :class="{ active: active(item.href) }"
    :aria-current="active(item.href) ? 'page' : undefined"
    @click="emit('navigate')"
  >
    <component :is="icons[item.icon] || LayoutDashboard" :size="18" /><span>{{ item.label }}</span
    ><span v-if="active(item.href)" class="nav-active-dot"></span>
  </Link>
</template>
