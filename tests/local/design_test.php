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

#[\PHPUnit\Framework\Attributes\CoversClass(design::class)]
/**
 * Tests for the Moodle Design System support.
 *
 * @package    quiz_aigrader
 * @category   test
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_aigrader\local\design
 */
final class design_test extends \advanced_testcase {
    /**
     * Core ships the MDS tokens from 5.3, and the fallback class appears only before that.
     */
    public function test_root_classes_follow_core(): void {
        global $CFG;
        $this->resetAfterTest();
        $branch = $CFG->branch;

        $CFG->branch = '501';
        $this->assertFalse(design::core_has_tokens());
        $this->assertSame('aigrader-container ' . design::FALLBACK_CLASS, design::root_classes('aigrader-container'));

        $CFG->branch = '503';
        $this->assertTrue(design::core_has_tokens());
        $this->assertSame('aigrader-container', design::root_classes('aigrader-container'));

        $CFG->branch = $branch;
    }

    /**
     * The stylesheet scopes the MDS tokens to the plugin's own containers and never to the page.
     *
     * From 5.3.0 (built on 5.1.8) the tokens are scoped to the plugin's containers on every
     * Moodle version, so they no longer depend on the fallback class.
     */
    public function test_stylesheet_scopes_the_tokens(): void {
        global $CFG;
        $css = file_get_contents($CFG->dirroot . '/mod/quiz/report/aigrader/styles.css');
        $this->assertMatchesRegularExpression('/\.aigrader-report-container \{\n    --mds-/', $css);
        $this->assertDoesNotMatchRegularExpression('/^\s*:root\b/m', $css);
        $this->assertDoesNotMatchRegularExpression('/^\s*(html|body)\b/m', $css);
    }

    /**
     * Selects get Bootstrap 4's class before Moodle 5.0 and Bootstrap 5's from then on.
     */
    public function test_select_class(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->branch = '405';
        $this->assertSame('custom-select', design::select_class());
        $this->assertSame('custom-select custom-select-sm', design::select_class(true));
        $CFG->branch = '500';
        $this->assertSame('form-select', design::select_class());
        $this->assertSame('form-select form-select-sm', design::select_class(true));
    }
}
