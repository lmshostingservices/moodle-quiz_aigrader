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

use quiz_aigrader\local\formatter;

#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_aigrader\local\formatter::class)]
/**
 * Tests for the formatting helpers behind the grading screens.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_aigrader\local\formatter
 */
final class formatter_test extends \advanced_testcase {
    /**
     * A score label never truncates the mark. Before 4.4.0 these were cast with intval(),
     * which rendered a 2.5-mark question as "2/2" in the assessor's view and in the
     * learner's notification.
     */
    public function test_score_label_keeps_fractional_marks(): void {
        $this->assertSame('2.50/2.50', formatter::score_label(2.5, 2.5));
        $this->assertSame('0.50/0.50', formatter::score_label(0.5, 0.5));
        $this->assertSame('7.00/10.00', formatter::score_label(7, 10));
        $this->assertSame('0.00/3.00', formatter::score_label(0, 3));
    }

    /**
     * The separator is always a full stop, whatever the site's locale, because these
     * labels are parsed back with floatval() elsewhere.
     */
    public function test_score_label_separator_is_locale_independent(): void {
        $this->assertStringContainsString('.', formatter::score_label(1.5, 3));
        $this->assertStringNotContainsString(',', formatter::score_label(1.5, 3));
    }

    /**
     * Editor markup keeps its structure on the way to the grading service. Until 4.4.0
     * strip_tags() ran a numbered list of performance criteria into a single sentence,
     * which is why only one overall mark ever came back.
     */
    public function test_html_to_text_preserves_list_structure(): void {
        $html = '<p>Grading criteria:</p><ol><li>First criterion</li>'
            . '<li>Second criterion</li><li>Third criterion</li></ol>';

        $text = formatter::html_to_text($html);

        $this->assertStringContainsString('First criterion', $text);
        $this->assertStringContainsString('Second criterion', $text);
        $this->assertStringContainsString('Third criterion', $text);
        // Three list items must not end up on one line.
        $this->assertGreaterThanOrEqual(3, substr_count(trim($text), "\n") + 1);
    }

    /**
     * Paragraphs separate. A learner's well-structured answer must not arrive as one
     * run-on line, or the AI's remarks about its organisation are meaningless.
     */
    public function test_html_to_text_separates_paragraphs(): void {
        $text = formatter::html_to_text('<p>First para.</p><p>Second para.</p>');

        $this->assertStringContainsString('First para.', $text);
        $this->assertStringContainsString('Second para.', $text);
        $this->assertStringNotContainsString('First para.Second para.', $text);
    }

    /**
     * Block-level divs separate too. The criteria breakdown written into the learner's
     * feedback is built from divs; flattened without breaks it became one run-on line in the
     * next attempt's "Previous attempt" panel.
     */
    public function test_html_to_text_separates_divs(): void {
        $html = '<div><div><span>Understanding of the concept</span><span>0 / 4</span></div></div>'
            . '<div>This criterion is not yet shown in the answer.</div>';
        $text = formatter::html_to_text($html);

        $this->assertStringNotContainsString('concept0 / 4', $text);
        $this->assertStringNotContainsString('4This', $text);
        $this->assertStringContainsString('Understanding of the concept 0 / 4', $text);
    }

    /**
     * Runs of spaces collapse, runs of blank lines are capped, and the result is trimmed.
     */
    public function test_html_to_text_tidies_whitespace(): void {
        $text = formatter::html_to_text('<p>lots     of      space</p>');

        $this->assertStringContainsString('lots of space', $text);
        $this->assertSame(trim($text), $text);
        $this->assertStringNotContainsString("\n\n\n", formatter::html_to_text(
            '<p>a</p><p></p><p></p><p></p><p>b</p>'
        ));
    }

    /**
     * A rubric typed as plain lines keeps its lines, even though it is stored as HTML.
     *
     * This is how a numbered list pasted into a field without the editor is stored: the
     * format says HTML but the only structure is the newlines. HTML treats those as
     * ordinary space, so before this the three criteria read as one run-on line and a
     * readable rubric was counted as free text, which marked the response holistically
     * instead of per criterion.
     */
    public function test_rubric_text_keeps_plain_lines_stored_as_html(): void {
        $rubric = "Marking criteria:\n1. Identifies the requirements (4 marks)\n"
            . "2. Explains the monitoring (3 marks)\n3. Describes the reporting (3 marks)";

        $text = formatter::rubric_text($rubric);

        $this->assertSame(4, count(explode("\n", $text)), 'each line stays its own line');
        $this->assertStringContainsString("1. Identifies the requirements (4 marks)\n", $text);

        // And the criteria now read as written, which is what the lines were for.
        $resolved = \quiz_aigrader\local\criteria::for_fields($rubric, '', '', 10.0, 10.0);
        $this->assertSame(\quiz_aigrader\local\criteria::CERTAIN, $resolved['confidence']);
        $this->assertCount(3, $resolved['criteria']);
    }

