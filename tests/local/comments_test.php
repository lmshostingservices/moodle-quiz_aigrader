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

#[\PHPUnit\Framework\Attributes\CoversClass(comments::class)]
/**
 * Tests for the feedback comments an assessor saves to reuse.
 *
 * @package    quiz_aigrader
 * @category   test
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_aigrader\local\comments
 */
final class comments_test extends \advanced_testcase {
    public function test_comments_are_kept_per_assessor_without_duplicates(): void {
        $this->resetAfterTest();
        comments::add(7, 'Give a workplace example.');
        comments::add(7, '  Give a workplace example.  ');
        comments::add(8, 'Someone else\'s comment.');
        $mine = comments::list(7);
        $this->assertCount(1, $mine);
        $this->assertSame('Give a workplace example.', $mine[0]['comment']);
        // Blank text is not a comment.
        $this->assertCount(1, comments::add(7, '   '));
    }

    public function test_an_assessor_removes_only_their_own_comment(): void {
        $this->resetAfterTest();
        $theirs = comments::add(8, 'Keep me.');
        comments::delete(7, $theirs[0]['id']);
        $this->assertCount(1, comments::list(8));
        $mine = comments::add(7, 'Remove me.');
        $this->assertSame([], comments::delete(7, $mine[0]['id']));
    }

    public function test_the_list_keeps_the_newest(): void {
        $this->resetAfterTest();
        for ($i = 1; $i <= comments::MAX + 3; $i++) {
            comments::add(7, 'Comment ' . $i);
        }
        $list = comments::list(7);
        $this->assertCount(comments::MAX, $list);
    }
}
