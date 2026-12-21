<script setup lang="ts">
import PageNotice from '@/components/PageNotice.vue';
import SearchSelect from '@/components/SearchSelect.vue';
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { BookOpen, RefreshCw, Plus, Pencil, Eye } from 'lucide-vue-next';
import InputField from '@/components/InputField.vue';
import FormErrors from '@/components/FormErrors.vue';

interface Source {
  id: string;
  title: string;
  kind: 'text' | 'faq' | 'website' | 'pdf';
  body: string;
  enabled: boolean;
  active_revision_id: string | null;
  revision: { id: string; status: string; failure_code: string | null } | null;
}
const props = defineProps<{
  organization: { id: string; name: string };
  chatbot: { id: string; name: string };
  canManage: boolean;
  aiEnabled: boolean;
  sources: Source[];
  pagination: { next: string | null; previous: string | null; total: number };
  reference: { title: string; excerpts: string[] } | null;
}>();
const base = computed(() => `/organizations/${props.organization.id}/chatbots/${props.chatbot.id}/knowledge`);
const form = useForm({ title: '', kind: 'text', body: '', question: '', answer: '' });
const editing = ref<string | null>(null);
const pdfForm = useForm<{ title: string; pdf: File | null }>({ title: '', pdf: null });
function selectPdf(event: Event) {
  pdfForm.pdf = (event.target as HTMLInputElement).files?.[0] ?? null;
}
const busy = ref(false);
const errors = ref<Record<string, string>>({});
function save() {
  const options = {
    preserveScroll: true,
    onSuccess: () => {
      form.reset();
      editing.value = null;
    },
  };
  if (editing.value) form.patch(`${base.value}/${editing.value}`, options);
  else form.post(base.value, options);
}
function replace(source: Source) {
  editing.value = source.id;
  form.clearErrors();
  form.title = source.title;
  form.kind = 'text';
  form.body = source.body;
  form.question = '';
  form.answer = '';
  document.getElementById('knowledge-editor')?.scrollIntoView({ behavior: 'smooth' });
}
function action(source: Source, sync: boolean) {
  if (busy.value) return;
  busy.value = true;
  errors.value = {};
  const options = {
    preserveScroll: true,
    onError: (value: Record<string, string>) => {
      errors.value = value;
    },
    onFinish: () => {
      busy.value = false;
    },
  };
  if (sync) router.post(`${base.value}/${source.id}/sync`, {}, options);
  else router.patch(`${base.value}/${source.id}/enabled`, { enabled: !source.enabled }, options);
}
</script>

