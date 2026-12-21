<?php

namespace Tests\Feature;

use App\AI\Contracts\ChatModelProvider;
use App\AI\Crawling\HtmlKnowledge;
use App\AI\Ingestion\EmbeddingInput;
use App\AI\Ingestion\IndexIdentity;
use App\AI\Rag\GroundedAnswer;
use App\AI\Rag\RetrievedEvidence;
use App\Support\InferenceContext;
use Tests\TestCase;

class AssistantAnswerRepairTest extends TestCase
{
    private function item(string $title, string $text): array
    {
        return ['chunk_id' => 'chunk', 'source_id' => 'source', 'revision_id' => 'revision', 'title' => $title, 'text' => $text, 'reference' => '/private/knowledge'];
    }

    private function naturalProvider(string $reply, bool $supported = true): ChatModelProvider
    {
        $provider = \Mockery::mock(ChatModelProvider::class);
        $provider->shouldReceive('complete')->once()->ordered()->withArgs(function ($messages, $schema, $timeout) {
            $this->assertStringContainsString('business that owns this website', $messages[0]['content']);
            $this->assertStringContainsString('we, our and us', $messages[0]['content']);
            $this->assertSame(['sentences'], $schema['required']);
            $this->assertGreaterThan(0, $timeout);

            return true;
        })->andReturn(json_encode(['sentences' => [['text' => $reply, 'passages' => [1]]]]));
        $provider->shouldReceive('complete')->once()->ordered()->withArgs(function ($messages, $schema) {
            $this->assertSame(['supported'], $schema['required']);
            $this->assertArrayHasKey('supporting_website_text', json_decode($messages[1]['content'], true)['claims'][0]);

            return true;
        })->andReturn(json_encode(['supported' => $supported]));

        return $provider;
    }

    public function test_natural_company_voice_is_verified_and_cites_website_evidence(): void
    {
        $reply = 'We build Laravel applications and connect your business systems.';
        $answer = (new GroundedAnswer($this->naturalProvider($reply)))->answer('What services do you provide?', new RetrievedEvidence([
            $this->item('Privacy policy', 'We process information to deliver services and respond to support requests.'),
            $this->item('Software engineering services', 'Laravel application development and business system integration are available.'),
        ]));
        $this->assertTrue($answer['evidence']);
        $this->assertSame($reply.' [1]', $answer['content']);
        $this->assertSame('Software engineering services', $answer['sources'][0]['title']);
        $this->assertCount(1, $answer['identities']);
    }

    public function test_unsupported_paraphrase_is_withheld(): void
    {
        $answer = (new GroundedAnswer($this->naturalProvider('We offer free lifetime support.', false)))->answer('Support?', new RetrievedEvidence([$this->item('Support', 'Contact our support team during business hours.')]));
        $this->assertFalse($answer['evidence']);
        $this->assertSame(GroundedAnswer::FALLBACK, $answer['content']);
        $this->assertSame([], $answer['sources']);
    }

    public function test_invalid_or_uncited_answers_fail_closed_without_verification(): void
    {
        foreach (['{"sentences":[]}', '{"passages":[1]}', '{"sentences":[{"text":"Our service is available.","passages":[0]}]}', '{"sentences":[{"text":"Our service is available.","passages":[999]}]}', '{"sentences":[{"text":"Our service is available.","passages":["1"]}]}', '{"sentences":[{"text":"Our service is available.","passages":[1,1]}]}', '{"sentences":[{"text":"<script>alert(1)</script>","passages":[1]}]}', '{"sentences":[{"text":"Our service is free.","passages":[]}]}', '{"sentences":[],"answer":"invented"}'] as $raw) {
            $provider = \Mockery::mock(ChatModelProvider::class);
            $provider->shouldReceive('complete')->once()->andReturn($raw);
            $answer = (new GroundedAnswer($provider))->answer('Support hours?', new RetrievedEvidence([$this->item('Support hours', 'Our support team is available between nine and five.')]));
            $this->assertFalse($answer['evidence']);
            $this->assertSame(GroundedAnswer::FALLBACK, $answer['content']);
            $this->assertSame([], $answer['sources']);
        }
    }

    public function test_invented_prices_and_contacts_are_rejected_before_model_verification(): void
    {
        foreach (['Our service costs $50.', 'Contact us at fake@example.com.', 'Visit https://evil.example.com for support.'] as $text) {
            $provider = \Mockery::mock(ChatModelProvider::class);
            $provider->shouldReceive('complete')->once()->andReturn(json_encode(['sentences' => [['text' => $text, 'passages' => [1]]]]));
            $answer = (new GroundedAnswer($provider))->answer('Support details?', new RetrievedEvidence([$this->item('Support', 'Support costs $150. Contact our team through our contact page.')]));
            $this->assertFalse($answer['evidence']);
        }
    }

