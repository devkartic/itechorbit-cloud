<?php

namespace Tests\Unit;

use App\AI\Rag\EvidenceRanking;
use PHPUnit\Framework\TestCase;

class EvidenceRankingTest extends TestCase
{
    public function test_email_question_is_not_redirected_by_the_common_word_use(): void
    {
        $ranking = new EvidenceRanking;
        $question = 'What email can I use to contact your team?';
        $this->assertNotContains('use', $ranking->terms($question));
        $this->assertNotContains('team', $ranking->terms($question));
        $this->assertGreaterThan(
            $ranking->score($question, 'How to use updateOrInsert in Laravel', 'Example email record and database update.'),
            $ranking->score($question, 'Let’s build what comes next', 'Contact our team by email at help@example.com.')
        );
    }

    public function test_office_does_not_match_officer_and_public_address_is_relevant(): void
    {
        $ranking = new EvidenceRanking;
        $question = 'Where is your office located?';
        $this->assertSame(0, $ranking->score($question, 'Technical Officer', 'A professional portfolio for an officer.'));
        $this->assertGreaterThan(0, $ranking->score($question, 'Contact', 'Address: Dhaka, Bangladesh.'));
    }

    public function test_plural_topics_and_unicode_tokens_are_preserved_with_a_bounded_query(): void
    {
        $ranking = new EvidenceRanking;
        $this->assertGreaterThan(0, $ranking->score('Services?', 'Service overview', 'Published business services.'));
        $this->assertContains('বাংলা', $ranking->terms('বাংলা সেবা'));
        $this->assertLessThanOrEqual(12, count($ranking->terms(implode(' ', range(100, 140)))));
    }

    public function test_exact_plural_services_overview_outranks_a_narrow_singular_service(): void
    {
        $ranking = new EvidenceRanking;
        $this->assertGreaterThan(
            $ranking->score('What services do you provide?', 'Professional portfolio service', 'Create your portfolio.'),
            $ranking->score('What services do you provide?', 'Software engineering services', 'Explore our published offerings.')
        );
    }
}
