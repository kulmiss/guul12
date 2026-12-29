<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NicknameFilter;
use App\Services\StudentIdGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentIdAndNicknameTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_ids_have_the_right_shape(): void
    {
        $generator = new StudentIdGenerator;

        for ($i = 0; $i < 500; $i++) {
            $id = $generator->candidate();
            $this->assertMatchesRegularExpression(StudentIdGenerator::PATTERN, $id);
            $this->assertDoesNotMatchRegularExpression('/[01OIL]/', substr($id, 3));
        }
    }

    public function test_generator_skips_ids_already_taken(): void
    {
        $generator = new class extends StudentIdGenerator
        {
            /** @var list<string> */
            public array $queue = ['ST-AAAAA', 'ST-AAAAA', 'ST-BBBBB'];

            public function candidate(): string
            {
                return (string) array_shift($this->queue);
            }
        };

        User::factory()->create(['student_id' => 'ST-AAAAA']);

        $this->assertSame('ST-BBBBB', $generator->generate());
    }

    public function test_generator_gives_up_after_many_collisions(): void
    {
        $generator = new class extends StudentIdGenerator
        {
            public function candidate(): string
            {
                return 'ST-AAAAA';
            }
        };
        User::factory()->create(['student_id' => 'ST-AAAAA']);

        $this->expectException(\RuntimeException::class);
        $generator->generate();
    }

    public function test_helpers_can_type_student_ids_loosely(): void
    {
        $this->assertSame('ST-7K3Q9', StudentIdGenerator::normalise('st 7k3q9'));
        $this->assertSame('ST-7K3Q9', StudentIdGenerator::normalise('7k3q9'));
        $this->assertSame('ST-7K3Q9', StudentIdGenerator::normalise('ST-7K3Q9 '));
        $this->assertTrue(StudentIdGenerator::isValid('ST-7K3Q9'));
        $this->assertFalse(StudentIdGenerator::isValid('ST-7K3Q0'));
        $this->assertFalse(StudentIdGenerator::isValid('ST-7K3Q'));
    }

    public function test_nickname_filter(): void
    {
        $filter = new NicknameFilter;

        $this->assertTrue($filter->isAllowed('Hodan'));
        $this->assertTrue($filter->isAllowed('Abdi 2027'));
        $this->assertFalse($filter->isAllowed('sh1t head'));
        $this->assertFalse($filter->isAllowed('B.I.T.C.H'));
        $this->assertFalse($filter->isAllowed('Admin'));
        $this->assertFalse($filter->isAllowed('KULMISS official'));
    }

    /**
     * Bug hunt 4: a blocked word inside a real name blocked the name: Nazir, Nazira and Nazim
     * ("nazi"), the Ethiopian name Shitaye ("shit"), and words like "grape" ("rape").
     */
    public function test_real_names_that_contain_a_blocked_word_are_allowed(): void
    {
        $filter = new NicknameFilter;

        foreach (['Nazir', 'Nazira', 'Nazim', 'Naziha', 'Shitaye', 'Shitu', 'Grape', 'Essex', 'Nazir 12'] as $name) {
            $this->assertTrue($filter->isAllowed($name), $name);
        }
        // A rude word next to an allowed one is still caught.
        foreach (['Nazi', 'N4zi', 'Nazir nazi', 'Shitaye shit', 'Grape rape', 'nazirfuck'] as $name) {
            $this->assertFalse($filter->isAllowed($name), $name);
        }
    }

    /** An allowed name must not hide a rude word that only shares letters with it. */
    public function test_a_rude_word_overlapping_an_allowed_name_is_still_caught(): void
    {
        $filter = new NicknameFilter;

        // Nazirape and Dicksonazi: the rude word shares a letter with the name; the others sit next to it.
        foreach (['Nazirape', 'Shitayesex', 'Grapenazi', 'Dicksonazi', 'Essexshit'] as $name) {
            $this->assertFalse($filter->isAllowed($name), $name);
        }
        foreach (['Nazirnazim', 'Shitayegrape', 'Dickson'] as $name) {
            $this->assertTrue($filter->isAllowed($name), $name);
        }
    }

    public function test_extra_allowed_words_from_config(): void
    {
        config(['nickname_blocklist.words' => ['badword'], 'nickname_blocklist.allowed' => ['badwordia']]);

        $this->assertTrue((new NicknameFilter)->isAllowed('Badwordia'));
        $this->assertFalse((new NicknameFilter)->isAllowed('badword'));
    }

    public function test_extra_blocked_words_from_config(): void
    {
        config(['nickname_blocklist.words' => ['badword']]);

        $this->assertFalse((new NicknameFilter)->isAllowed('my b4dword'));
    }
}
