<script setup lang="ts">
import { assistantParagraphs, assistantReferences } from '@/lib/assistantReply';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Sparkles, ArrowUp, ArrowUpRight, RotateCcw, ShieldCheck, X } from 'lucide-vue-next';
import '../../widget/assistant.css';
import type { SharedProps } from '@/types';
import { privateJson, PrivateRequestError } from '@/lib/privateJson';
import { requestId } from '@/lib/requestId';
const props = defineProps<{ configuration: NonNullable<SharedProps['organizationAssistant']> }>();
const open = ref(false);
const question = ref('');
const busy = ref(false);
const error = ref('');
const launcher = ref<HTMLButtonElement | null>(null);
const input = ref<HTMLTextAreaElement | null>(null);
const log = ref<HTMLDivElement | null>(null);
const messages = ref<
  {
    role: 'user' | 'assistant';
    text: string;
    supported?: boolean;
    sources?: { title: string; url?: string }[];
  }[]
>([]);
const pending = ref<{ question: string; id: string } | null>(null);
let controller: AbortController | null = null;
let disposed = false;
const title = 'AI Assistant';
const websiteName = computed(() => props.configuration.chatbot?.website_name || '');
async function toggle() {
  open.value = !open.value;
  await nextTick();
  if (open.value) input.value?.focus();
  else launcher.value?.focus();
}
function clear() {
  if (busy.value) return;
  messages.value = [];
  question.value = '';
  pending.value = null;
  error.value = '';
}
async function send() {
  const text = question.value.trim();
  const { organization, chatbot, canChat } = props.configuration;
  if (!text || busy.value || !organization || !chatbot || !canChat) return;
  busy.value = true;
  error.value = '';
  controller = new AbortController();
  const deadline = window.setTimeout(() => controller?.abort(), 170000);
  if (pending.value?.question !== text) {
    pending.value = { question: text, id: requestId() };
    messages.value.push({ role: 'user', text });
  }
  question.value = '';
  try {
    const result = await privateJson(
      `/organizations/${organization.id}/chatbots/${chatbot.id}/preview`,
      { message: text, request_id: pending.value.id },
      'POST',
      controller.signal,
    );
    if (disposed || !props.configuration.canChat) return;
    messages.value.push({
      role: 'assistant',
      text: result.message,
      supported: result.evidence,
      sources: result.sources,
    });
    pending.value = null;
  } catch (e) {
    if (disposed || !props.configuration.canChat) return;
    if (e instanceof PrivateRequestError && e.code !== 'request_in_progress_or_failed') pending.value = null;
    error.value = e instanceof Error ? e.message : 'The answer is unavailable. Please try again.';
    question.value = text;
  } finally {
    window.clearTimeout(deadline);
    if (!disposed) {
      busy.value = false;
      await nextTick();
      if (log.value) log.value.scrollTop = log.value.scrollHeight;
      input.value?.focus();
    }
  }
}
function composerKey(event: KeyboardEvent) {
  if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
    event.preventDefault();
    void send();
  }
}
function suggest(value: string) {
  question.value = value;
  void send();
}
const cloudOrigin = window.location.origin;

