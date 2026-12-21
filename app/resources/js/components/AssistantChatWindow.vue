<script setup lang="ts">
import { assistantParagraphs, assistantReferences } from '@/lib/assistantReply';
import { computed, nextTick, ref, watch } from 'vue';
import { ArrowUp, ArrowUpRight, RotateCcw, ShieldCheck, Sparkles } from 'lucide-vue-next';
import '../../widget/assistant.css';
const cloudOrigin = window.location.origin;
const question = defineModel<string>({ required: true });
const props = defineProps<{
  websiteName: string;
  welcome: string;
  messages: { role: 'user' | 'assistant'; text: string; sources?: { title: string; url?: string }[] }[];
  busy: boolean;
  enabled: boolean;
  error: string;
  notice?: string;
  brandColor: string;
  websiteOrigin: string;
  supportUrl?: string | null;
}>();
const supportLink = computed(() => {
  try {
    const url = new URL(props.supportUrl || '');
    return url.protocol === 'https:' && url.origin === new URL(props.websiteOrigin).origin
      ? url.href
      : undefined;
  } catch {
    return undefined;
  }
});
const brandStyle = computed(() => {
  const color = /^#[a-f0-9]{6}$/i.test(props.brandColor) ? props.brandColor : '#7542cc';
  const rgb = color
    .slice(1)
    .match(/.{2}/g)!
    .map((v) => {
      const n = parseInt(v, 16) / 255;
      return n <= 0.04045 ? n / 12.92 : ((n + 0.055) / 1.055) ** 2.4;
    });
  return {
    '--io-accent': color,
    '--io-on-accent': 0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2] > 0.179 ? '#000' : '#fff',
  };
});
const emit = defineEmits<{ send: []; clear: [] }>();
const log = ref<HTMLElement | null>(null);
const input = ref<HTMLTextAreaElement | null>(null);
function send() {
  if (!props.busy && props.enabled && question.value.trim()) emit('send');
}
async function suggest(text: string) {
  question.value = text;
  await nextTick();
  send();
}
function clear() {
  if (props.busy) return;
  emit('clear');
  input.value?.focus();
}
function keydown(event: KeyboardEvent) {
  if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
    event.preventDefault();
    send();
  }
}
watch(
  () => [props.messages.length, props.busy],
  async () => {
    await nextTick();
    if (log.value) log.value.scrollTop = log.value.scrollHeight;
  },
);
</script>
<template>
  <div class="io-assistant io-assistant--embedded">
    <section class="io-panel" aria-label="AI Assistant" :style="brandStyle">
      <header class="io-header">
        <span class="io-brand-icon"><Sparkles :size="19" aria-hidden="true" /></span>
        <div class="io-brand">
          <strong>AI Assistant</strong><small>{{ websiteName }}</small>
        </div>
        <button
          type="button"
          class="io-icon"
          aria-label="Clear chat"
          title="Clear chat"
          :disabled="busy || !messages.length"
          @click="clear"
        >
          <RotateCcw :size="17" />
        </button>
      </header>
      <div
        ref="log"
        class="io-content"
        role="log"
        aria-live="polite"
        aria-relevant="additions"
        :aria-busy="busy"
      >
        <div v-if="!messages.length" class="io-welcome">
          <p class="io-eyebrow">YOUR WEBSITE, EXPLAINED</p>
          <h2>How can I help?</h2>
          <p class="io-intro">{{ welcome }}</p>
          <div v-if="enabled" class="io-prompts">
            <button type="button" class="io-prompt" @click="suggest('What does this website offer?')">
              <span>What does this website offer?</span><ArrowUpRight :size="14" />
            </button>
            <button type="button" class="io-prompt" @click="suggest('How can I get in touch?')">
              <span>How can I get in touch?</span><ArrowUpRight :size="14" />
            </button>
          </div>
        </div>
        <div v-else class="io-transcript">
          <article
            v-for="(message, index) in messages"
            :key="index"
            class="io-message"
            :class="{ 'is-user': message.role === 'user' }"
          >
            <strong>{{ message.role === 'user' ? 'You' : 'AI Assistant' }}</strong>
            <p
              v-for="(paragraph, part) in assistantParagraphs(
                message.text,
                message.role === 'assistant' && !!message.sources?.length,
              )"
              :key="part"
            >
              {{ paragraph }}
            </p>
            <span v-if="message.sources?.length" class="io-reference-label">References</span>
            <ul v-if="message.sources?.length" class="io-sources" aria-label="Website references">
              <li
                v-for="(source, i) in assistantReferences(message.sources, websiteOrigin, cloudOrigin)"
                :key="i"
              >
                <a v-if="source.url" :href="source.url" target="_blank" rel="noopener noreferrer">{{
                  source.title
                }}</a
                ><span v-else>{{ source.title }}</span>
              </li>
            </ul>
          </article>
        </div>
      </div>
      <p v-if="busy" class="io-status io-typing" role="status"><i></i><i></i><i></i><span>Replying…</span></p>
      <p v-if="error" class="io-error" role="alert">{{ error }}</p>
      <p v-if="!enabled && notice" class="io-status" role="status">{{ notice }}</p>
      <form class="io-composer" @submit.prevent="send">
        <div class="io-input-wrap">
          <label class="sr-only" for="studio-assistant-question">Your question</label
          ><textarea
            id="studio-assistant-question"
            ref="input"
            v-model="question"
            rows="1"
            maxlength="2000"
            placeholder="Ask about this website…"
            :disabled="busy || !enabled"
            required
            @keydown="keydown"
          /><button
            class="io-send"
            aria-label="Send"
            title="Send message"
            :disabled="busy || !enabled || !question.trim()"
          >
            <ArrowUp :size="19" />
          </button>
        </div>
      </form>
      <p class="io-footer">
        <ShieldCheck :size="12" aria-hidden="true" /><span
          >AI answers may be imperfect. Avoid sharing sensitive information. Answers are based on this
          website.
          <a v-if="supportLink" :href="supportLink" target="_blank" rel="noopener noreferrer"
            >Contact support</a
          ></span
        >
      </p>
    </section>
  </div>
</template>