<template>
  <Head :title="`${chatbot.name} knowledge`" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization.name }} / {{ chatbot.name }}</p>
      <h1>Customer knowledge</h1>
      <p>
        Answers use only verified pages crawled from this AI Assistant’s registered website. Saved text, FAQs
        and PDFs remain available for reference but are excluded from answers.
      </p>
    </div>
    <Link class="button button-outline" :href="`/organizations/${organization.id}/chatbots/${chatbot.id}`"
      >Back to studio</Link
    >
  </div>
  <p v-if="!aiEnabled" class="knowledge-notice">
    You can save knowledge now. AI indexing is awaiting platform setup.
  </p>
  <section v-if="reference" id="indexed-reference" class="panel settings-panel knowledge-reference">
    <p class="eyebrow">INDEXED REFERENCE</p>
    <h2>{{ reference.title }}</h2>
    <p>This is the successfully indexed version. Saved replacements may contain newer text.</p>
    <pre v-for="(excerpt, index) in reference.excerpts" :key="index" class="knowledge-text">{{
      excerpt
    }}</pre>
  </section>
  <div class="organization-grid">
    <section class="panel">
      <div class="panel-heading">
        <div class="section-title">
          <span class="icon-tile"><BookOpen :size="20" /></span>
          <div>
            <h2>Your sources</h2>
            <p>{{ pagination.total }} saved entries · text and FAQs</p>
          </div>
        </div>
        <button
          class="button button-outline"
          :disabled="busy"
          @click="router.reload({ only: ['sources', 'pagination'] })"
        >
          <RefreshCw :size="14" />Refresh
        </button>
      </div>
      <div class="tenant-section-body">
        <FormErrors :errors="errors" />
        <div v-if="!sources.length" class="empty-state">
          <BookOpen :size="28" />
          <h2>Start with what you know.</h2>
          <p>Add a helpful answer or a short guide for your customers.</p>
        </div>
        <article
          v-for="source in sources"
          :id="`source-${source.id}`"
          :key="source.id"
          class="resource-row knowledge-source"
        >
          <div class="knowledge-source-heading">
            <h3>{{ source.title }}</h3>
            <span class="badge">{{ source.enabled ? source.kind : 'disabled' }}</span>
          </div>
          <p class="knowledge-status">
            {{ source.revision?.status || 'Not indexed'
            }}<span v-if="source.active_revision_id"> · successful index retained</span>
          </p>
          <PageNotice v-if="source.revision?.failure_code" class="field-error">
            The latest sync could not be activated. Check platform configuration and retry.
          </PageNotice>
          <details>
            <summary class="action-icon" :aria-label="`View ${source.title}`" title="View source">
              <Eye :size="18" aria-hidden="true" />
            </summary>
            <pre class="knowledge-text">{{ source.body }}</pre>
          </details>
          <div v-if="canManage" class="button-row">
            <button
              class="button button-primary"
              :disabled="busy || !aiEnabled || !source.enabled"
              @click="action(source, true)"
            >
              Index source
            </button>
            <button
              class="action-icon"
              :aria-label="`Edit ${source.title}`"
              title="Replace content"
              :disabled="busy"
              @click="replace(source)"
            >
              <Pencil :size="18" aria-hidden="true" />
            </button>
            <button class="button button-outline" :disabled="busy" @click="action(source, false)">
              {{ source.enabled ? 'Disable' : 'Enable' }}
            </button>
          </div>
        </article>
        <nav class="button-row" aria-label="Knowledge pages">
          <Link v-if="pagination.previous" class="button button-outline" :href="pagination.previous"
            >Previous</Link
          ><Link v-if="pagination.next" class="button button-outline" :href="pagination.next">Next</Link
          ><Link class="button button-outline" :href="base">All sources</Link>
        </nav>
      </div>
    </section>
    <section v-if="canManage" id="knowledge-editor" class="panel settings-panel">
      <span class="icon-tile"><Plus :size="21" /></span>
      <h2>{{ editing ? 'Replace source content' : 'Add knowledge' }}</h2>
      <p>
        Each text or FAQ uses one knowledge slot. Saving content does not start indexing. An existing index is
        kept until its replacement succeeds.
      </p>
      <form @submit.prevent="save">
        <InputField id="knowledge_title" v-model="form.title" label="Source title" />
        <div class="field">
          <label for="knowledge_kind">Content type</label
          ><SearchSelect id="knowledge_kind" v-model="form.kind">
            <option value="text">Text</option>
            <option value="faq">FAQ</option>
          </SearchSelect>
        </div>
        <div v-if="form.kind === 'text'" class="field">
          <label for="knowledge_body">Knowledge text</label
          ><textarea id="knowledge_body" v-model="form.body" rows="12" maxlength="8000" required />
        </div>
        <template v-else
          ><InputField id="knowledge_question" v-model="form.question" label="Question" />
          <div class="field">
            <label for="knowledge_answer">Answer</label
            ><textarea id="knowledge_answer" v-model="form.answer" rows="8" maxlength="7000" required /></div
        ></template>
        <FormErrors :errors="form.errors" />
        <div class="button-row">
          <button class="button button-primary" :disabled="form.processing">
            {{ editing ? 'Save replacement' : 'Save source' }}</button
          ><button
            v-if="editing"
            type="button"
            class="button button-outline"
            @click="
              editing = null;
              form.reset();
              form.clearErrors();
            "
          >
            Cancel
          </button>
        </div>
      </form>
      <hr />
      <h2>Upload a PDF</h2>
      <p>
        Text PDFs up to 2 MiB, 10 pages and 8,000 extracted characters. Scanned images and encrypted or
        active-content PDFs are not supported.
      </p>
      <form
        @submit.prevent="
          pdfForm.post(`${base}/pdf`, { forceFormData: true, onSuccess: () => pdfForm.reset() })
        "
      >
        <InputField id="pdf_title" v-model="pdfForm.title" label="PDF source title" />
        <div class="field">
          <label for="knowledge_pdf">PDF document</label
          ><input id="knowledge_pdf" type="file" accept="application/pdf" required @change="selectPdf" />
        </div>
        <FormErrors :errors="pdfForm.errors" /><button
          class="button button-primary"
          :disabled="pdfForm.processing"
        >
          Extract and save text
        </button>
      </form>
    </section>
  </div>
</template>