watch(
  () => props.configuration.canChat,
  (allowed) => {
    if (!allowed) {
      controller?.abort();
      messages.value = [];
      question.value = '';
      pending.value = null;
      error.value = '';
    }
  },
);
onBeforeUnmount(() => {
  disposed = true;
  controller?.abort();
  messages.value = [];
});
</script>
<template>
  <aside class="io-assistant" aria-label="Organization website AI Assistant">
    <button
      ref="launcher"
      class="io-launcher"
      type="button"
      :aria-expanded="open"
      aria-label="AI Assistant"
      aria-controls="organization-assistant-panel"
      @click="toggle"
    >
      <span class="io-launcher-icon"><Sparkles :size="18" aria-hidden="true" /></span><span>{{ title }}</span>
    </button>
    <section
      v-if="open"
      id="organization-assistant-panel"
      class="io-panel"
      role="dialog"
      aria-label="AI Assistant"
      @keydown.esc.stop.prevent="toggle"
    >
      <header class="io-header">
        <span class="io-brand-icon"><Sparkles :size="19" aria-hidden="true" /></span>
        <div class="io-brand">
          <strong>{{ title }}</strong
          ><small v-if="websiteName">{{ websiteName }}</small>
        </div>
        <button
          type="button"
          class="io-icon"
          aria-label="Reset conversation"
          title="Reset conversation"
          :disabled="busy || !messages.length"
          @click="clear"
        >
          <RotateCcw :size="17" />
        </button>
        <button
          type="button"
          class="io-icon"
          aria-label="Close assistant"
          title="Close assistant"
          @click="toggle"
        >
          <X :size="18" />
        </button>
      </header>
      <div ref="log" class="io-content" role="log" aria-live="polite" :aria-busy="busy">
        <div v-if="!messages.length" class="io-welcome">
          <p class="io-eyebrow">YOUR WEBSITE, EXPLAINED</p>
          <h2>How can I help?</h2>
          <p class="io-intro">
            {{ configuration.chatbot?.welcome_message || 'Hi! Ask me about your organization’s website.' }}
          </p>
          <div v-if="configuration.canChat" class="io-prompts">
            <button type="button" class="io-prompt" @click="suggest('What does this website offer?')">
              <span>What does this website offer?</span><ArrowUpRight :size="14" />
            </button>
            <button type="button" class="io-prompt" @click="suggest('How can I get in touch?')">
              <span>How can I get in touch?</span><ArrowUpRight :size="14" />
            </button>
          </div>
          <template v-else
            ><p class="io-notice">{{ configuration.notice }}</p>
            <Link class="io-prompt" :href="configuration.setupUrl"
              ><span>{{ configuration.organization ? 'Open assistant setup' : 'Choose organization' }}</span
              ><ArrowUpRight :size="14" /></Link
          ></template>
        </div>
        <div v-else class="io-transcript">
          <article
            v-for="(message, index) in messages"
            :key="index"
            class="io-message"
            :class="{ 'is-user': message.role === 'user' }"
          >
            <strong>{{ message.role === 'user' ? 'You' : title }}</strong>
            <p
              v-for="(paragraph, part) in assistantParagraphs(
                message.text,
                message.role === 'assistant' && !!message.sources?.length,
              )"
              :key="part"
            >
              {{ paragraph }}
            </p>
            <small v-if="message.role === 'assistant'">{{
              message.supported ? 'From your organization’s website' : 'No supported answer found'
            }}</small>
            <span v-if="message.sources?.length" class="io-reference-label">References</span>
            <ul v-if="message.sources?.length" class="io-sources" aria-label="Website references">
              <li
                v-for="(source, sourceIndex) in assistantReferences(
                  message.sources,
                  configuration.chatbot?.website_origin,
                  cloudOrigin,
                )"
                :key="sourceIndex"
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
      <form class="io-composer" @submit.prevent="send">
        <div class="io-input-wrap">
          <label class="sr-only" for="assistant-question">Your question</label
          ><textarea
            id="assistant-question"
            ref="input"
            v-model="question"
            rows="1"
            maxlength="2000"
            placeholder="Ask about this website…"
            :disabled="busy || !configuration.canChat"
            required
            @keydown="composerKey"
          /><button
            class="io-send"
            aria-label="Send"
            title="Send message"
            :disabled="busy || !configuration.canChat || !question.trim()"
          >
            <ArrowUp :size="19" />
          </button>
        </div>
      </form>
      <p class="io-footer">
        <ShieldCheck :size="12" aria-hidden="true" /><span
          >AI answers may be imperfect. Avoid sharing sensitive information. Answers use only the selected
          organization’s website.</span
        >
      </p>
    </section>
  </aside>
</template>
