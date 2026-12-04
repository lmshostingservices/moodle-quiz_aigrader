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

namespace quiz_aigrader;

use quiz_aigrader\local\language;

#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_aigrader\local\language::class)]
/**
 * Tests for the rule that decides the language feedback is written in.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_aigrader\local\language
 */
final class language_test extends \advanced_testcase {
    /**
     * Moodle pack names become the codes the grading service expects.
     */
    public function test_normalise(): void {
        $this->assertSame('en-AU', language::normalise('en_au'));
        $this->assertSame('zh-CN', language::normalise('zh_cn'));
        $this->assertSame('fr', language::normalise('fr'));
        $this->assertSame('en-US', language::normalise('en_us_k12'));
        $this->assertSame('en', language::normalise(''));
    }

    /**
     * What the quiz asked for always wins.
     */
    public function test_quiz_choice_wins(): void {
        $this->resetAfterTest();
        set_config('default_feedback_language', 'fr', 'quiz_aigrader');
        $learner = $this->getDataGenerator()->create_user(['lang' => 'en']);

        $this->assertSame('ja', language::resolve('ja', (int)$learner->id));
    }

    /**
     * With nothing asked for, a named site default is used, not the learner's language.
     */
    public function test_site_default_is_used(): void {
        $this->resetAfterTest();
        set_config('default_feedback_language', 'es', 'quiz_aigrader');
        $learner = $this->getDataGenerator()->create_user(['lang' => 'en']);

        $this->assertSame('es', language::resolve('', (int)$learner->id));
        $this->assertSame('es', language::quiz_default());
    }

    /**
     * Where the site follows the learner, the learner is followed and not the assessor.
     *
     * Before 5.1.7 the assessor's interface language decided, so this is the case that was
     * wrong.
     */
    public function test_learner_is_followed_not_assessor(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('default_feedback_language', language::LEARNER, 'quiz_aigrader');

        $learner = $this->getDataGenerator()->create_user();
        // Set directly: the generator refuses language packs that are not installed.
        $DB->set_field('user', 'lang', 'th', ['id' => $learner->id]);
        $assessor = $this->getDataGenerator()->create_user(['lang' => 'en']);
        $this->setUser($assessor);

        $this->assertSame('th', language::resolve('', (int)$learner->id));
        $this->assertSame('', language::quiz_default());
    }

    /**
     * A learner with no language of their own gets the site's language.
     */
    public function test_learner_without_language_gets_site_language(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        set_config('default_feedback_language', language::LEARNER, 'quiz_aigrader');
        $learner = $this->getDataGenerator()->create_user();
        $DB->set_field('user', 'lang', '', ['id' => $learner->id]);

        $this->assertSame(language::normalise($CFG->lang), language::resolve('', (int)$learner->id));
        $this->assertSame(language::normalise($CFG->lang), language::resolve('', 0));
    }

    /**
     * An unset site default is read as the setting's declared default, the learner.
     */
    public function test_unset_site_default_follows_learner(): void {
        $this->resetAfterTest();
        unset_config('default_feedback_language', 'quiz_aigrader');

        $this->assertSame(language::LEARNER, language::site_default());
        $this->assertSame('', language::quiz_default());
    }
}
