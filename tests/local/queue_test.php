<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace quiz_aigrader\local;

#[\PHPUnit\Framework\Attributes\CoversClass(queue::class)]
/**
 * Tests for how the marking queue is grouped, counted and narrowed.
 *
 * @package    quiz_aigrader
 * @category   test
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_aigrader\local\queue
 */
final class queue_test extends \advanced_testcase {
    /**
     * A small queue: three learners, answers to questions in slots 1, 2 and 4.
     *
     * @return array
     */
    private function rows(): array {
        return [
            ['userid' => 3, 'fullname' => 'Tom Walker', 'slot' => 2, 'qubaid' => 30],
            ['userid' => 1, 'fullname' => 'aisha Rahman', 'slot' => 4, 'qubaid' => 10],
            ['userid' => 2, 'fullname' => 'Callum McLeod', 'slot' => 1, 'qubaid' => 21],
            ['userid' => 1, 'fullname' => 'aisha Rahman', 'slot' => 1, 'qubaid' => 10],
            ['userid' => 2, 'fullname' => 'Callum McLeod', 'slot' => 1, 'qubaid' => 20],
            ['userid' => 3, 'fullname' => 'Tom Walker', 'slot' => 1, 'qubaid' => 30],
        ];
    }

    /**
     * Read a sorted queue back as "name:slot:qubaid" for comparison.
     *
     * @param array $rows
     * @return string[]
     */
    private function keys(array $rows): array {
        return array_map(function ($r) {
            return strtok($r['fullname'], ' ') . ':' . $r['slot'] . ':' . $r['qubaid'];
        }, $rows);
    }

    public function test_sort_by_student_keeps_each_learner_together(): void {
        $this->assertSame(
            ['aisha:1:10', 'aisha:4:10', 'Callum:1:20', 'Callum:1:21', 'Tom:1:30', 'Tom:2:30'],
            $this->keys(queue::sort($this->rows(), queue::BY_STUDENT))
        );
    }

    public function test_sort_by_question_keeps_each_question_together(): void {
        $this->assertSame(
            ['aisha:1:10', 'Callum:1:20', 'Callum:1:21', 'Tom:1:30', 'Tom:2:30', 'aisha:4:10'],
            $this->keys(queue::sort($this->rows(), queue::BY_QUESTION))
        );
    }

    public function test_question_counts_list_every_essay_question_including_finished_ones(): void {
        // Slot 3 is an essay question with nothing left waiting: still listed, as none left.
        $counts = queue::question_counts($this->rows(), [4, 3, 2, 1]);
        $this->assertSame([
            ['slot' => 1, 'number' => 1, 'left' => 4],
            ['slot' => 2, 'number' => 2, 'left' => 1],
            ['slot' => 3, 'number' => 3, 'left' => 0],
            ['slot' => 4, 'number' => 4, 'left' => 1],
        ], $counts);
    }

    public function test_question_counts_with_an_empty_queue(): void {
        $this->assertSame([['slot' => 1, 'number' => 1, 'left' => 0]], queue::question_counts([], [1]));
        $this->assertSame([], queue::question_counts([], []));
    }

    public function test_only_question(): void {
        $this->assertCount(4, queue::only_question($this->rows(), 1));
        $this->assertCount(0, queue::only_question($this->rows(), 3));
        $this->assertCount(6, queue::only_question($this->rows(), 0));
    }

    public function test_one_learner(): void {
        $rows = $this->rows();
        $this->assertNull(queue::one_learner($rows));
        $this->assertNull(queue::one_learner([]));
        $callum = array_filter($rows, function ($r) {
            return $r['userid'] === 2;
        });
        $this->assertSame('Callum McLeod', queue::one_learner($callum));
    }

    public function test_grouping_is_remembered(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame(queue::BY_STUDENT, queue::grouping(''));
        $this->assertSame(queue::BY_QUESTION, queue::grouping('question'));
        // Next visit, nothing asked for: the last choice.
        $this->assertSame(queue::BY_QUESTION, queue::grouping(''));
        // Anything else is ignored rather than trusted.
        $this->assertSame(queue::BY_QUESTION, queue::grouping('nonsense'));
        $this->assertSame(queue::BY_STUDENT, queue::grouping('student'));
        $this->assertSame(queue::BY_STUDENT, queue::grouping(''));
    }

    public function test_open_all_is_remembered(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        // Closed until the grader asks.
        $this->assertFalse(queue::open_all(''));
        $this->assertTrue(queue::open_all('1'));
        // Next visit, nothing asked for: still open.
        $this->assertTrue(queue::open_all(''));
        // Anything else is ignored rather than trusted.
        $this->assertTrue(queue::open_all('yes'));
        $this->assertFalse(queue::open_all('0'));
        $this->assertFalse(queue::open_all(''));
    }

    public function test_order_by_suggested_mark_puts_the_highest_first_within_each_question(): void {
        $rows = [
            ['userid' => 1, 'fullname' => 'Aisha', 'slot' => 1, 'qubaid' => 10],
            ['userid' => 2, 'fullname' => 'Ben', 'slot' => 1, 'qubaid' => 20],
            ['userid' => 3, 'fullname' => 'Cara', 'slot' => 1, 'qubaid' => 30],
            ['userid' => 1, 'fullname' => 'Aisha', 'slot' => 2, 'qubaid' => 10],
        ];
        $marks = ['10-1' => 40.0, '20-1' => 90.0];
        $sorted = queue::sort($rows, queue::BY_QUESTION, queue::ORDER_MARK, $marks);
        // Ben 90, Aisha 40, Cara not suggested yet; then question 2.
        $this->assertSame(['Ben', 'Aisha', 'Cara', 'Aisha'], array_column($sorted, 'fullname'));
        $this->assertSame([1, 1, 1, 2], array_column($sorted, 'slot'));
    }

    public function test_order_is_remembered(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame(queue::ORDER_NAME, queue::order(''));
        $this->assertSame(queue::ORDER_MARK, queue::order('mark'));
        $this->assertSame(queue::ORDER_MARK, queue::order(''));
        $this->assertSame(queue::ORDER_MARK, queue::order('nonsense'));
    }
}
