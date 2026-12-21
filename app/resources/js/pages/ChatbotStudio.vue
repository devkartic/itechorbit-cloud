<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import { computed, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import { Bot, BookOpen, Check, Copy, RefreshCw, Settings2, ShieldCheck } from 'lucide-vue-next';
import AssistantChatWindow from '@/components/AssistantChatWindow.vue';
import FormErrors from '@/components/FormErrors.vue';
import WebsiteCoverageNotice from '@/components/WebsiteCoverageNotice.vue';
import type { WebsiteSyncProgress } from '@/types';
import { privateJson, PrivateRequestError } from '@/lib/privateJson';
import { requestId } from '@/lib/requestId';

const props = defineProps<{
  organization: { id: string; name: string };
  chatbot: {
    id: string;
    name: string;
    public_id: string;
    welcome_message: string;
    brand_color: string;
    status: string;
    support_url: string | null;
  };
  website: { id: string; name: string; origin: string };
  readiness: {
    ai_configured: boolean;
    subscription_active: boolean;
    serving_notice?: string | null;
    widget_included: boolean;
    website_verified: boolean;
    knowledge: { total: number; ready: number } | null;
    can_publish: boolean;
  };
  permissions: Record<string, boolean>;
  canPreview: boolean;
  crawlingEnabled: boolean;
  syncProgress: WebsiteSyncProgress | null;
  embedCode: string;
}>();
const base = computed(() => `/organizations/${props.organization.id}`);
const botBase = computed(() => `${base.value}/chatbots/${props.chatbot.id}`);
const polling = usePoll(5000, { only: ['syncProgress', 'readiness'] }, { autoStart: false });
function updatePolling() {
  props.syncProgress?.poll ? polling.start() : polling.stop();
}
onMounted(updatePolling);
watch(() => props.syncProgress?.poll, updatePolling);
const syncLabel = computed(
  () =>
    ({
      not_started: 'Not started',
      queued: 'Queued',
      crawling: 'Crawling website',
      indexing: 'Indexing content',
      completed: 'Synchronization complete',
      limited: 'Page limit reached',
      failed: 'Crawl interrupted',
      index_failed: 'Indexing needs attention',
      needs_indexing: 'Content needs indexing',
      empty: 'No searchable pages found',
      unavailable: 'Indexing unavailable',
    })[props.syncProgress?.state || 'not_started'],
);
const syncMessage = computed(
  () =>
    ({
      not_started: 'Choose Synchronize website to collect and index its public pages.',
      queued: 'Waiting for a worker to begin or continue this synchronization.',
      crawling: 'Discovering and checking website pages. The estimate can change as new links are found.',
      indexing: 'Crawling has finished. Saved pages are being prepared for your assistant.',
      completed: 'All eligible saved pages are indexed and ready for your assistant.',
      limited:
        'Website coverage is incomplete. Review the warning below and contact your Cloud administrator about a subscription upgrade.',
      failed:
        'The crawl stopped before completion. Check website verification and access, then retry synchronization.',
      index_failed:
        'Some saved pages could not be indexed. Review the failed pages, then choose Synchronize website to retry.',
      needs_indexing:
        'Saved content or the knowledge pipeline has changed. Choose Synchronize website to rebuild public page knowledge.',
      empty:
        'No eligible content was saved. Check the website’s public pages and crawl rules before retrying.',
      unavailable: 'Indexing is awaiting platform configuration. Saved content is retained.',
    })[props.syncProgress?.state || 'not_started'],
);
const crawl = useForm({});
const publish = useForm({
  published: props.chatbot.status === 'published',
  support_url: props.chatbot.support_url || '',
});
const steps = computed(() => [
  {
    title: 'Activate your plan',
    done: props.readiness.subscription_active,
    detail: 'An active subscription provides your AI Assistant allowance.',
    href: props.permissions['subscriptions.view'] ? `${base.value}/manage/subscriptions` : null,
  },
  {
    title: 'Verify your website',
    done: props.readiness.website_verified,
    detail: `Confirm ownership of ${props.website.origin} before publishing.`,
    href: props.permissions['websites.view'] ? `${base.value}/manage/websites/${props.website.id}` : null,
  },
  {
    title: 'Index your website pages',
    done: (props.readiness.knowledge?.ready || 0) > 0,
    detail: props.readiness.knowledge
      ? `${props.readiness.knowledge.ready} ready website pages · ${props.readiness.knowledge.total} saved sources`
      : 'Knowledge status is available to members with knowledge access.',
    href: props.permissions['knowledge.view'] ? `${botBase.value}/knowledge` : null,
  },
  {
    title: 'Publish and install',
    done: props.chatbot.status === 'published',
    detail: props.readiness.widget_included
      ? 'Install the widget on your verified website.'
      : 'Your plan must include the website widget.',
    href: null,
  },
]);
type Message = {
  role: 'user' | 'assistant';
  text: string;
  evidence?: boolean;
  sources?: { title: string; url?: string }[];
};
const messages = ref<Message[]>([]);
const question = ref('');
const sending = ref(false);
const error = ref('');
const pendingRequest = ref<{ message: string; id: string } | null>(null);
const copied = ref(false);
const copyError = ref('');
const canTest = computed(
  () =>
    props.canPreview &&
    props.readiness.ai_configured &&
    props.readiness.subscription_active &&
    (props.readiness.knowledge?.ready || 0) > 0,
);
function clearChat() {
  if (sending.value) return;
  messages.value = [];
  pendingRequest.value = null;
  question.value = '';
  error.value = '';
}
async function ask() {
  const text = question.value.trim();
  if (!text || sending.value || !canTest.value) return;
  sending.value = true;
  error.value = '';
  if (pendingRequest.value?.message !== text) {
    pendingRequest.value = { message: text, id: requestId() };
    messages.value.push({ role: 'user', text });
  }
  question.value = '';
  try {
    const result = await privateJson(
      `${botBase.value}/preview`,
      {
        message: text,
        request_id: pendingRequest.value.id,
      },
      'POST',
      AbortSignal.timeout(170000),
    );
    pendingRequest.value = null;
    messages.value.push({
      role: 'assistant',
      text: result.message,
      evidence: result.evidence,
      sources: result.sources,
    });
  } catch (e) {
    if (e instanceof PrivateRequestError && e.code !== 'request_in_progress_or_failed') {
      pendingRequest.value = null;
    }
    error.value = e instanceof Error ? e.message : 'The answer could not be generated. Please try again.';
    question.value = text;
  } finally {
    sending.value = false;
  }
}
async function copyEmbed() {
  copied.value = false;
  copyError.value = '';
  try {
    await navigator.clipboard.writeText(props.embedCode);
    copied.value = true;
  } catch {
    copyError.value = 'Select the installation code and copy it manually.';
  }
}
function setPublished(value: boolean) {
  publish.published = value;
  publish.patch(`${botBase.value}/publishing`, { preserveScroll: true });
}
</script>

<template>
  <Head :title="`${chatbot.name} · AI Assistant`" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization.name }} / iTechOrbit AI Assistant</p>
      <h1>{{ chatbot.name }}</h1>
      <p>Build your knowledge, test answers and bring your assistant to your website.</p>
    </div>
    <div class="button-row">
      <Link
        v-if="permissions['websites.update']"
        class="button button-outline"
        :href="`${base}/websites/${website.id}/settings`"
        >Website &amp; crawl rules</Link
      >
      <span class="badge">{{ chatbot.status === 'published' ? 'Published' : 'Draft' }}</span>
      <Link v-if="permissions['chatbots.update']" class="button button-outline" :href="`${botBase}/settings`"
        ><Settings2 :size="16" />Settings</Link
      >
      <Link class="button button-outline" :href="`${base}/manage/chatbots`">All AI Assistants</Link>
    </div>
  </div>
  <PageNotice v-if="!readiness.ai_configured" class="notice notice--warning" role="status">
    AI is awaiting platform configuration. You can prepare your knowledge and appearance now.
  </PageNotice>
  <PageNotice
    v-if="!readiness.subscription_active"
    class="notice notice--warning service-notice"
    role="alert"
  >
    <strong>Your AI chatbot service is unavailable.</strong>
    <p>{{ readiness.serving_notice || 'An active AI Assistant subscription is required.' }}</p>
    <Link v-if="permissions['subscriptions.view']" :href="`${base}/billing?product_website=${website.id}`"
      >Review your subscription and billing</Link
    >
    <span v-else>Contact your organization owner to restore access.</span>
  </PageNotice>
  <WebsiteCoverageNotice
    :progress="syncProgress"
    :billing-url="permissions['subscriptions.view'] ? `${base}/billing?product_website=${website.id}` : null"
  />
  <section class="panel chatbot-setup" aria-label="AI Assistant setup">
    <div class="panel-heading">
      <div class="section-title">
        <span class="icon-tile"><Bot :size="22" /></span>
        <div>
          <h2>Get your assistant ready</h2>
          <p>{{ website.origin }}</p>
        </div>
      </div>
      <button
        class="button button-outline"
        @click="router.reload({ only: ['readiness', 'syncProgress', 'chatbot', 'organizationAssistant'] })"
      >
        <RefreshCw :size="14" />Refresh status
      </button>
    </div>
    <ol class="chatbot-steps">
      <li v-for="(step, index) in steps" :key="step.title">
        <span class="chatbot-step-number" :class="{ 'is-complete': step.done }"
          ><Check v-if="step.done" :size="18" /><template v-else>{{ index + 1 }}</template></span
        >
        <div>
          <Link v-if="step.href" :href="step.href">{{ step.title }}</Link
          ><strong v-else>{{ step.title }}</strong>
          <p>{{ step.detail }}</p>
        </div>
      </li>
    </ol>
    <div
      v-if="
        syncProgress?.coverage &&
        (syncProgress.coverage.skipped || syncProgress.coverage.failed || syncProgress.coverage.truncated)
      "
      class="notice notice--warning"
      role="status"
    >
      <strong>Review website coverage</strong>
      <p>
        {{ syncProgress.coverage.skipped }} pages skipped by crawl or content rules ·
        {{ syncProgress.coverage.failed }} page requests failed · {{ syncProgress.coverage.truncated }} pages
        contain excerpts.
      </p>
      <p>
        Your assistant answers from ready content. Review crawl rules and failed pages, then synchronize
        again. A completed index does not guarantee that every website page or every passage is covered.
      </p>
    </div>
    <div v-if="syncProgress" class="website-sync-progress" aria-labelledby="sync-progress-title">
      <div class="sync-progress-heading">
        <div>
          <h3 id="sync-progress-title">Website synchronization</h3>
          <p>Current crawl and saved-content indexing</p>
        </div>
        <strong class="sync-progress-percent">{{
          syncProgress.state === 'limited'
            ? 'Incomplete'
            : syncProgress.percent === null
              ? 'Discovering…'
              : `${syncProgress.percent}%`
        }}</strong>
      </div>
      <progress
        v-if="syncProgress.state !== 'limited'"
        class="sync-progress-bar"
        max="100"
        :value="syncProgress.percent ?? undefined"
        aria-label="Website synchronization progress"
        :aria-valuetext="`${syncLabel}${syncProgress.percent === null ? '' : `, ${syncProgress.percent}%`}`"
      />
      <p class="sync-progress-state" role="status" aria-live="polite">
        <span class="badge">{{ syncLabel }}</span
        ><span v-if="syncProgress.poll" class="sync-updating"
          ><RefreshCw :size="13" />Updates automatically</span
        >
      </p>
      <p class="sync-progress-description">{{ syncMessage }}</p>
      <div class="sync-progress-stages">
        <div>
          <div class="sync-stage-heading">
            <strong>Crawling</strong
            ><span>{{
              syncProgress.crawl_percent === null
                ? 'Waiting for discovery'
                : `${syncProgress.crawl_percent}% of discovered URLs`
            }}</span>
          </div>
          <progress max="100" :value="syncProgress.crawl_percent ?? undefined" aria-label="Crawl progress" />
          <p>
            {{ syncProgress.checked }} of {{ syncProgress.discovered }} discovered URLs checked ·
            {{ syncProgress.saved }} pages saved<span v-if="syncProgress.limit !== null">
              · current crawl limit: {{ syncProgress.limit }} URL checks per run</span
            >
          </p>
        </div>
        <div>
          <div class="sync-stage-heading">
            <strong>Indexing</strong><span>{{ syncProgress.index.percent }}%</span>
          </div>
          <progress max="100" :value="syncProgress.index.percent" aria-label="Indexing progress" />
          <p>
            {{ syncProgress.index.ready }} of {{ syncProgress.index.total }} saved pages ready<span
              v-if="syncProgress.index.pending"
            >
              · {{ syncProgress.index.pending }} processing</span
            ><span v-if="syncProgress.index.failed"> · {{ syncProgress.index.failed }} failed</span>
          </p>
        </div>
      </div>
      <p
        v-if="syncProgress.state !== 'completed' && syncProgress.state !== 'not_started'"
        class="sync-estimate-note"
      >
        The percentage estimates this run and indexing of its saved website content. Website size is unknown
        until discovery finishes.
      </p>
    </div>
  </section>
  <div class="chatbot-studio-grid">
    <section class="panel chatbot-preview" aria-labelledby="preview-title">
      <div class="panel-heading">
        <div>
          <h2 id="preview-title">Test your assistant</h2>
          <p>Preview the chat window your website visitors will use.</p>
        </div>
        <button class="button button-outline" :disabled="sending || !messages.length" @click="clearChat">
          Clear chat
        </button>
      </div>
      <AssistantChatWindow
        v-model="question"
        :website-name="website.name"
        :welcome="chatbot.welcome_message"
        :messages="messages"
        :busy="sending"
        :enabled="canTest"
        :error="error"
        :brand-color="chatbot.brand_color"
        :website-origin="website.origin"
        :support-url="chatbot.support_url"
        :notice="
          !canPreview
            ? 'Your role needs AI Assistant and knowledge access to test privately.'
            : 'Activate your plan, verify the website and index its pages to start testing.'
        "
        @send="ask"
        @clear="clearChat"
      />
      <p class="studio-preview-note">
        Private preview · supported answers use your response allowance. Clear chat resets this preview
        conversation.
      </p>
    </section>
    <div class="chatbot-sidebar">
      <section class="panel settings-panel">
        <span class="icon-tile"><BookOpen :size="21" /></span>
        <h2>Teach your assistant</h2>
        <p>
          Verify your website and synchronize its pages. Answers use only this AI Assistant’s verified
          website; other organizations and manual uploads are excluded.
        </p>
        <div class="button-row">
          <button
            v-if="permissions['knowledge.sync']"
            type="button"
            class="button button-primary"
            :disabled="
              crawl.processing ||
              !crawlingEnabled ||
              !readiness.website_verified ||
              !readiness.subscription_active
            "
            @click="crawl.post(`${botBase}/crawl`, { preserveScroll: true })"
          >
            {{ crawl.processing ? 'Queuing…' : 'Synchronize website' }}
          </button>
          <Link
            v-if="permissions['knowledge.view']"
            class="button button-outline"
            :href="`${botBase}/knowledge`"
            >Review collected pages</Link
          ><Link
            v-if="permissions['conversations.view']"
            class="button button-outline"
            :href="`${base}/manage/conversations?chatbot_id=${chatbot.id}`"
            >Conversation history</Link
          >
        </div>
        <FormErrors :errors="crawl.errors" />
        <PageNotice v-if="!crawlingEnabled" class="notice">
          Website synchronization is awaiting platform network configuration.
        </PageNotice>
      </section>
      <section class="panel settings-panel" aria-labelledby="publish-title">
        <span class="icon-tile"><ShieldCheck :size="21" /></span>
        <h2 id="publish-title">Publish on your website</h2>
        <p>
          The widget is available only on {{ website.origin }} with current ownership verification and an
          active plan.
        </p>
        <form v-if="permissions['chatbots.publish']" @submit.prevent="setPublished(true)">
          <div class="field">
            <label for="support-url">Support page (optional)</label
            ><input
              id="support-url"
              v-model="publish.support_url"
              type="url"
              maxlength="255"
              :placeholder="`${website.origin}/support`"
              :disabled="publish.processing"
            />
            <p>Use an HTTPS page on your verified website.</p>
          </div>
          <FormErrors :errors="publish.errors" />
          <div class="button-row">
            <button class="button button-primary" :disabled="publish.processing || !readiness.can_publish">
              {{ chatbot.status === 'published' ? 'Update publication' : 'Publish AI Assistant' }}</button
            ><button
              v-if="chatbot.status === 'published'"
              type="button"
              class="button button-outline"
              :disabled="publish.processing"
              @click="setPublished(false)"
            >
              Unpublish
            </button>
          </div>
        </form>
        <PageNotice v-else class="notice">
          Your role can view publication status. Publishing requires additional access.
        </PageNotice>
        <div class="field">
          <div class="embed-code-heading">
            <label for="chatbot-embed">Installation code</label
            ><button type="button" class="button button-outline" @click="copyEmbed">
              <Copy :size="14" />{{ copied ? 'Copied' : 'Copy code' }}
            </button>
          </div>
          <textarea id="chatbot-embed" :value="embedCode" rows="4" readonly spellcheck="false" />
          <p>
            Add this before the closing body tag on your verified website. The public AI Assistant ID is safe
            to share.
          </p>
        </div>
        <PageNotice v-if="copyError" class="notice notice--warning" role="status">{{ copyError }}</PageNotice>
        <p v-if="chatbot.status !== 'published'" class="muted">
          The installation becomes active after publishing.
        </p>
      </section>
    </div>
  </div>
</template>
