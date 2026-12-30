<?php

namespace Tests\Unit;

use App\Enums\QuestionType;
use App\Services\Scoring\AnswerScorer;
use PHPUnit\Framework\TestCase;

/**
 * The app marks answers on the phone and the server marks them again; both must agree, or a student
 * sees "Correct!" that the server counts as wrong. The app's test suite reads the same file.
 */
class AnswerScorerParityTest extends TestCase
{
    public function test_the_server_marks_the_shared_cases_like_the_app(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 3).'/shared/scoring-cases.json');
        $this->assertIsString($raw);
        /** @var array{cases: list<array{why: string, type: string, key: array<string, mixed>, response: mixed, correct: bool}>} $doc */
        $doc = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(50, count($doc['cases']));

        $scorer = new AnswerScorer;
        $wrong = [];
        foreach ($doc['cases'] as $case) {
            if ($scorer->isCorrect(QuestionType::from($case['type']), $case['key'], $case['response']) !== $case['correct']) {
                $wrong[] = $case['why'];
            }
        }
        $this->assertSame([], $wrong);
    }
}