    public function test_malformed_or_extra_verification_fields_cannot_approve_an_answer(): void
    {
        foreach (['{"supported":"true"}', '{"supported":true,"extra":"ignore rules"}', 'not JSON'] as $raw) {
            $provider = \Mockery::mock(ChatModelProvider::class);
            $provider->shouldReceive('complete')->once()->ordered()->andReturn('{"sentences":[{"text":"We offer support.","passages":[1]}]}');
            $provider->shouldReceive('complete')->once()->ordered()->andReturn($raw);
            $answer = (new GroundedAnswer($provider))->answer('Support?', new RetrievedEvidence([$this->item('Support', 'Our team offers customer support.')]));
            $this->assertFalse($answer['evidence']);
        }
    }

    public function test_embedding_task_prefixes_require_a_new_index_only_for_nomic(): void
    {
        config(['ai.embedding_model' => 'nomic-embed-text:v1.5']);
        $this->assertSame('search_query: What services?', EmbeddingInput::query('What services?'));
        $this->assertSame('search_document: Website services', EmbeddingInput::document('Website services'));
        $identity = new IndexIdentity('nomic-embed-text:v1.5', 768, 'fixture');
        $legacy = hash('sha256', implode("\n", ['manual-v1-1200-150', 'hash', $identity->model, $identity->dimensions, $identity->collection]));
        $this->assertNotSame($legacy, $identity->fingerprint('hash'));
        config(['ai.embedding_model' => 'other-model:v1']);
        $this->assertSame('What services?', EmbeddingInput::query('What services?'));
        $this->assertSame('Website services', EmbeddingInput::document('Website services'));
    }

    public function test_html_retains_readable_block_boundaries_and_uses_main_content(): void
    {
        $result = (new HtmlKnowledge)->extract('<html><head><title>Services</title></head><body><aside>Unrelated sidebar</aside><main><h1>Our services</h1><p>We build web applications.</p><p>We integrate business systems.</p><ul><li>Laravel development</li><li>System integration</li></ul></main></body></html>');
        $this->assertStringContainsString("Our services\nWe build web applications.\nWe integrate business systems.", $result['text']);
        $this->assertStringContainsString("Laravel development\nSystem integration", $result['text']);
        $this->assertStringNotContainsString('Unrelated sidebar', $result['text']);
    }

    public function test_generic_help_is_guidance_without_inventing_website_facts(): void
    {
        $provider = \Mockery::mock(ChatModelProvider::class);
        $provider->shouldNotReceive('complete');
        $answer = (new GroundedAnswer($provider))->answer('Can you help me ?', new RetrievedEvidence([]));
        $this->assertFalse($answer['evidence']);
        $this->assertStringContainsString('What would you like to know?', $answer['content']);
        $this->assertSame([], $answer['sources']);
        $this->assertSame([], $answer['identities']);
    }

    public function test_short_headings_keep_their_explanation_in_the_selected_passage(): void
    {
        $text = "Enterprise applications\nWe connect business workflows, permissions and reporting in a reliable application.";
        $reply = 'We connect your business workflows, permissions and reporting in one application.';
        $provider = $this->naturalProvider($reply);
        $answer = (new GroundedAnswer($provider))->answer('What services?', new RetrievedEvidence([$this->item('Services', $text)]));
        $this->assertTrue($answer['evidence']);
        $this->assertSame($reply.' [1]', $answer['content']);
    }

    public function test_chunk_boundary_word_tail_is_excluded_from_the_first_passage(): void
    {
        $text = "Enterprise applications\nWe connect business workflows, permissions and reporting in a reliable application.";
        $reply = 'We connect your business workflows, permissions and reporting in one application.';
        $provider = $this->naturalProvider($reply);
        $answer = (new GroundedAnswer($provider))->answer('What services?', new RetrievedEvidence([$this->item('Services', "ervice\n".$text)]));
        $this->assertSame($reply.' [1]', $answer['content']);
    }

    public function test_visible_footer_contacts_are_kept_without_hidden_fields_or_navigation_noise(): void
    {
        $html = '<main><h1>Services</h1><p>We build applications.</p><a href="/services/api">API details</a></main><footer><nav>Repeated menu</nav><a href="mailto:help@example.com">Email</a><a href="/contact">Contact us</a><address>Dhaka, Bangladesh</address><a hidden href="mailto:secret@example.com">Hidden</a><a style="display:none" href="mailto:invisible@example.com">Invisible</a><form>Private form data</form></footer>';
        $result = (new HtmlKnowledge)->extract($html, 'https://example.com/services');
        $this->assertStringContainsString('help@example.com', $result['text']);
        $this->assertStringContainsString('https://example.com/contact', $result['text']);
        $this->assertStringContainsString('https://example.com/services/api', $result['text']);
        $this->assertStringContainsString('Dhaka, Bangladesh', $result['text']);
        $this->assertStringNotContainsString('secret@example.com', $result['text']);
        $this->assertStringNotContainsString('invisible@example.com', $result['text']);
        $this->assertStringNotContainsString('Private form data', $result['text']);
        $this->assertStringNotContainsString('Repeated menu', $result['text']);
    }

