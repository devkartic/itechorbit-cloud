<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowUpRight, ShieldCheck } from 'lucide-vue-next';
import PageFeedback from '@/components/PageFeedback.vue';
import Brand from '@/components/Brand.vue';
import OrbitArt from '@/components/OrbitArt.vue';
</script>
<template>
  <Head
    ><link head-key="favicon" rel="icon" type="image/svg+xml" href="/favicon.svg?v=orbit-transparent"
  /></Head>
  <div class="auth-page">
    <a class="skip-link" href="#auth-main">Skip to content</a>
    <header class="auth-header">
      <Link href="/login" class="brand-link"><Brand /></Link
      ><a href="https://itechorbit.com/" target="_blank" rel="noopener noreferrer"
        >Back to iTechOrbit <ArrowUpRight :size="16"
      /></a>
    </header>
    <main id="auth-main" class="auth-grid">
      <section class="auth-story">
        <p class="eyebrow"><span class="tiny-dot"></span> YOUR NEXT CHAPTER, CONNECTED.</p>
        <h1>Thoughtful tools.<br />Extraordinary<br /><span>possibilities.</span></h1>
        <p>A clear space for your products, your knowledge, and the conversations that matter.</p>
        <div class="auth-orbit"><OrbitArt /></div>
        <p class="auth-promise"><ShieldCheck :size="17" /> Built with clarity. Ready to grow with you.</p>
      </section>
      <section class="auth-form-area" aria-label="Account access">
        <div class="auth-card"><PageFeedback /><slot /></div>
        <p class="auth-footnote">iTechOrbit Cloud · Engineering with AI</p>
      </section>
    </main>
  </div>
</template>