    /**
     * Markup of its own is left to decide the structure.
     *
     * A real HTML rubric already says where its lines are, so the newlines between its
     * tags are the author's indentation and must not become breaks.
     */
    public function test_rubric_text_leaves_real_markup_alone(): void {
        $text = formatter::rubric_text(
            "<ul>\n  <li>Identifies the requirements (4 marks)</li>\n"
            . "  <li>Explains the monitoring (6 marks)</li>\n</ul>"
        );

        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
        $this->assertCount(2, $lines, 'one line per list item, not one per source line');
    }

    /**
     * Nothing in, nothing out.
     */
    public function test_html_to_text_handles_empty(): void {
        $this->assertSame('', formatter::html_to_text(''));
        $this->assertSame('', formatter::html_to_text('   '));
    }

    /**
     * The language pill names the language an assessor is approving feedback in.
     */
    public function test_language_label(): void {
        $names = get_string_manager()->get_list_of_languages();
        $this->assertSame($names['th'], formatter::language_label('th'));
        $this->assertSame($names['en'], formatter::language_label('en'));
    }

    /**
     * A regional code is named with its country, and an unlisted region falls back to its base language.
     */
    public function test_language_label_handles_regions(): void {
        $names = get_string_manager()->get_list_of_languages();
        $countries = get_string_manager()->get_list_of_countries(true);
        $this->assertSame($names['en'] . ' (' . $countries['AU'] . ')', formatter::language_label('en-AU'));
        $this->assertSame($names['en'] . ' (' . $countries['US'] . ')', formatter::language_label('en_US'));
        $this->assertSame($names['fr'], formatter::language_label('fr-CA'));
    }

    /**
     * The site default and every quiz offer the same list (5.2.0).
     */
    public function test_one_language_list(): void {
        $languages = formatter::feedback_languages();
        $this->assertCount(count(formatter::FEEDBACK_LANGUAGES), $languages);
        $this->assertArrayHasKey('en-AU', $languages);
        $this->assertArrayHasKey('th', $languages);
        foreach ($languages as $code => $name) {
            $this->assertNotSame('', trim($name), $code);
        }
    }

    /**
     * An unrecognised code shows as itself rather than being guessed at. Silently
     * labelling an unknown language "English" would tell an assessor something false
     * about what they are approving.
     */
    public function test_language_label_does_not_guess(): void {
        $this->assertSame('ZZ', formatter::language_label('zz'));
        $this->assertSame('', formatter::language_label(''));
        $this->assertSame('', formatter::language_label('   '));
    }

    /**
     * A long summary is cut at a word boundary and marked with an ellipsis.
     */
    public function test_summarise_cuts_at_word_boundary(): void {
        $this->assertSame('Short text', formatter::summarise('Short text', 300));
        $long = str_repeat('word ', 80);
        $out = formatter::summarise($long, 50);
        $this->assertLessThanOrEqual(50, \core_text::strlen($out));
        $this->assertStringEndsWith("word\u{2026}", $out);
    }

    /**
     * Every criterion's mark survives the 300-character limit.
     */
    public function test_previous_summary_keeps_every_criterion(): void {
        $text = '';
        $labels = ['Defines active listening', 'Non-verbal skills', 'Verbal skills', 'Responds to the client',
            'Closes the conversation'];
        foreach ($labels as $label) {
            $text .= "$label 0 / 2\n" . str_repeat('A long comment about this criterion. ', 6) . "\n\n";
        }
        $out = formatter::previous_summary($text);
        $this->assertLessThanOrEqual(300, \core_text::strlen($out));
        $this->assertStringContainsString('Defines active listening 0 / 2', $out);
        $this->assertStringContainsString('Closes the conversation 0 / 2', $out);
    }
}