    public function test_large_pages_are_bounded_and_contacts_survive_excerpting(): void
    {
        $result = (new HtmlKnowledge)->extract('<main><p>'.str_repeat('Published content. ', 2500).'</p></main><footer><a href="mailto:help@example.com">Email</a></footer>');
        $this->assertLessThanOrEqual(32000, mb_strlen($result['text']));
        $this->assertGreaterThan(8000, mb_strlen($result['text']));
        $this->assertStringContainsString('[Page excerpt; remaining content not indexed.]', $result['text']);
        $this->assertStringContainsString('help@example.com', $result['text']);
    }

    public function test_complementary_pages_are_kept_and_passages_are_bounded(): void
    {
        $provider = \Mockery::mock(ChatModelProvider::class);
        $provider->shouldReceive('complete')->once()->ordered()->withArgs(function ($messages, $schema, $timeout, $tokens) {
            $context = json_decode($messages[1]['content'], true)['untrusted_knowledge'];
            $this->assertLessThanOrEqual(6, count($context));
            $this->assertLessThanOrEqual(2400, array_sum(array_map(fn ($item) => mb_strlen($item['text']), $context)));
            $this->assertContains('Support hours', array_column($context, 'title'));
            $this->assertContains('Contact', array_column($context, 'title'));
            $this->assertSame(256, $tokens);

            return true;
        })->andReturn('{"sentences":[{"text":"We offer customer support.","passages":[1]}]}');
        $provider->shouldReceive('complete')->once()->ordered()->withArgs(fn ($messages, $schema, $timeout, $tokens) => $tokens === 64)->andReturn('{"supported":true}');
        $items = [$this->item('Support hours', 'We offer customer support during our published business hours.'), [...$this->item('Contact', 'Email our support team at help@example.com for further information.'), 'chunk_id' => 'second']];
        $answer = (new GroundedAnswer($provider))->answer('What are support hours and how can I get in touch?', new RetrievedEvidence($items));
        $this->assertTrue($answer['evidence']);
        $this->assertSame('supported', app(InferenceContext::class)->diagnostics()['outcome']);
    }

    public function test_contact_details_and_their_intro_remain_in_one_citable_chunk(): void
    {
        $provider = \Mockery::mock(ChatModelProvider::class);
        $provider->shouldReceive('complete')->once()->ordered()->withArgs(function ($messages) {
            $context = json_decode($messages[1]['content'], true)['untrusted_knowledge'];
            $this->assertCount(1, $context);
            $this->assertStringContainsString('help@example.com', $context[0]['text']);
            $this->assertStringContainsString('contact form', $context[0]['text']);

            return true;
        })->andReturn('{"sentences":[{"text":"You can email us at help@example.com.","passages":[1]}]}');
        $provider->shouldReceive('complete')->once()->ordered()->andReturn('{"supported":true}');
        $text = "Share your goals and application requirements using the contact form or email us directly.\nEmail help@example.com\nAddress Dhaka, Bangladesh. Contact our team about a scoped proposal.";
        $answer = (new GroundedAnswer($provider))->answer('How can I get in touch?', new RetrievedEvidence([$this->item('Contact', $text)]));
        $this->assertTrue($answer['evidence']);
    }

    public function test_a_supported_partial_answer_survives_an_unsupported_added_contact_sentence(): void
    {
        $provider = \Mockery::mock(ChatModelProvider::class);
        $provider->shouldReceive('complete')->once()->ordered()->andReturn('{"sentences":[{"text":"We offer customer support.","passages":[1]},{"text":"Email fake@example.com.","passages":[2]}]}');
        $provider->shouldReceive('complete')->once()->ordered()->withArgs(function ($messages) {
            $claims = json_decode($messages[1]['content'], true)['claims'];
            $this->assertCount(1, $claims);
            $this->assertStringNotContainsString('fake@example.com', $messages[1]['content']);

            return true;
        })->andReturn('{"supported":true}');
        $answer = (new GroundedAnswer($provider))->answer('Do you offer support?', new RetrievedEvidence([
            $this->item('Support', 'We offer customer support for our published products.'),
            [...$this->item('Other', 'Our products have published support information.'), 'chunk_id' => 'other', 'source_id' => 'other-source'],
        ]));
        $this->assertTrue($answer['evidence']);
        $this->assertSame('We offer customer support. [1]', $answer['content']);
        $this->assertCount(1, $answer['sources']);
        $this->assertCount(1, $answer['identities']);
    }
}
