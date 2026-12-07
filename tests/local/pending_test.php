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

#[\PHPUnit\Framework\Attributes\CoversClass(pending::class)]
/**
 * Tests for keeping AI suggestions until they are approved.
 *
 * @package    quiz_aigrader
 * @category   test
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_aigrader\local\pending
 */
final class pending_test extends \advanced_testcase {
    public function test_a_suggestion_is_kept_and_shown_again_for_its_answer(): void {
        $this->resetAfterTest();
        pending::save(5, 100, 2, 900, 11, 12, ['ok' => true, 'grade100' => 70, 'feedback' => 'Good', 'credits' => 40]);
        $rows = [['qubaid' => 100, 'slot' => 2, 'questionattemptid' => 900]];
        $kept = pending::for_rows(5, $rows);
        $this->assertSame('Good', $kept['100-2']['feedback']);
        // Nothing that belongs to one request is kept.
        $this->assertArrayNotHasKey('credits', $kept['100-2']);
        $this->assertSame(['100-2' => 70.0], pending::marks(5));
    }

    public function test_a_new_suggestion_replaces_the_old_one(): void {
        $this->resetAfterTest();
        pending::save(5, 100, 2, 900, 11, 12, ['grade100' => 70, 'feedback' => 'First']);
        pending::save(5, 100, 2, 900, 11, 12, ['grade100' => 40, 'feedback' => 'Second']);
        $kept = pending::for_rows(5, [['qubaid' => 100, 'slot' => 2, 'questionattemptid' => 900]]);
        $this->assertSame('Second', $kept['100-2']['feedback']);
        $this->assertSame(1, $GLOBALS['DB']->count_records(pending::TABLE));
    }

    public function test_a_suggestion_for_different_work_is_not_shown(): void {
        $this->resetAfterTest();
        pending::save(5, 100, 2, 900, 11, 12, ['grade100' => 70]);
        // The same slot now holds a different question attempt (regraded or replaced).
        $this->assertSame([], pending::for_rows(5, [['qubaid' => 100, 'slot' => 2, 'questionattemptid' => 901]]));
        // Another quiz's queue never sees it.
        $this->assertSame([], pending::for_rows(6, [['qubaid' => 100, 'slot' => 2, 'questionattemptid' => 900]]));
    }

    public function test_approving_clears_the_suggestion(): void {
        $this->resetAfterTest();
        pending::save(5, 100, 2, 900, 11, 12, ['grade100' => 70]);
        pending::clear(100, 2);
        $this->assertSame([], pending::for_rows(5, [['qubaid' => 100, 'slot' => 2, 'questionattemptid' => 900]]));
    }
}
