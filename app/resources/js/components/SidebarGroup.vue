<script setup lang="ts">
import type { Component } from 'vue';
import SidebarLink from '@/components/SidebarLink.vue';
import { ChevronRight } from 'lucide-vue-next';
interface Item {
  key: string;
  label: string;
  href: string;
  icon: string;
  section: string;
}
defineProps<{
  section: string;
  items: Item[];
  open: boolean;
  icons: Record<string, Component>;
  active: (href: string) => boolean;
}>();
const emit = defineEmits<{ toggle: [event: Event]; navigate: [] }>();
</script>
<template>
  <details class="nav-group" :open="open" @toggle="emit('toggle', $event)">
    <summary>{{ section }}<ChevronRight :size="14" /></summary>
    <slot />
    <SidebarLink
      v-for="item in items"
      :key="item.key"
      :item="item"
      :icons="icons"
      :active="active"
      @navigate="emit('navigate')"
    />
  </details>
</template>
