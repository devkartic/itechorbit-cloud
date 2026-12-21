<script setup lang="ts">
import { assistantParagraphs, assistantReferences } from '@/lib/assistantReply';
import { Head, Link } from '@inertiajs/vue3';
import { MessageSquare } from 'lucide-vue-next';
defineProps<{
  organization: { id: string; name: string };
  chatbot: { id: string; name: string; website_origin: string };
  conversations: {
    id: string;
    question: string;
    created_at: string;
    response: {
      choices: { message: { content: string } }[];
      itechorbit: { evidence: boolean; sources: { title: string; url?: string }[] };
    };
  }[];
  pagination: { next: string | null; previous: string | null; total: number };
}>();
const cloudOrigin = window.location.origin;
</script>
<template>
  <Head title="Conversations" />
  <div class="page-heading">
    <div>
      <p class="eyebrow">{{ organization.name }} / {{ chatbot.name }}</p>
      <h1>Conversation history</h1>
      <p>{{ pagination.total }} completed responses in this workspace.</p>
    </div>
    <Link class="button button-outline" :href="`/organizations/${organization.id}`">Back to workspace</Link>
  </div>
  <section class="panel settings-panel">
    <div v-if="!conversations.length" class="empty-state">
      <MessageSquare :size="28" />
      <h2>Your first conversation starts here.</h2>
      <p>Responses will appear after you connect an API integration.</p>
    </div>
    <article v-for="conversation in conversations" :key="conversation.id" class="resource-row">
      <p class="eyebrow">{{ new Date(conversation.created_at).toLocaleString() }}</p>
      <h3>Customer question</h3>
      <pre class="knowledge-text">{{ conversation.question }}</pre>
      <h3>Assistant response</h3>
      <pre class="knowledge-text">{{
        assistantParagraphs(
          conversation.response.choices[0]?.message.content || '',
          conversation.response.itechorbit.evidence,
        ).join('\n\n')
      }}</pre>
      <p class="knowledge-status">
        {{
          conversation.response.itechorbit.evidence
            ? 'Grounded in saved knowledge'
            : 'Insufficient-evidence fallback'
        }}
      </p>
      <ol>
        <li
          v-for="(source, index) in assistantReferences(
            conversation.response.itechorbit.sources,
            chatbot.website_origin,
            cloudOrigin,
          )"
          :key="index"
        >
          <a v-if="source.url" :href="source.url" target="_blank" rel="noopener noreferrer">{{
            source.title
          }}</a
          ><span v-else>{{ source.title }}</span>
        </li>
      </ol>
    </article>
    <nav class="button-row" aria-label="Conversation pages">
      <Link v-if="pagination.previous" class="button button-outline" :href="pagination.previous"
        >Previous</Link
      ><Link v-if="pagination.next" class="button button-outline" :href="pagination.next">Next</Link>
    </nav>
  </section>
</template>
