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

/**
 * AI Essay Grader quiz report display class.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/questionlib.php');

// Moodle 4.2+ / Moodle 5 moved quiz_default_report to mod_quiz\local\reports\report_base.
// We create a class alias so the plugin works on both old and new Moodle versions.
if (class_exists('\mod_quiz\local\reports\report_base')) {
    // Moodle 4.2+ / Moodle 5: alias the new namespaced class.
    class_alias('\mod_quiz\local\reports\report_base', 'quiz_aigrader_report_base');
} else {
    // Moodle 4.0 - 4.1: load and alias the legacy class.
    require_once($CFG->dirroot . '/mod/quiz/report/default.php');
    class_alias('quiz_default_report', 'quiz_aigrader_report_base');
}

/**
 * Main AI Essay Grader quiz report class.
 */
class quiz_aigrader_report extends quiz_aigrader_report_base {
    /** @var array What the queue holds, for the toolbar and the question row printed above it. */
    private $queuemeta = [];

    /**
     * Display the AI Essay Grader report.
     *
     * @param stdClass $quiz The quiz record.
     * @param stdClass $cm The course module record.
     * @param stdClass $course The course record.
     * @return bool Always true.
     */
    public function display($quiz, $cm, $course) {
        global $DB, $PAGE, $CFG;

        $context = context_module::instance($cm->id);
        require_capability('mod/quiz:viewreports', $context);

        // Dismissing a notice writes a user preference, which is a state change, so a
        // request without a valid key is ignored rather than refused: a forged link should
        // quietly do nothing. The notice itself is per person and never blocks the page.
        $dismiss = optional_param('aigdismiss', '', PARAM_ALPHANUMEXT);
        if ($dismiss !== '' && confirm_sesskey()) {
            $allowed = ['confirm_invite', 'notifications_off'];
            if (in_array($dismiss, $allowed, true)) {
                set_user_preference('quiz_aigrader_hide_' . $dismiss, 1);
            }
        }

        // Work out which group, if any, the essay list must be restricted to.
        $groupmode = groups_get_activity_groupmode($cm, $course);
        $groupid = 0;
        $forcegroupjoin = false;

        if ($groupmode) {
            // The groups_get_activity_group() call reads the 'group' parameter, remembers the choice
            // and already limits the value to the groups this user is allowed to see.
            $groupid = (int) groups_get_activity_group($cm, true);

            // Never trust the resolved id: make sure it really is a group of this course.
            if ($groupid > 0 && !$DB->record_exists('groups', ['id' => $groupid, 'courseid' => $course->id])) {
                $groupid = 0;
            }

            if ($groupmode == SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context)) {
                // The user may only ever see one of their own groups, so the group join is mandatory.
                $forcegroupjoin = true;
                $allowedgroups = groups_get_activity_allowed_groups($cm);
                if ($groupid <= 0 || !isset($allowedgroups[$groupid])) {
                    $firstgroup = !empty($allowedgroups) ? reset($allowedgroups) : null;
                    $groupid = $firstgroup ? (int) $firstgroup->id : 0;
                }
            }
        }

        // Work out the submission date range the essay list must be restricted to.
        [$datefrom, $dateto] = $this->resolve_date_filter($cm);

        // The plugin's root styles.css is aggregated into the page by Moodle automatically,
        // so it must not be requested here as well.

        // Load JS. Note: config must be wrapped in an array to pass it as a single object.
        // The language a quiz with nothing chosen starts from: the site default, or '' when
        // the site follows each learner, in which case the server resolves it per response.
        // This used to be the assessor's own interface language.
        $userlang = \quiz_aigrader\local\language::quiz_default();

        $minreviewtime = (int) get_config('quiz_aigrader', 'min_review_time');

        // Which feedback sections a learner on full marks receives. Applied in the browser
        // when the card is built, so the editor shows exactly what will be delivered.
        $fullmarksfeedback = get_config('quiz_aigrader', 'fullmarks_feedback');
        if (!in_array($fullmarksfeedback, ['strengths', 'nosuggestions', 'all'], true)) {
            $fullmarksfeedback = 'strengths';
        }

        $PAGE->requires->js_call_amd(
            'quiz_aigrader/aigrader',
            'init',
            [[
                'cmid'    => $cm->id,
                'quizid'  => $quiz->id,
                'quizurl' => (new moodle_url('/mod/quiz/view.php', ['id' => $cm->id]))->out(false),
                'sesskey' => sesskey(),
                'ajaxurl' => $CFG->wwwroot . '/mod/quiz/report/aigrader/ajax.php',
                'language' => $userlang,
                'defaultLanguage' => $userlang,
                'minReviewTime' => $minreviewtime,
                // Moodle's select class for this version (Bootstrap 4 or 5).
                'selectClass' => \quiz_aigrader\local\design::select_class(true),
                'fullMarksFeedback' => $fullmarksfeedback,
                // Diagnostic logging is off unless the site is in developer debug mode.
                // The module's log lines carry the graded response and the feedback with
                // it, which is a learner's work and must not reach the browser console of
                // every assessor on a production site.
                'debug' => (bool)debugging('', DEBUG_DEVELOPER),
            ]]
        );

        // The small explanations beside each marking criteria state. Loaded whenever the
        // panel is on the page, confirmation required or not, because the words are for
        // everyone who reads the panel rather than only for whoever can confirm.
        $PAGE->requires->js_call_amd('quiz_aigrader/tips', 'init');

        // The editor in the Marking criteria check, where an assessor confirms each question's
        // criteria before they drive the breakdown.
        // Only a site that REQUIRES confirmation presents it as outstanding work. Where it
        // is not required the panel stays the plain check it was before 5.0.4: the criteria
        // are in use, and nothing asks the assessor to act.
        if (\quiz_aigrader\local\confirmed::strict() && has_capability('quiz/aigrader:confirmcriteria', $context)) {
            $limits = \quiz_aigrader\local\criteria::limits();
            $PAGE->requires->js_call_amd('quiz_aigrader/criteria_editor', 'init', [[
                'cmid' => $cm->id,
                'sesskey' => sesskey(),
                'ajaxurl' => $CFG->wwwroot . '/mod/quiz/report/aigrader/ajax.php',
                'min' => $limits['min'],
                'max' => $limits['max'],
            ]]);
        }

        // Use Moodle's standard quiz report header (includes tabs/navigation).
        $this->print_header_and_tabs($cm, $course, $quiz, 'aigrader');

        $this->render_container_start();
        $this->render_header($quiz, $context);
        $this->render_paused_notice();
        // Setup and statistics fold away under one line, so the marking queue is the first thing
        // an assessor sees. Until 5.2.0 three open panels sat above the first essay.
        echo html_writer::start_tag('details', ['class' => 'aigrader-setup', 'id' => 'aigrader-setup']);
        echo html_writer::tag(
            'summary',
            html_writer::span(get_string('setup_heading', 'quiz_aigrader'), 'aigrader-setup-title')
                . html_writer::span(get_string('setup_hint', 'quiz_aigrader'), 'aigrader-setup-hint'),
            ['class' => 'aigrader-setup-summary']
        );
        echo html_writer::start_div('aigrader-setup-body');
        $this->render_grading_stats();
        $this->render_document_section($quiz);
        $this->render_responsible_use();
        echo html_writer::end_div();
        echo html_writer::end_tag('details');
        // The queue is built first, so the toolbar and the question row above it can show its
        // counts; it is printed after them.
        ob_start();
        $this->render_essay_table($quiz, $cm, $context, $groupid, $forcegroupjoin, $datefrom, $dateto);
        $queuehtml = ob_get_clean();
        $this->render_action_buttons();
        $this->render_queue_navigator();
        $this->render_filter_bar($cm, $groupmode, $datefrom, $dateto);
        echo $queuehtml;
        $this->render_footer();
        $this->render_container_end();
        $this->render_loading_overlay();

        // Do not call $OUTPUT->footer() - the quiz report framework handles this automatically.
        return true;
    }

    /**
     * Open the plugin's outer container element.
     *
     * @return void
     */
    private function render_container_start() {
        global $CFG;
        $ajaxurl = $CFG->wwwroot . '/mod/quiz/report/aigrader/ajax.php';
        $classes = 'aigrader-container mds-premium' . (\quiz_aigrader\local\transparency::paused() ? ' aigrader-paused' : '');
        echo html_writer::start_div($classes, [
            'id' => 'aigrader-root',
            'data-ajaxurl' => $ajaxurl,
        ]);
    }

    /**
     * Say so, at the top of the report, when the site has paused AI suggestions.
     *
     * An MDS warning alert: graders need to know why the AI Grade buttons are gone and that
     * marking by hand still works.
     *
     * @return void
     */
    private function render_paused_notice() {
        if (!\quiz_aigrader\local\transparency::paused()) {
            return;
        }
        echo html_writer::div(
            '<span class="mds-alert-icon-wrap" aria-hidden="true"><span class="mds-alert-icon">'
                . '<i class="fa-solid fa-circle-pause"></i></span></span>'
                . '<div class="mds-alert-content"><div class="mds-alert-text" role="status">'
                . html_writer::tag('p', get_string('aipaused_title', 'quiz_aigrader'), ['class' => 'mds-alert-title'])
                . html_writer::tag('p', get_string('aipaused_message', 'quiz_aigrader'), ['class' => 'mds-alert-message'])
                . '</div></div>',
            'aigrader-paused-notice mds-alert alert mds-alert--warning alert-warning'
        );
    }

    /**
     * Guidance on using AI suggestions well, in the setup panel.
     *
     * Supports the AI literacy of the people who mark with the plugin (EU AI Act, Article 4):
     * what the suggestion is, what it is not, and what the grader stays responsible for.
     *
     * @return void
     */
    private function render_responsible_use() {
        $items = '';
        foreach (['check', 'criteria', 'limits', 'bias', 'learners', 'report'] as $key) {
            $items .= html_writer::tag('li', get_string('responsible_' . $key, 'quiz_aigrader'));
        }
        echo html_writer::start_div('aigrader-responsible ag-card');
        echo html_writer::tag(
            'h2',
            '<i class="fa-solid fa-scale-balanced" aria-hidden="true"></i> ' . get_string('responsible_heading', 'quiz_aigrader'),
            ['class' => 'aigrader-section-title']
        );
        echo html_writer::tag('ul', $items, ['class' => 'aigrader-responsible-list']);
        echo html_writer::end_div();
    }

    /**
     * Close the plugin's outer container element.
     *
     * @return void
     */
    private function render_container_end() {
        echo html_writer::end_div();
    }

    /**
     * Header with credits badge.
     *
     * @param stdClass $quiz The quiz record.
     * @param context $context The module context used to format the quiz name.
     * @return void
     */
    private function render_header($quiz, $context) {
        echo html_writer::start_div('aigrader-header ag-flex-between ag-flex-wrap ag-gap-lg');

        echo html_writer::start_div('aigrader-brand ag-flex-center ag-gap-lg');
        echo html_writer::start_div('aigrader-logo ag-flex-center');
        echo '<i class="fa-solid fa-pen-nib ag-icon-lg" aria-hidden="true"></i>';
        echo html_writer::end_div();
        echo html_writer::tag('h1', get_string('pluginname', 'quiz_aigrader'), ['class' => 'aigrader-title']);
        echo html_writer::tag(
            'p',
            format_string($quiz->name, true, ['context' => $context]),
            ['class' => 'aigrader-subtitle']
        );
        echo html_writer::end_div();

        echo html_writer::start_div(
            'aigrader-credits ag-card ag-flex-center ag-gap-sm',
            ['id' => 'aigrader-credits-badge']
        );
        echo html_writer::start_div('aigrader-credits-icon ag-flex-center');
        echo '<i class="fa-solid fa-coins ag-icon-xs" aria-hidden="true"></i>';
        echo html_writer::end_div();
        echo html_writer::tag(
            'span',
            get_string('credits', 'quiz_aigrader') . ': ',
            ['class' => 'aigrader-credits-label']
        );
        echo html_writer::tag('span', '&hellip;', [
            'class' => 'aigrader-credits-value',
            'id' => 'aigrader-credits-count',
        ]);
        echo html_writer::end_div();

        echo html_writer::end_div();
    }

    /**
     * Reference documents section for AI grading context.
     *
     * @param stdClass $quiz The quiz record.
     * @return void
     */
    private function render_document_section($quiz) {
        // With uploads turned off the panel offers nothing that the server would refuse:
        // guides already attached are still listed, and the browser hides the panel
        // outright when there are none.
        $uploads = (bool)get_config('quiz_aigrader', 'allow_reference_documents');

        echo html_writer::start_div('aigrader-documents', [
            'id' => 'aigrader-documents',
            'data-uploads' => $uploads ? '1' : '0',
        ]);

        echo html_writer::start_div('aigrader-documents-header');
        echo html_writer::tag(
            'h2',
            '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor"'
            . ' stroke-width="2" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>'
            . '<polyline points="14 2 14 8 20 8"/></svg> '
            . get_string('reference_documents', 'quiz_aigrader'),
            ['class' => 'aigrader-documents-title']
        );
        echo html_writer::tag(
            'button',
            '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" stroke="currentColor"'
            . ' stroke-width="2" viewBox="0 0 24 24"><polyline points="6 9 12 15 18 9"/></svg>',
            [
                'class' => 'mds-btn btn btn-ghost mds-btn--size-sm aigrader-documents-toggle',
                'id' => 'aigrader-documents-toggle',
                'type' => 'button',
                // An icon-only control carries its own name, or a screen reader announces
                // only "button" (MDS: icon-only controls need an aria-label).
                'aria-label' => get_string('documents_toggle_label', 'quiz_aigrader'),
                'aria-expanded' => 'true',
                'aria-controls' => 'aigrader-documents-content',
            ]
        );
        echo html_writer::end_div();

        echo html_writer::start_div('aigrader-documents-content', ['id' => 'aigrader-documents-content']);

        echo html_writer::tag(
            'p',
            get_string($uploads ? 'reference_documents_help' : 'reference_documents_help_readonly', 'quiz_aigrader'),
            ['class' => 'aigrader-documents-help']
        );

        // Upload form.
        if ($uploads) {
            echo html_writer::start_div('aigrader-upload-form');
            echo html_writer::empty_tag('input', [
                'type' => 'file',
                'id' => 'aigrader-doc-input',
                'accept' => '.pdf,.docx,.txt,application/pdf,'
                    . 'application/vnd.openxmlformats-officedocument.wordprocessingml.document,text/plain',
                'class' => 'aigrader-file-input',
            ]);
            echo html_writer::tag(
                'label',
                '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="currentColor"'
                . ' stroke-width="2" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>'
                . '<polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg> '
                . get_string('upload_document', 'quiz_aigrader'),
                ['for' => 'aigrader-doc-input', 'class' => 'aigrader-upload-btn']
            );
            echo html_writer::tag(
                'span',
                get_string('upload_formats', 'quiz_aigrader'),
                ['class' => 'aigrader-upload-hint']
            );
            echo html_writer::end_div();
        }

        // Document list.
        echo html_writer::start_div('aigrader-documents-list', ['id' => 'aigrader-documents-list']);
        echo html_writer::tag(
            'div',
            get_string('loading', 'quiz_aigrader'),
            ['class' => 'aigrader-documents-loading']
        );
        echo html_writer::end_div();

        echo html_writer::end_div();

        echo html_writer::end_div();

        // Extra Instructions collapsible section.
        echo html_writer::start_div('aigrader-section aigrader-instructions-section');

        // Section header with toggle.
        echo html_writer::start_div('aigrader-section-header', ['id' => 'aigrader-instructions-toggle']);
        echo html_writer::tag(
            'span',
            '<i class="fa-solid fa-pen-to-square" aria-hidden="true"></i> '
            . get_string('extra_instructions', 'quiz_aigrader'),
            ['class' => 'aigrader-section-title']
        );
        echo html_writer::tag('span', '', ['class' => 'aigrader-collapse-icon']);
        echo html_writer::end_div();

        // Section content (collapsible).
        echo html_writer::start_div('aigrader-section-content', ['id' => 'aigrader-instructions-content']);
        echo html_writer::tag(
            'p',
            get_string('extra_instructions_help', 'quiz_aigrader'),
            ['class' => 'aigrader-section-help']
        );

        // Feedback language dropdown.
        echo html_writer::start_div('aigrader-language-form');

        $languages = [
            'en' => ['flag' => "\xF0\x9F\x87\xAC\xF0\x9F\x87\xA7", 'name' => 'English'],
            'en-AU' => ['flag' => "\xF0\x9F\x87\xA6\xF0\x9F\x87\xBA", 'name' => 'English (Australian)'],
            'en-GB' => ['flag' => "\xF0\x9F\x87\xAC\xF0\x9F\x87\xA7", 'name' => 'English (British)'],
            'en-US' => ['flag' => "\xF0\x9F\x87\xBA\xF0\x9F\x87\xB8", 'name' => 'English (American)'],
            'en-NZ' => ['flag' => "\xF0\x9F\x87\xB3\xF0\x9F\x87\xBF", 'name' => 'English (New Zealand)'],
            'en-CA' => ['flag' => "\xF0\x9F\x87\xA8\xF0\x9F\x87\xA6", 'name' => 'English (Canadian)'],
            'en-IE' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xAA", 'name' => 'English (Irish)'],
            'en-ZA' => ['flag' => "\xF0\x9F\x87\xBF\xF0\x9F\x87\xA6", 'name' => 'English (South African)'],
            'es' => ['flag' => "\xF0\x9F\x87\xAA\xF0\x9F\x87\xB8", 'name' => 'Spanish (Espanol)'],
            'fr' => ['flag' => "\xF0\x9F\x87\xAB\xF0\x9F\x87\xB7", 'name' => 'French (Francais)'],
            'de' => ['flag' => "\xF0\x9F\x87\xA9\xF0\x9F\x87\xAA", 'name' => 'German (Deutsch)'],
            'it' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB9", 'name' => 'Italian (Italiano)'],
            'pt' => ['flag' => "\xF0\x9F\x87\xB5\xF0\x9F\x87\xB9", 'name' => 'Portuguese (Portugues)'],
            'nl' => ['flag' => "\xF0\x9F\x87\xB3\xF0\x9F\x87\xB1", 'name' => 'Dutch (Nederlands)'],
            'ru' => ['flag' => "\xF0\x9F\x87\xB7\xF0\x9F\x87\xBA", 'name' => 'Russian'],
            'zh' => ['flag' => "\xF0\x9F\x87\xA8\xF0\x9F\x87\xB3", 'name' => 'Chinese'],
            'ja' => ['flag' => "\xF0\x9F\x87\xAF\xF0\x9F\x87\xB5", 'name' => 'Japanese'],
            'ko' => ['flag' => "\xF0\x9F\x87\xB0\xF0\x9F\x87\xB7", 'name' => 'Korean'],
            'ar' => ['flag' => "\xF0\x9F\x87\xB8\xF0\x9F\x87\xA6", 'name' => 'Arabic'],
            'hi' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'name' => 'Hindi'],
            'bn' => ['flag' => "\xF0\x9F\x87\xA7\xF0\x9F\x87\xA9", 'name' => 'Bengali'],
            'pa' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'name' => 'Punjabi'],
            'te' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'name' => 'Telugu'],
            'ta' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'name' => 'Tamil'],
            'mr' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'name' => 'Marathi'],
            'gu' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'name' => 'Gujarati'],
            'kn' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'name' => 'Kannada'],
            'ml' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'name' => 'Malayalam'],
            'th' => ['flag' => "\xF0\x9F\x87\xB9\xF0\x9F\x87\xAD", 'name' => 'Thai'],
            'vi' => ['flag' => "\xF0\x9F\x87\xBB\xF0\x9F\x87\xB3", 'name' => 'Vietnamese'],
            'id' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xA9", 'name' => 'Indonesian (Bahasa Indonesia)'],
            'ms' => ['flag' => "\xF0\x9F\x87\xB2\xF0\x9F\x87\xBE", 'name' => 'Malay (Bahasa Melayu)'],
            'fil' => ['flag' => "\xF0\x9F\x87\xB5\xF0\x9F\x87\xAD", 'name' => 'Filipino (Tagalog)'],
            'tr' => ['flag' => "\xF0\x9F\x87\xB9\xF0\x9F\x87\xB7", 'name' => 'Turkish (Turkce)'],
            'pl' => ['flag' => "\xF0\x9F\x87\xB5\xF0\x9F\x87\xB1", 'name' => 'Polish (Polski)'],
            'uk' => ['flag' => "\xF0\x9F\x87\xBA\xF0\x9F\x87\xA6", 'name' => 'Ukrainian'],
            'cs' => ['flag' => "\xF0\x9F\x87\xA8\xF0\x9F\x87\xBF", 'name' => 'Czech (Cestina)'],
            'ro' => ['flag' => "\xF0\x9F\x87\xB7\xF0\x9F\x87\xB4", 'name' => 'Romanian (Romana)'],
            'hu' => ['flag' => "\xF0\x9F\x87\xAD\xF0\x9F\x87\xBA", 'name' => 'Hungarian (Magyar)'],
            'el' => ['flag' => "\xF0\x9F\x87\xAC\xF0\x9F\x87\xB7", 'name' => 'Greek'],
            'sv' => ['flag' => "\xF0\x9F\x87\xB8\xF0\x9F\x87\xAA", 'name' => 'Swedish (Svenska)'],
            'da' => ['flag' => "\xF0\x9F\x87\xA9\xF0\x9F\x87\xB0", 'name' => 'Danish (Dansk)'],
            'fi' => ['flag' => "\xF0\x9F\x87\xAB\xF0\x9F\x87\xAE", 'name' => 'Finnish (Suomi)'],
            'no' => ['flag' => "\xF0\x9F\x87\xB3\xF0\x9F\x87\xB4", 'name' => 'Norwegian (Norsk)'],
            'he' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB1", 'name' => 'Hebrew'],
            'fa' => ['flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB7", 'name' => 'Persian'],
            'ur' => ['flag' => "\xF0\x9F\x87\xB5\xF0\x9F\x87\xB0", 'name' => 'Urdu'],
            'sw' => ['flag' => "\xF0\x9F\x87\xB0\xF0\x9F\x87\xAA", 'name' => 'Swahili (Kiswahili)'],
            'zu' => ['flag' => "\xF0\x9F\x87\xBF\xF0\x9F\x87\xA6", 'name' => 'Zulu (isiZulu)'],
            'af' => ['flag' => "\xF0\x9F\x87\xBF\xF0\x9F\x87\xA6", 'name' => 'Afrikaans'],
            'am' => ['flag' => "\xF0\x9F\x87\xAA\xF0\x9F\x87\xB9", 'name' => 'Amharic'],
            'bg' => ['flag' => "\xF0\x9F\x87\xA7\xF0\x9F\x87\xAC", 'name' => 'Bulgarian'],
            'hr' => ['flag' => "\xF0\x9F\x87\xAD\xF0\x9F\x87\xB7", 'name' => 'Croatian (Hrvatski)'],
            'sk' => ['flag' => "\xF0\x9F\x87\xB8\xF0\x9F\x87\xB0", 'name' => 'Slovak (Slovencina)'],
            'sl' => ['flag' => "\xF0\x9F\x87\xB8\xF0\x9F\x87\xAE", 'name' => 'Slovenian (Slovenscina)'],
            'lt' => ['flag' => "\xF0\x9F\x87\xB1\xF0\x9F\x87\xB9", 'name' => 'Lithuanian (Lietuviu)'],
            'lv' => ['flag' => "\xF0\x9F\x87\xB1\xF0\x9F\x87\xBB", 'name' => 'Latvian (Latviesu)'],
            'et' => ['flag' => "\xF0\x9F\x87\xAA\xF0\x9F\x87\xAA", 'name' => 'Estonian (Eesti)'],
        ];
        // MDS Select: the component styles its field through the whole anatomy, so the
        // label, wrapper and chevron are rendered with it rather than the field alone.
        $languageoptions = [];
        // Where the site writes each learner's feedback in their own language, a quiz with
        // nothing chosen follows that, and the dropdown says so rather than showing English.
        if (\quiz_aigrader\local\language::quiz_default() === '') {
            $languageoptions[''] = get_string('language_learner', 'quiz_aigrader');
        }
        foreach ($languages as $code => $lang) {
            // The language name only: flag emoji read as dated and render inconsistently.
            $languageoptions[$code] = $lang['name'];
        }
        echo \quiz_aigrader\local\mds::select(
            'aigrader-feedback-language',
            get_string('feedback_language', 'quiz_aigrader'),
            $languageoptions,
            \quiz_aigrader\local\language::quiz_default(),
            ['class' => 'aigrader-language-select']
        );
        echo html_writer::end_div();

        // Instructions textarea.
        echo html_writer::start_div('aigrader-instructions-form');
        echo \quiz_aigrader\local\mds::textarea(
            'aigrader-extra-instructions',
            get_string('extra_instructions', 'quiz_aigrader'),
            [
                'class' => 'aigrader-instructions-textarea',
                'placeholder' => get_string('extra_instructions_placeholder', 'quiz_aigrader'),
                'rows' => 4,
            ],
            true
        );
        echo html_writer::start_div('aigrader-instructions-actions');
        echo html_writer::tag(
            'button',
            '<i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> '
            . get_string('save_instructions', 'quiz_aigrader'),
            [
                'id' => 'aigrader-save-instructions',
                'type' => 'button',
                'class' => 'mds-btn btn btn-secondary mds-btn--size-sm aigrader-btn aigrader-btn-secondary aigrader-btn-sm',
            ]
        );
        echo html_writer::tag(
            'span',
            '',
            ['id' => 'aigrader-instructions-status', 'class' => 'aigrader-instructions-status']
        );
        echo html_writer::end_div();
        echo html_writer::end_div();

        echo html_writer::end_div();

        echo html_writer::end_div();
    }

    /**
     * Grading time statistics box with filters.
     *
     * @return void
     */
    private function render_grading_stats() {
        echo html_writer::start_div('aigrader-stats-box', ['id' => 'aigrader-stats-box']);

        // Header with toggle.
        // A keyboard control as well as a click target: role, focus and the expanded state.
        echo html_writer::start_div('aigrader-stats-header', [
            'id' => 'aigrader-stats-toggle',
            'role' => 'button',
            'tabindex' => '0',
            'aria-expanded' => 'true',
            'aria-controls' => 'aigrader-stats-content',
        ]);
        echo html_writer::tag(
            'span',
            '<i class="fa-regular fa-clock" aria-hidden="true"></i> '
            . get_string('grading_time_stats', 'quiz_aigrader'),
            ['class' => 'aigrader-stats-title']
        );
        echo html_writer::tag('span', '', ['class' => 'aigrader-collapse-icon']);
        echo html_writer::end_div();

        // Content (collapsible).
        echo html_writer::start_div('aigrader-stats-content', ['id' => 'aigrader-stats-content']);

        // Filters row.
        echo html_writer::start_div('aigrader-stats-filters');

        // Course filter.
        echo html_writer::start_div('aigrader-filter-group');
        echo \quiz_aigrader\local\mds::select(
            'aigrader-filter-course',
            get_string('filter_course', 'quiz_aigrader'),
            ['0' => get_string('all_courses', 'quiz_aigrader')],
            '',
            ['class' => 'aigrader-filter-select']
        );
        echo html_writer::end_div();

        // Grader filter.
        echo html_writer::start_div('aigrader-filter-group');
        echo \quiz_aigrader\local\mds::select(
            'aigrader-filter-grader',
            get_string('filter_grader', 'quiz_aigrader'),
            ['0' => get_string('all_graders', 'quiz_aigrader')],
            '',
            ['class' => 'aigrader-filter-select']
        );
        echo html_writer::end_div();

        // Date from filter.
        echo html_writer::start_div('aigrader-filter-group');
        echo \quiz_aigrader\local\mds::input(
            'aigrader-filter-datefrom',
            get_string('filter_date_from', 'quiz_aigrader'),
            ['type' => 'date', 'class' => 'aigrader-filter-input']
        );
        echo html_writer::end_div();

        // Date to filter.
        echo html_writer::start_div('aigrader-filter-group');
        echo \quiz_aigrader\local\mds::input(
            'aigrader-filter-dateto',
            get_string('filter_date_to', 'quiz_aigrader'),
            ['type' => 'date', 'class' => 'aigrader-filter-input']
        );
        echo html_writer::end_div();

        // Apply button.
        echo html_writer::tag('button', get_string('apply_filters', 'quiz_aigrader'), [
            'id' => 'aigrader-stats-apply',
            'type' => 'button',
            'class' => 'mds-btn btn btn-primary mds-btn--size-md aigrader-btn aigrader-btn-primary',
        ]);

        echo html_writer::end_div();

        // Stats summary cards.
        echo html_writer::start_div('aigrader-stats-summary');

        echo html_writer::start_div('aigrader-stat-card');
        echo html_writer::tag(
            'div',
            get_string('total_essays_graded', 'quiz_aigrader'),
            ['class' => 'aigrader-stat-label']
        );
        echo html_writer::tag('div', '&mdash;', ['id' => 'aigrader-stat-essays', 'class' => 'aigrader-stat-value']);
        echo html_writer::end_div();

        echo html_writer::start_div('aigrader-stat-card');
        echo html_writer::tag(
            'div',
            get_string('total_grading_time', 'quiz_aigrader'),
            ['class' => 'aigrader-stat-label']
        );
        echo html_writer::tag('div', '&mdash;', ['id' => 'aigrader-stat-time', 'class' => 'aigrader-stat-value']);
        echo html_writer::end_div();

        echo html_writer::start_div('aigrader-stat-card');
        echo html_writer::tag(
            'div',
            get_string('avg_time_per_essay', 'quiz_aigrader'),
            ['class' => 'aigrader-stat-label']
        );
        echo html_writer::tag('div', '&mdash;', ['id' => 'aigrader-stat-avg', 'class' => 'aigrader-stat-value']);
        echo html_writer::end_div();

        echo html_writer::start_div('aigrader-stat-card');
        echo html_writer::tag(
            'div',
            get_string('total_student_time', 'quiz_aigrader'),
            ['class' => 'aigrader-stat-label']
        );
        echo html_writer::tag(
            'div',
            '&mdash;',
            ['id' => 'aigrader-stat-student-time', 'class' => 'aigrader-stat-value']
        );
        echo html_writer::end_div();

        echo html_writer::end_div();

        // Grader breakdown table.
        echo html_writer::start_div('aigrader-stats-table-wrapper');
        echo html_writer::tag(
            'table',
            '<thead><tr><th>' . get_string('grader', 'quiz_aigrader') . '</th>'
            . '<th>' . get_string('essays', 'quiz_aigrader') . '</th>'
            . '<th>' . get_string('time_spent', 'quiz_aigrader') . '</th>'
            . '<th>' . get_string('avg_per_essay', 'quiz_aigrader') . '</th></tr></thead>'
            . '<tbody id="aigrader-stats-tbody"></tbody>',
            ['class' => 'aigrader-stats-table', 'id' => 'aigrader-stats-table']
        );
        echo html_writer::end_div();

        echo html_writer::end_div();
        echo html_writer::end_div();
    }

    /**
     * Read the date filter values out of the current request.
     *
     * Kept separate from resolve_date_filter() so that the filter logic can be exercised
     * with plain values rather than request state.
     *
     * @return array The submitted filter values, keyed by parameter name.
     */
    private function read_filter_request(): array {
        return [
            'aigfilter' => optional_param('aigfilter', 0, PARAM_INT),
            'aigclearfilter' => optional_param('aigclearfilter', 0, PARAM_INT),
            'datefrom' => optional_param('datefrom', '', PARAM_TEXT),
            'dateto' => optional_param('dateto', '', PARAM_TEXT),
            // phpcs:ignore moodle.Commenting.InlineComment.NotCapital -- the release gate reads a leading marker.
            'sesskey' => optional_param('sesskey', '', PARAM_RAW), // pipeline-ignore: PARAM_RAW - sesskey token.
        ];
    }

    /**
     * Resolve the submission date range the essay list should be restricted to.
     *
     * The range is taken from the request when the filter form has been submitted, and
     * from the user's saved preference otherwise, so a marker's chosen view survives
     * navigating away and coming back. Submitting the form stores the new range; the
     * clear button removes it. Dates are entered as YYYY-MM-DD in the user's own
     * timezone and stored as timestamps covering whole days.
     *
     * The preference is held per course module, so a range chosen while marking one quiz
     * is never silently applied to a different one. Storing or clearing it changes user
     * state, so both paths require a valid sesskey; without one the request is treated as
     * read-only and the saved range is returned unchanged.
     *
     * @param stdClass $cm The course module record, used to scope the saved preference.
     * @param array|null $request The submitted filter values, read from the request when null.
     *      Supplying them explicitly keeps the logic testable without request state.
     * @return array Two elements: the from timestamp and the to timestamp, 0 when unset.
     */
    private function resolve_date_filter($cm, ?array $request = null) {
        if ($request === null) {
            $request = $this->read_filter_request();
        }

        $applied = (int) ($request['aigfilter'] ?? 0);
        $clear = (int) ($request['aigclearfilter'] ?? 0);
        $submittedkey = (string) ($request['sesskey'] ?? '');

        $frompref = 'quiz_aigrader_datefrom_' . $cm->id;
        $topref = 'quiz_aigrader_dateto_' . $cm->id;

        $saved = [
            (int) get_user_preferences($frompref, 0),
            (int) get_user_preferences($topref, 0),
        ];

        // Writing a preference is a state change, so never act on a request that could
        // have been made on the user's behalf by a third-party page. A missing key means
        // the request is treated as read-only: confirm_sesskey() is deliberately not asked
        // to validate a missing key, because it raises an exception rather than returning
        // false, and a forged link should quietly do nothing rather than show an error.
        if (($applied || $clear) && ($submittedkey === '' || !confirm_sesskey($submittedkey))) {
            return $saved;
        }

        if ($clear) {
            unset_user_preference($frompref);
            unset_user_preference($topref);
            return [0, 0];
        }

        if ($applied) {
            $fromtext = trim((string) ($request['datefrom'] ?? ''));
            $totext = trim((string) ($request['dateto'] ?? ''));

            // Discard anything malformed before comparing, so an invalid value in one field
            // can never displace the valid value in the other when the pair is swapped.
            if (!$this->is_filter_date($fromtext)) {
                $fromtext = '';
            }
            if (!$this->is_filter_date($totext)) {
                $totext = '';
            }

            // An inverted range is almost always a typo. Swap the dates before converting
            // them, so each still gets the right end of its day rather than a range that is
            // off by one day at both ends.
            if ($fromtext !== '' && $totext !== '' && strcmp($fromtext, $totext) > 0) {
                [$fromtext, $totext] = [$totext, $fromtext];
            }

            $datefrom = $this->parse_filter_date($fromtext, false);
            $dateto = $this->parse_filter_date($totext, true);

            set_user_preference($frompref, $datefrom);
            set_user_preference($topref, $dateto);

            return [$datefrom, $dateto];
        }

        return $saved;
    }

    /**
     * Whether a submitted value is a well formed YYYY-MM-DD calendar date.
     *
     * @param string $value The submitted value.
     * @return bool True when the value names a real date.
     */
    private function is_filter_date($value) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $matches)) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    /**
     * Convert a YYYY-MM-DD value from the filter form into a timestamp.
     *
     * @param string $value The submitted date, empty when the field was left blank.
     * @param bool $endofday Whether to return the last second of the day rather than the first.
     * @return int The timestamp, or 0 when the value was blank or not a valid date.
     */
    private function parse_filter_date($value, $endofday) {
        $value = trim($value);
        if (!$this->is_filter_date($value)) {
            return 0;
        }

        preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches);
        [, $year, $month, $day] = $matches;

        if ($endofday) {
            return make_timestamp((int) $year, (int) $month, (int) $day, 23, 59, 59);
        }

        return make_timestamp((int) $year, (int) $month, (int) $day, 0, 0, 0);
    }

    /**
     * Format a timestamp as a strict YYYY-MM-DD date in the viewing user's timezone.
     *
     * userdate() is not usable here: its '%Y-%m-%d' output drops the leading zero from
     * single-digit days, producing values such as "2026-01-1". A date input rejects that
     * as invalid and renders itself empty, which would show a marker a blank filter while
     * the filter was still being applied.
     *
     * @param int $timestamp The timestamp to format.
     * @return string The date as YYYY-MM-DD, or an empty string when the timestamp is unset.
     */
    private function format_filter_date($timestamp) {
        if (empty($timestamp)) {
            return '';
        }

        $date = new DateTime('now', core_date::get_user_timezone_object());
        $date->setTimestamp((int) $timestamp);

        return $date->format('Y-m-d');
    }

    /**
     * Filter bar holding the group menu and the submission date range.
     *
     * The group menu is Moodle's standard one, which only ever offers the groups the
     * current user is allowed to see and handles submitting the change itself. It is
     * omitted when the activity is not in a group mode.
     *
     * @param stdClass $cm The course module record.
     * @param int $groupmode One of NOGROUPS, SEPARATEGROUPS or VISIBLEGROUPS.
     * @param int $datefrom Start of the active date range, 0 when unset.
     * @param int $dateto End of the active date range, 0 when unset.
     * @return void
     */
    private function render_filter_bar($cm, $groupmode, $datefrom, $dateto) {
        global $PAGE;

        echo html_writer::start_div('aigrader-group-filter-bar');
        echo html_writer::start_div('aigrader-group-filter-inner ag-flex-center ag-flex-wrap ag-gap-md');

        if ($groupmode) {
            $groupurl = new moodle_url($PAGE->url);
            $groupurl->remove_params('group', 'aigfilter', 'aigclearfilter', 'datefrom', 'dateto');
            groups_print_activity_menu($cm, $groupurl->out(false));
        }

        $this->render_date_filter($datefrom, $dateto);

        echo html_writer::end_div();
        echo html_writer::end_div();
    }

    /**
     * The submission date range form.
     *
     * @param int $datefrom Start of the active date range, 0 when unset.
     * @param int $dateto End of the active date range, 0 when unset.
     * @return void
     */
    private function render_date_filter($datefrom, $dateto) {
        global $PAGE;

        $formurl = new moodle_url($PAGE->url);
        $formurl->remove_params('aigfilter', 'aigclearfilter', 'datefrom', 'dateto');

        echo html_writer::start_tag('form', [
            'method' => 'get',
            'action' => $formurl->out_omit_querystring(),
            'class' => 'aigrader-date-filter',
            'aria-label' => get_string('filter_form_label', 'quiz_aigrader'),
        ]);

        $params = $formurl->params();

        // The report only resolves when it knows which report to show. $PAGE->url normally
        // carries it, but do not depend on that: emit it explicitly if it is missing.
        if (!isset($params['mode'])) {
            $params['mode'] = 'aigrader';
        }

        $params['aigfilter'] = 1;
        $params['sesskey'] = sesskey();

        foreach ($params as $name => $value) {
            echo html_writer::empty_tag('input', [
                'type' => 'hidden',
                'name' => $name,
                'value' => $value,
            ]);
        }

        echo \quiz_aigrader\local\mds::input(
            'aigrader-datefrom',
            get_string('filter_submitted_from', 'quiz_aigrader'),
            [
                'type' => 'date',
                'name' => 'datefrom',
                'class' => 'aigrader-date-filter-input',
                'value' => $this->format_filter_date($datefrom),
            ]
        );

        echo \quiz_aigrader\local\mds::input(
            'aigrader-dateto',
            get_string('filter_submitted_to', 'quiz_aigrader'),
            [
                'type' => 'date',
                'name' => 'dateto',
                'class' => 'aigrader-date-filter-input',
                'value' => $this->format_filter_date($dateto),
            ]
        );

        echo html_writer::empty_tag('input', [
            'type' => 'submit',
            'class' => 'mds-btn btn btn-secondary mds-btn--size-md aigrader-date-filter-apply',
            'value' => get_string('filter_apply', 'quiz_aigrader'),
        ]);

        if ($datefrom || $dateto) {
            $clearurl = new moodle_url($formurl, ['aigclearfilter' => 1, 'sesskey' => sesskey()]);
            echo html_writer::link($clearurl, get_string('filter_clear', 'quiz_aigrader'), [
                'class' => 'aigrader-date-filter-clear',
            ]);
        }

        echo html_writer::end_tag('form');

        if ($datefrom || $dateto) {
            // An MDS info alert without a title: it says what the queue shows, nothing to act on.
            echo html_writer::div(
                '<span class="mds-alert-icon-wrap" aria-hidden="true"><span class="mds-alert-icon">'
                . '<i class="fa-solid fa-circle-info"></i></span></span>'
                . '<div class="mds-alert-content"><div class="mds-alert-text" role="status">'
                . html_writer::tag(
                    'p',
                    get_string('filter_saved_notice', 'quiz_aigrader', $this->describe_date_filter($datefrom, $dateto)),
                    ['class' => 'mds-alert-message']
                )
                . '</div></div>',
                'aigrader-date-filter-notice mds-alert alert mds-alert--info alert-info mds-alert--no-title'
            );
        }
    }

    /**
     * Human readable description of the active date range.
     *
     * @param int $datefrom Start of the range, 0 when unset.
     * @param int $dateto End of the range, 0 when unset.
     * @return string The description, already formatted in the user's timezone.
     */
    private function describe_date_filter($datefrom, $dateto) {
        $format = get_string('strftimedaydate', 'langconfig');

        if ($datefrom && $dateto) {
            return get_string('filter_range_between', 'quiz_aigrader', (object) [
                'from' => userdate($datefrom, $format),
                'to' => userdate($dateto, $format),
            ]);
        }

        if ($datefrom) {
            return get_string('filter_range_from', 'quiz_aigrader', userdate($datefrom, $format));
        }

        return get_string('filter_range_to', 'quiz_aigrader', userdate($dateto, $format));
    }

    /**
     * Action buttons: refresh, grade all and search.
     *
     * @return void
     */
    private function render_action_buttons() {
        global $PAGE;
        echo html_writer::start_div('aigrader-actions ag-flex-center ag-flex-wrap ag-gap-md');

        // How the queue is ordered: a learner at a time, or a question at a time.
        $meta = $this->queuemeta;
        $groupby = $meta['groupby']
            ?? \quiz_aigrader\local\queue::grouping(optional_param('groupby', '', PARAM_ALPHA));
        $groupurl = new moodle_url($PAGE->url);
        $groupurl->remove_params('groupby', 'qslot', 'page');
        echo html_writer::start_div('aigrader-groupby ag-flex-center ag-gap-sm');
        echo html_writer::tag('label', get_string('groupby', 'quiz_aigrader'), [
            'for' => 'aigrader-groupby',
            'class' => 'aigrader-groupby-label',
        ]);
        echo html_writer::select(
            [
                \quiz_aigrader\local\queue::BY_STUDENT => get_string('groupby_student', 'quiz_aigrader'),
                \quiz_aigrader\local\queue::BY_QUESTION => get_string('groupby_question', 'quiz_aigrader'),
            ],
            'groupby',
            $groupby,
            false,
            [
                'id' => 'aigrader-groupby',
                'class' => \quiz_aigrader\local\design::select_class(true) . ' aigrader-groupby-select',
                'data-url' => $groupurl->out(false),
            ]
        );
        echo html_writer::end_div();

        // On the site's own AI there are no credits to refresh.
        if (!\quiz_aigrader\local\byok::enabled()) {
            echo html_writer::tag(
                'button',
                '<svg class="ag-icon-sm ag-icon-fixed" xmlns="http://www.w3.org/2000/svg" width="16" height="16"'
                . ' stroke="currentColor" fill="none" stroke-width="2" viewBox="0 0 24 24">'
                . '<polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/>'
                . '<path d="M3.5 9A9 9 0 0 1 18.4 5L23 10M1 14l4.6 4.4A9 9 0 0 0 20.5 15"/></svg> '
                . get_string('refresh_credits', 'quiz_aigrader'),
                [
                    'id' => 'aigrader-refresh-btn',
                    'type' => 'button',
                    'class' => 'mds-btn btn btn-secondary mds-btn--size-md aigrader-btn aigrader-btn-secondary ag-btn-base',
                ]
            );
        }

        echo html_writer::tag(
            'button',
            '<i class="fa-solid fa-bolt ag-icon-sm" aria-hidden="true"></i> '
            . get_string('grade_all', 'quiz_aigrader')
            . ' <span id="aigrader-essay-count"'
            . ' class="mds-badge mds-badge--pill mds-badge--secondary aigrader-count-badge">0</span>',
            [
                'id' => 'aigrader-gradeall-btn',
                'type' => 'button',
                'title' => get_string('grade_all_hint', 'quiz_aigrader'),
                'class' => 'mds-btn btn btn-primary mds-btn--size-md aigrader-btn aigrader-btn-primary ag-btn-base ag-btn-primary',
            ]
        );

        // Approve every answer that has a suggestion and is ready to approve, in one go. The
        // count is the graded answers still waiting; the button stays disabled until there are any.
        echo html_writer::tag(
            'button',
            '<i class="fa-solid fa-check-double ag-icon-sm" aria-hidden="true"></i> '
            . get_string('approve_all', 'quiz_aigrader')
            . ' <span id="aigrader-approveall-count"'
            . ' class="mds-badge mds-badge--pill mds-badge--secondary aigrader-count-badge">0</span>',
            [
                'id' => 'aigrader-approveall-btn',
                'type' => 'button',
                'disabled' => 'disabled',
                'title' => get_string('approve_all_hint', 'quiz_aigrader'),
                'class' => 'mds-btn btn btn-ghost mds-btn--size-md aigrader-btn aigrader-approveall-btn ag-btn-base',
            ]
        );

        // Search box.
        // MDS Input, composed as a search field. The label is for screen readers: the
        // placeholder is an example, never the label.
        echo html_writer::start_div('mds-input mds-search-input aigrader-search-wrapper');
        echo html_writer::div(
            html_writer::tag(
                'label',
                get_string('search_student', 'quiz_aigrader'),
                ['class' => 'mds-input-label aigrader-sr-only', 'for' => 'aigrader-search']
            ),
            'mds-input-label-row'
        );
        echo html_writer::start_div('mds-input-field-wrapper');
        echo '<svg class="aigrader-search-icon ag-icon-sm ag-icon-fixed" xmlns="http://www.w3.org/2000/svg"'
            . ' width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"'
            . ' viewBox="0 0 24 24" aria-hidden="true">'
            . '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>';
        echo html_writer::empty_tag('input', [
            'type' => 'search',
            'id' => 'aigrader-search',
            'class' => 'mds-input-field aigrader-search-input',
            'placeholder' => get_string('search_student', 'quiz_aigrader'),
            'value' => optional_param('search', '', PARAM_TEXT),
            'title' => get_string('search_hint', 'quiz_aigrader'),
            'aria-label' => get_string('search_student', 'quiz_aigrader'),
        ]);
        echo html_writer::end_div();
        echo html_writer::end_div();

        echo html_writer::end_div();
    }

    /**
     * Check whether the Essay Guard plagiarism plugin is installed and usable.
     *
     * @return bool True when the Essay Guard analyser API is available.
     */
    private function essayguard_available() {
        global $DB;

        $analyser = '\plagiarism_essayguard\local\service\analyser';

        return class_exists($analyser)
            && method_exists($analyser, 'risk_level')
            && $DB->get_manager()->table_exists('plagiarism_essayguard_sc');
    }

    /**
     * Build and render the table of essay responses.
     *
     * Only loads essays that need grading (using Moodle's question_attempt_steps state).
     * When $groupid > 0 the results are restricted to members of that group only, and when
     * $forcegroupjoin is true the group restriction is always applied so that essays from
     * other groups can never be returned.
     *
     * @param stdClass $quiz The quiz record.
     * @param stdClass $cm The course module record.
     * @param context $context The module context, used for formatting names.
     * @param int $groupid Group to restrict to, 0 for all groups.
     * @param bool $forcegroupjoin Whether the group restriction is mandatory.
     * @param int $datefrom Only include attempts submitted on or after this timestamp, 0 for no limit.
     * @param int $dateto Only include attempts submitted on or before this timestamp, 0 for no limit.
     * @return void
     */
    private function render_essay_table(
        $quiz,
        $cm,
        $context,
        $groupid = 0,
        $forcegroupjoin = false,
        $datefrom = 0,
        $dateto = 0
    ) {
        global $DB, $OUTPUT;

        // Separate groups without accessallgroups and no group membership means nothing is visible.
        if ($forcegroupjoin && $groupid <= 0) {
            $this->render_empty_state($datefrom, $dateto);
            return;
        }

        // RC6 fix: replace correlated subquery with LEFT JOIN anti-pattern.
        // RC4 fix: pull questiontext and maxmark directly from the joined tables so we
        // never need to call question_engine::load_questions_usage_by_activity().
        //
        // Group filter: when groupid > 0, add a JOIN to {groups_members} so only
        // students in the selected group are returned.
        $groupjoin = '';
        $sqlparams = ['quizid' => $quiz->id];
        if ($groupid > 0) {
            $groupjoin = 'JOIN {groups_members} agm ON agm.userid = qza.userid AND agm.groupid = :groupid';
            $sqlparams['groupid'] = $groupid;
        }

        // Date filter: restrict to attempts submitted inside the chosen range.
        $datewhere = '';
        if ($datefrom > 0) {
            $datewhere .= ' AND qza.timefinish >= :datefrom';
            $sqlparams['datefrom'] = $datefrom;
        }
        if ($dateto > 0) {
            $datewhere .= ' AND qza.timefinish <= :dateto';
            $sqlparams['dateto'] = $dateto;
        }

        $rowkey = $DB->sql_concat("qza.uniqueid", "'-'", "qat.slot");

        $sql = "SELECT
                    $rowkey as rowkey,
                    qza.uniqueid AS qubaid,
                    qat.slot,
                    qza.userid,
                    qza.attempt AS attemptno,
                    qat.id as questionattemptid,
                    q.id AS questionid,
                    q.questiontext,
                    qat.maxmark
                FROM {quiz_attempts} qza
                JOIN {question_usages} qu ON qu.id = qza.uniqueid
                JOIN {question_attempts} qat ON qat.questionusageid = qu.id
                JOIN {question} q ON q.id = qat.questionid
                JOIN {question_attempt_steps} qas
                    ON qas.questionattemptid = qat.id
                   AND qas.state = 'needsgrading'
                $groupjoin
                WHERE qza.quiz = :quizid
                  AND qza.state = 'finished'
                  AND q.qtype = 'essay'
                  AND NOT EXISTS (
                          SELECT 1
                            FROM {question_attempt_steps} qas_later
                           WHERE qas_later.questionattemptid = qat.id
                             AND qas_later.sequencenumber > qas.sequencenumber
                      )
                  $datewhere
                ORDER BY qza.userid, qat.slot";

        $needsgrading = $DB->get_records_sql($sql, $sqlparams);

        if (empty($needsgrading)) {
            $this->render_empty_state($datefrom, $dateto);
            return;
        }

        // Email addresses appear only where the site's identity fields include them and the
        // assessor may see identity fields in this context.
        $showemail = in_array('email', \core_user\fields::get_identity_fields($context), true);

        // RC5 fix: bulk-load users in one query instead of one get_user() call per student.
        $userids = array_unique(array_column(array_values($needsgrading), 'userid'));
        $users = $DB->get_records_list(
            'user',
            'id',
            $userids,
            '',
            'id,email,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename'
        );

        // Pre-load Essay Guard risk scores for all students in this activity.
        // Only runs if the Essay Guard plugin (plagiarism_essayguard) is installed and
        // exposes the analyser API we rely on. One query for all students, de-duplicated
        // to the most recent record per user.
        $essayguardscores = [];
        $essayguardavailable = $this->essayguard_available();
        if (!empty($userids) && $essayguardavailable) {
            [$insql, $egparams] = $DB->get_in_or_equal(array_values($userids), SQL_PARAMS_NAMED);
            $egparams['cmid'] = $cm->id;
            $egrecords = $DB->get_records_sql(
                "SELECT * FROM {plagiarism_essayguard_sc}
                  WHERE userid $insql AND cmid = :cmid
               ORDER BY timemodified DESC",
                $egparams
            );
            foreach ($egrecords as $sc) {
                if (!isset($essayguardscores[$sc->userid])) {
                    $essayguardscores[$sc->userid] = $sc;
                }
            }
        }

        // RC4 fix: bulk-load answer text for every question attempt in ONE query.
        // This completely replaces the previous N+1 loop that called
        // question_engine::load_questions_usage_by_activity() once per student attempt.
        // For essay questions the student answer lives in question_attempt_step_data
        // with name='answer'. We fetch all rows for our attempts, ordered DESC so the
        // most recent submission is first, then keep only the first per questionattemptid.
        $qatids = array_column(array_values($needsgrading), 'questionattemptid');
        $answersbyqatid = [];
        if (!empty($qatids)) {
            [$qatinsql, $qatparams] = $DB->get_in_or_equal($qatids, SQL_PARAMS_NAMED);
            $answerrows = $DB->get_records_sql(
                "SELECT qasd.id, qas.questionattemptid, qasd.value AS rawanswer, qas.sequencenumber
                   FROM {question_attempt_steps} qas
                   JOIN {question_attempt_step_data} qasd
                     ON qasd.attemptstepid = qas.id AND qasd.name = 'answer'
                  WHERE qas.questionattemptid $qatinsql
                  ORDER BY qas.sequencenumber DESC",
                $qatparams
            );
            foreach ($answerrows as $ar) {
                if (!isset($answersbyqatid[$ar->questionattemptid])) {
                    $answersbyqatid[$ar->questionattemptid] = $ar->rawanswer;
                }
            }
        }

        // Attachment-bearing responses.
        //
        // An essay set to "attachments only", or one where the learner wrote nothing and
        // uploaded a document, has no 'answer' step data row at all. Until 4.4.0 those rows
        // were dropped by the empty-answer test below, so the assessor was shown "All essays
        // have been graded" while that learner's work sat unmarked and unnoticed - the exact
        // failure the empty state was written to prevent. VET assessments routinely require
        // an uploaded workplace document, so this was not an edge case.
        $attachmentsbyqatid = [];
        if (!empty($qatids)) {
            [$attinsql, $attparams] = $DB->get_in_or_equal($qatids, SQL_PARAMS_NAMED);
            $attachmentrows = $DB->get_records_sql(
                "SELECT qasd.id, qas.questionattemptid, qasd.value AS attachmentvalue
                   FROM {question_attempt_steps} qas
                   JOIN {question_attempt_step_data} qasd
                     ON qasd.attemptstepid = qas.id AND qasd.name = 'attachments'
                  WHERE qas.questionattemptid $attinsql
                  ORDER BY qas.sequencenumber DESC",
                $attparams
            );
            foreach ($attachmentrows as $at) {
                if (
                    !isset($attachmentsbyqatid[$at->questionattemptid])
                        && trim((string)$at->attachmentvalue) !== ''
                ) {
                    $attachmentsbyqatid[$at->questionattemptid] = true;
                }
            }
        }

        $rows = [];
        // One entry per question in the queue, for the marking criteria check.
        $criteriaquestions = [];

        foreach ($needsgrading as $record) {
            $rawanswer = $answersbyqatid[$record->questionattemptid] ?? '';
            $hasattachments = !empty($attachmentsbyqatid[$record->questionattemptid]);
            // Skip only a response that is genuinely empty. One with attachments is listed
            // so the assessor can see and mark it, even though the AI cannot read it.
            if (trim(strip_tags($rawanswer)) === '' && !$hasattachments) {
                continue;
            }

            $user = $users[$record->userid] ?? null;
            if (!$user) {
                continue;
            }

            $cleananswer = trim(strip_tags($rawanswer));
            $questiontext = $record->questiontext;

            // One entry per question and mark; the question's fields are fetched once below.
            $checkkey = $record->questionid . '-' . format_float((float)$record->maxmark, 2);
            if (!isset($criteriaquestions[$checkkey])) {
                $criteriaquestions[$checkkey] = [
                    'questionid' => (int)$record->questionid,
                    'slot' => (int)$record->slot,
                    'maxmark' => (float)$record->maxmark,
                ];
            }

            $rows[] = [
                'rowid'        => $record->qubaid . '-' . $record->slot,
                'questionid'   => (int)$record->questionid,
                'userid'       => $record->userid,
                // Plain text here and escaped once with s() where it is printed. Passing it
                // through format_string() as well escaped it twice, so "Smith & Jones"
                // showed as "Smith &amp; Jones".
                'fullname'     => fullname($user),
                // Only where the site shows email addresses to this assessor: the user
                // identity setting and moodle/site:viewuseridentity, as on core reports.
                'email'        => $showemail ? $user->email : '',
                'questionnum'  => 'Q' . $record->slot,
                'questiontext' => $this->truncate($questiontext),
                'questionfull' => strip_tags($questiontext),
                // The question with its line breaks, for the marking card. Criteria are often
                // written into the question text, and with the tags stripped they ran
                // together: "safety.Marking Criteria (2 marks total)1 mark: ...".
                'questiondisplay' => format_text(
                    strip_tags($questiontext, '<p><br><div><ul><ol><li><strong><b><em><i><u><sup><sub><span>'
                        . '<table><thead><tbody><tr><td><th>'),
                    FORMAT_HTML,
                    ['context' => $context]
                ),
                'truncated'    => $this->truncate($rawanswer),
                'full'         => $cleananswer,
                'rawanswer'    => $rawanswer,
                'qubaid'       => $record->qubaid,
                'questionattemptid' => (int)$record->questionattemptid,
                'attemptno'    => (int)$record->attemptno,
                'slot'         => $record->slot,
                'cmid'         => $cm->id,
                'maxmark'      => $record->maxmark,
                // Marked so the row can say plainly that AI grading is unavailable and the
                // response must be read and marked by hand.
                'hasattachments'  => $hasattachments,
                'attachmentonly'  => $hasattachments && $cleananswer === '',
            ];
        }

        if (empty($rows)) {
            $this->render_empty_state($datefrom, $dateto);
            return;
        }

        // A learner at a time, or a question at a time.
        $groupby = \quiz_aigrader\local\queue::grouping(optional_param('groupby', '', PARAM_ALPHA));
        // Inside each group: by name, or from the highest suggested mark down for moderation.
        $order = \quiz_aigrader\local\queue::order(optional_param('order', '', PARAM_ALPHA));
        $suggestedmarks = $order === \quiz_aigrader\local\queue::ORDER_MARK
            ? \quiz_aigrader\local\pending::marks((int)$quiz->id) : [];
        $rows = \quiz_aigrader\local\queue::sort($rows, $groupby, $order, $suggestedmarks);

        // How many answers wait on each essay question, before any search narrows the queue,
        // so the question row always reports the whole queue.
        $essayslots = $DB->get_fieldset_sql(
            "SELECT DISTINCT qat.slot
               FROM {quiz_attempts} qza
               JOIN {question_attempts} qat ON qat.questionusageid = qza.uniqueid
               JOIN {question} q ON q.id = qat.questionid
              WHERE qza.quiz = :quizid AND q.qtype = 'essay'",
            ['quizid' => $quiz->id]
        );
        $questioncounts = \quiz_aigrader\local\queue::question_counts($rows, $essayslots);
        $queuetotal = count($rows);
        $questionnumbers = array_column($questioncounts, 'number', 'slot');

        // Search across every page, not only the one on screen: name, question and answer.
        $search = trim(optional_param('search', '', PARAM_TEXT));
        if ($search !== '') {
            $needle = core_text::strtolower($search);
            $rows = array_values(array_filter($rows, function ($r) use ($needle) {
                return strpos(core_text::strtolower($r['fullname']), $needle) !== false
                    || strpos(core_text::strtolower($r['questionfull']), $needle) !== false
                    || strpos(core_text::strtolower($r['full']), $needle) !== false;
            }));
        }

        // One question only, when the grader chose it from the question row.
        $qslot = optional_param('qslot', 0, PARAM_INT);
        $rows = \quiz_aigrader\local\queue::only_question($rows, $qslot);

        $pageurl = new moodle_url(qualified_me());
        $pageurl->remove_params('page');
        $openall = \quiz_aigrader\local\queue::open_all(optional_param('openall', '', PARAM_ALPHANUM));

        // Suggestions already made for this view, kept until approved, and the answers that
        // still need one, across every page: Grade all works through all of them.
        $pendingsuggestions = \quiz_aigrader\local\pending::for_rows((int)$quiz->id, $rows);
        $needsuggestion = [];
        foreach ($rows as $r) {
            if (empty($r['attachmentonly']) && !isset($pendingsuggestions[$r['rowid']])) {
                $needsuggestion[] = ['q' => (int)$r['qubaid'], 's' => (int)$r['slot']];
            }
        }
        // Every answer to each essay question in finished attempts, decided or not, so each
        // question's icon can show how far through it the queue is.
        $questiontotals = [];
        $totalrecords = $DB->get_records_sql(
            "SELECT qat.slot, COUNT(1) AS answers
               FROM {quiz_attempts} qza
               JOIN {question_attempts} qat ON qat.questionusageid = qza.uniqueid
               JOIN {question} q ON q.id = qat.questionid
              WHERE qza.quiz = :quizid AND qza.state = 'finished' AND q.qtype = 'essay'
           GROUP BY qat.slot",
            ['quizid' => $quiz->id]
        );
        foreach ($totalrecords as $t) {
            $questiontotals[(int)$t->slot] = (int)$t->answers;
        }
        $this->queuemeta = [
            'totals' => $questiontotals,
            'order' => $order,
            'needsuggestion' => $needsuggestion,
            'groupby' => $groupby,
            'openall' => $openall,
            'counts' => $questioncounts,
            'qslot' => $qslot,
            'total' => $queuetotal,
            'shown' => count($rows),
            'search' => $search,
            'learner' => $search !== '' ? \quiz_aigrader\local\queue::one_learner($rows) : null,
            'url' => $pageurl,
        ];
        $pageurl->remove_params('openall');

        // One page of responses at a time. A large cohort sent every response and question
        // at once: 1,000 learners made a 16 MB page that took seconds to arrive and to draw.
        $perpageoptions = [25, 50, 100, 250];
        $perpage = optional_param('perpage', 50, PARAM_INT);
        if (!in_array($perpage, $perpageoptions, true)) {
            $perpage = 50;
        }
        // Carry the page size on every link the queue makes (paging, open all), or the
        // next page quietly went back to 50 a page.
        if ($perpage !== 50) {
            $pageurl->param('perpage', $perpage);
        }
        $total = count($rows);
        $page = max(0, optional_param('page', 0, PARAM_INT));
        if ($page * $perpage >= $total) {
            $page = 0;
        }
        $rows = array_slice($rows, $page * $perpage, $perpage);

        // Queue layout: a compact table, one row per response, each expanding in place to
        // the full marking card. The previous layout rendered every response as an open
        // card, so a quiz with 150 attempts was 150 expanded cards deep and there was no
        // way to scan the cohort. The expanded card is unchanged - it is simply behind a
        // row now - so nothing about how an essay is marked has changed.
        $egcolumn = $essayguardavailable;
        $colcount = $egcolumn ? 7 : 6;

        // The fields the criteria are read from, once per question rather than once per response.
        if ($criteriaquestions) {
            $qids = array_unique(array_column($criteriaquestions, 'questionid'));
            [$qinsql, $qparams] = $DB->get_in_or_equal($qids, SQL_PARAMS_NAMED);
            $fields = $DB->get_records_sql(
                "SELECT q.id, q.questiontext, q.generalfeedback, q.defaultmark, eo.graderinfo,
                        qv.version, qv.questionbankentryid
                   FROM {question} q
              LEFT JOIN {qtype_essay_options} eo ON eo.questionid = q.id
              LEFT JOIN {question_versions} qv ON qv.questionid = q.id
                  WHERE q.id $qinsql",
                $qparams
            );
            foreach ($criteriaquestions as $k => $q) {
                $f = $fields[$q['questionid']] ?? null;
                $criteriaquestions[$k] += [
                    'questiontext' => (string)($f->questiontext ?? ''),
                    'generalfeedback' => (string)($f->generalfeedback ?? ''),
                    'graderinfo' => (string)($f->graderinfo ?? ''),
                    'defaultmark' => (float)($f->defaultmark ?? 0),
                    'version' => (int)($f->version ?? 0),
                    'entryid' => (int)($f->questionbankentryid ?? 0),
                ];
            }
        }
        $criteriaprovenance = $this->render_criteria_check($criteriaquestions, $cm, $context);
        $this->render_quiet_state_notices($context);

        $this->render_queue_paging_summary($pageurl, $search, $page, $perpage, $perpageoptions, $total);

        // The suggestions waiting on this page, for the marking screen to show again, and every
        // answer in this view still without one, for Grade all. JSON_HEX_TAG keeps a learner's
        // "</script>" from closing the tag early.
        $pagesuggestions = [];
        foreach ($rows as $r) {
            if (isset($pendingsuggestions[$r['rowid']])) {
                $pagesuggestions[$r['rowid']] = $pendingsuggestions[$r['rowid']];
            }
        }
        $jsonflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        echo '<script type="application/json" id="aigrader-pending-data">'
            . json_encode((object)$pagesuggestions, $jsonflags) . '</script>';
        echo '<script type="application/json" id="aigrader-needsuggestion-data">'
            . json_encode($needsuggestion, $jsonflags) . '</script>';
        if ($total === 0) {
            echo html_writer::div(
                s(get_string('search_nomatch', 'quiz_aigrader', $search)) . ' '
                    . html_writer::link(new moodle_url($pageurl, ['search' => '']), get_string('search_clear', 'quiz_aigrader')),
                'aigrader-search-nomatch alert alert-info mds-alert'
            );
            return;
        }

        echo '<div class="aigrader-cards">';
        // A region that scrolls must be reachable from the keyboard and must say what it
        // is, or someone who cannot drag it sideways cannot read the columns at all.
        echo html_writer::start_div('aigrader-table-wrapper', [
            'tabindex' => '0',
            'role' => 'group',
            'aria-label' => get_string('queue_region', 'quiz_aigrader'),
        ]);
        // How many answers this view holds, so the page can tell when the last one is approved.
        echo '<table class="aigrader-queue" data-shown="' . (int)($this->queuemeta['shown'] ?? 0) . '">';
        echo '<thead><tr>';
        // The plugin's own visually hidden class. Bootstrap's sr-only is deprecated from
        // Moodle 5.1 and Moodle's accesshide from 6.0 (Behat reports both as deprecated
        // styles), so neither is used; the plugin's stylesheet defines this one.
        echo '<th scope="col" class="aigrader-q-expand">'
            . '<span class="aigrader-sr-only">'
            . get_string('expandrow', 'quiz_aigrader') . '</span></th>';
        // Grouped by learner, each learner's name heads their answers, so the row names the
        // question; grouped by question, the question heads the group, so the row names the learner.
        $bystudent = $groupby !== \quiz_aigrader\local\queue::BY_QUESTION;
        echo '<th scope="col">' . get_string($bystudent ? 'queue_col_question' : 'student', 'quiz_aigrader') . '</th>';
        echo '<th scope="col">' . get_string('responsepreview', 'quiz_aigrader') . '</th>';
        echo '<th scope="col">' . get_string('grade', 'quiz_aigrader') . '</th>';
        echo '<th scope="col">' . get_string('status', 'quiz_aigrader') . '</th>';
        if ($egcolumn) {
            echo '<th scope="col">' . get_string('essayguard_column', 'quiz_aigrader') . '</th>';
        }
        echo '<th scope="col" class="aigrader-q-decision">' . get_string('decision', 'quiz_aigrader') . '</th>';
        echo '</tr></thead>';
        // No outer tbody: each response opens its own below, so one here would nest.

        // How many answers each group has on this page, for its heading.
        $groupkey = function (array $r) use ($bystudent): int {
            return $bystudent ? (int)$r['userid'] : (int)$r['slot'];
        };
        $groupsizes = [];
        foreach ($rows as $r) {
            $k = $groupkey($r);
            $groupsizes[$k] = ($groupsizes[$k] ?? 0) + 1;
        }
        $previousgroup = null;
        // Learners with more than one attempt in the queue: their rows say which attempt.
        $attemptsbyuser = [];
        foreach ($rows as $r) {
            $attemptsbyuser[(int)$r['userid']][(int)$r['qubaid']] = true;
        }

        foreach ($rows as $r) {
            // A heading row each time the learner (or the question) changes.
            $thisgroup = $groupkey($r);
            if ($thisgroup !== $previousgroup) {
                $previousgroup = $thisgroup;
                $qnumber = (int)($questionnumbers[(int)$r['slot']] ?? $r['slot']);
                $heading = $bystudent
                    ? html_writer::span(s($r['fullname']), 'aigrader-group-title', ['title' => $r['email']])
                    : html_writer::span(get_string('question_n', 'quiz_aigrader', $qnumber), 'aigrader-group-title')
                        . ' ' . html_writer::span(s(core_text::substr(trim($r['questionfull']), 0, 90)), 'aigrader-group-sub');
                $n = $groupsizes[$thisgroup];
                $heading .= ' ' . html_writer::span(
                    $n === 1 ? get_string('queue_group_one', 'quiz_aigrader') : get_string('queue_group_many', 'quiz_aigrader', $n),
                    'aigrader-group-count'
                );
                echo '<tbody class="aigrader-group"><tr><th scope="rowgroup" colspan="' . $colcount . '">'
                    . $heading . '</th></tr></tbody>';
            }

            // Look up the Essay Guard score for this student (null if not installed or no data).
            $eg = $essayguardscores[$r['userid']] ?? null;
            // FIX-EG-LEVEL-COMPUTE (v1.2.103): derive the level from the stored score, not the
            // stored risklevel column. The stored column may have been written under old
            // thresholds (e.g. HIGH at 41), causing confusing labels like "HIGH 44/100".
            // analyser::risk_level() is the single source of truth - consistent with
            // student.php and lib.php which already use this approach.
            $egscore = $eg ? (int) round((float) ($eg->riskscore ?? 0) * 100) : 0;
            $egpastes = $eg ? (int) ($eg->paste_events ?? 0) : 0;
            $eglevel = null;
            if ($eg && $essayguardavailable) {
                $eglevel = \plagiarism_essayguard\local\service\analyser::risk_level($egscore);
            }

            // One tbody per response, holding the summary row and the detail row. The
            // class and data attributes stay exactly as they were so the search filter,
            // the bulk grade and the remove-on-approve all keep working untouched.
            echo '<tbody class="aigrader-card" data-rowid="' . s($r['rowid']) . '"'
                . ' data-qubaid="' . s($r['qubaid']) . '" data-slot="' . s($r['slot']) . '"'
                . ' data-studentname="' . s(core_text::strtolower($r['fullname'])) . '"'
                . ' data-questiontext="' . s(core_text::strtolower($r['questionfull'])) . '"'
                . ' data-answer="' . s(core_text::strtolower($r['full'])) . '"'
                // For the bar that follows the open answer: who, and which question of how many.
                . ' data-name="' . s($r['fullname']) . '"'
                . ' data-qnum="' . (int)($questionnumbers[(int)$r['slot']] ?? $r['slot']) . '"'
                . ' data-qtitle="' . s(core_text::substr(trim($r['questionfull']), 0, 70)) . '">';

            // The summary row: one line per response, always visible.
            echo '<tr class="aigrader-qrow">';
            echo '<td class="aigrader-q-expand">';
            echo '<button type="button" class="mds-btn btn btn-ghost'
                . ' aigrader-expand-btn' . ($openall ? ' is-open' : '') . '"'
                . ' aria-expanded="' . ($openall ? 'true' : 'false') . '"'
                . ' aria-controls="detail-' . s($r['rowid']) . '"'
                . ' data-rowid="' . s($r['rowid']) . '">'
                . '<svg class="aigrader-chevron" width="22" height="22" viewBox="0 0 24 24"'
                . ' fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"'
                . ' stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>'
                . '<span class="aigrader-sr-only">' . s($r['fullname']) . '</span>'
                . '</button>';
            echo '</td>';

            if ($bystudent) {
                // The learner is in the heading above; the row says which question this is.
                echo '<td class="aigrader-q-student aigrader-q-question" title="' . s($r['questionfull']) . '">'
                    . html_writer::span(get_string(
                        'question_n',
                        'quiz_aigrader',
                        (int)($questionnumbers[(int)$r['slot']] ?? $r['slot'])
                    ), 'aigrader-q-qnum')
                    . (count($attemptsbyuser[(int)$r['userid']] ?? []) > 1
                        ? ' ' . html_writer::span(
                            get_string('attemptnumber', 'quiz_aigrader', $r['attemptno']),
                            'aigrader-q-attempt mds-badge mds-badge--pill mds-badge--secondary'
                        )
                        : '')
                    . html_writer::span(s(core_text::substr(trim($r['questionfull']), 0, 60)), 'aigrader-q-qtitle')
                    . '</td>';
            } else if (count($attemptsbyuser[(int)$r['userid']] ?? []) > 1) {
                echo '<td class="aigrader-q-student" title="' . s($r['email']) . '">'
                    . s($r['fullname']) . ' '
                    . html_writer::span(
                        get_string('attemptnumber', 'quiz_aigrader', $r['attemptno']),
                        'aigrader-q-attempt mds-badge mds-badge--pill mds-badge--secondary'
                    )
                    . '</td>';
            } else {
                echo '<td class="aigrader-q-student" title="' . s($r['email']) . '">'
                    . s($r['fullname']) . '</td>';
            }

            echo '<td class="aigrader-q-preview">' . s($r['truncated']) . '</td>';

            echo '<td class="aigrader-q-grade">'
                . '<span class="aigrader-grade aigrader-grade-pending" id="grade-'
                . s($r['rowid']) . '">&mdash;</span></td>';

            echo '<td class="aigrader-q-status">'
                . '<span class="mds-badge mds-badge--pill mds-badge--subtle mds-badge--secondary'
                . ' aigrader-status aigrader-status-pending" id="status-'
                . s($r['rowid']) . '">' . get_string('status_pending', 'quiz_aigrader')
                . '</span></td>';

            if ($egcolumn) {
                echo '<td class="aigrader-q-eg">';
                if ($eglevel !== null) {
                    $detailurl = new moodle_url('/plagiarism/essayguard/student.php', [
                        'cmid'   => $r['cmid'],
                        'userid' => $r['userid'],
                    ]);
                    echo '<a href="' . $detailurl->out(false) . '" target="_blank"'
                        . ' class="mds-badge mds-badge--pill mds-badge--has-icon'
                        . ' ' . \quiz_aigrader\local\mds::eg_variant($eglevel)
                        . ' ag-eg-badge ag-eg-badge-' . s($eglevel) . '"'
                        . ' title="Essay Guard: ' . s(ucfirst($eglevel)) . ' (' . $egscore . '/100)">'
                        . '<svg class="aigrader-eg-badge-icon" width="11" height="11" viewBox="0 0 24 24"'
                        . ' fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"'
                        . ' stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>'
                        . s(ucfirst($eglevel)) . ' ' . $egscore
                        . '</a>';
                } else {
                    echo '<span class="mds-badge mds-badge--pill mds-badge--subtle mds-badge--secondary'
                        . ' ag-eg-badge ag-eg-badge-nodata">'
                        . get_string('essayguard_notassessed', 'quiz_aigrader') . '</span>';
                }
                echo '</td>';
            }
            // The decision, without opening the card: grade it, or approve the suggestion.
            echo '<td class="aigrader-q-decision" id="decision-' . s($r['rowid']) . '">';
            if (empty($r['attachmentonly'])) {
                echo '<button type="button" class="mds-btn btn btn-outline-secondary mds-btn--size-sm'
                    . ' aigrader-btn aigrader-decision-grade" data-id="' . s($r['rowid']) . '">'
                    . '<i class="fa-solid fa-wand-magic-sparkles ag-icon-sm" aria-hidden="true"></i> '
                    . get_string('ai_grade', 'quiz_aigrader')
                    . '<span class="aigrader-sr-only"> ' . s($r['fullname']) . '</span></button>';
            }
            echo '</td>';
            echo '</tr>';

            // The detail row: the marking card, revealed when the assessor expands.
            echo '<tr class="aigrader-qdetail" id="detail-' . s($r['rowid']) . '"' . ($openall ? '' : ' hidden') . '>';
            echo '<td colspan="' . $colcount . '">';

            // Student header.
            echo '<div class="aigrader-card-header ag-flex-between ag-flex-wrap ag-gap-sm">';
            echo '<div class="aigrader-student-inline ag-flex-center ag-gap-sm">';
            echo '<span class="aigrader-card-title" title="' . s($r['email']) . '">'
                . s($r['fullname']) . ' &middot; '
                . get_string('essay_question_n', 'quiz_aigrader', $r['slot']) . '</span>';

            // Where this question's criteria came from. An assessor approves every mark, so
            // they are told plainly whether the breakdown follows a scheme a person approved
            // or a reading of the question's own marking guide.
            $provkey = (int)($r['questionid'] ?? 0) . '-'
                . \quiz_aigrader\local\criteria::fmt((float)$r['maxmark']);
            if (!empty($criteriaprovenance[$provkey])) {
                $prov = $criteriaprovenance[$provkey];
                echo '<span class="aigrader-provenance aigrader-provenance-' . s($prov['kind']) . '">'
                    . s($prov['text']) . '</span>';
            }

            // Essay Guard inline badge - only if data exists.
            if ($eglevel !== null) {
                $detailurl = new moodle_url('/plagiarism/essayguard/student.php', [
                    'cmid'   => $r['cmid'],
                    'userid' => $r['userid'],
                ]);
                echo '<a href="' . $detailurl->out(false) . '" target="_blank"'
                    . ' class="mds-badge mds-badge--pill mds-badge--has-icon'
                    . ' ' . \quiz_aigrader\local\mds::eg_variant($eglevel)
                    . ' ag-eg-badge ag-eg-badge-' . s($eglevel) . '"'
                    . ' title="Essay Guard: ' . s(ucfirst($eglevel)) . ' (' . $egscore . '/100)">'
                    . '<svg class="aigrader-eg-badge-icon" width="11" height="11" viewBox="0 0 24 24" fill="none"'
                    . ' stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">'
                    . '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>'
                    . s(ucfirst($eglevel))
                    . '</a>';
            }
            echo '</div>';
            // Filled by the grader module once a suggestion arrives; the reference shows the
            // headline figure here, at the top right of the card.
            echo '<span class="aigrader-suggested-slot" id="suggested-' . $r['rowid'] . '"></span>';
            echo '</div>';

            // Essay Guard advisory panel - medium and high get a visible warning.
            if ($eglevel === 'high') {
                $detailurl = new moodle_url('/plagiarism/essayguard/student.php', [
                    'cmid'   => $r['cmid'],
                    'userid' => $r['userid'],
                ]);
                $pastenote = $egpastes > 0
                    ? ' ' . $egpastes . ' paste event' . ($egpastes === 1 ? '' : 's') . ' detected.'
                    : '';
                echo '<div class="ag-eg-advisory ag-eg-advisory-high">'
                    . '<svg class="aigrader-eg-advisory-icon" width="15" height="15" viewBox="0 0 24 24" fill="none"'
                    . ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
                    . '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/>'
                    . '<line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
                    . '<span><strong>Writing integrity alert (High ' . $egscore . '/100).</strong>'
                    . $pastenote
                    . ' This student\'s answer shows high authenticity risk. If you have concerns,'
                    . ' consider overriding the AI grade and leaving a comment asking the student'
                    . ' to rephrase the answer in their own words. &nbsp;'
                    . '<a href="' . $detailurl->out(false) . '" target="_blank" class="aigrader-eg-link">'
                    . 'View Essay Guard detail &rarr;</a>'
                    . '</span>'
                    . '</div>';
            } else if ($eglevel === 'medium') {
                $detailurl = new moodle_url('/plagiarism/essayguard/student.php', [
                    'cmid'   => $r['cmid'],
                    'userid' => $r['userid'],
                ]);
                echo '<div class="ag-eg-advisory ag-eg-advisory-medium">'
                    . '<svg class="aigrader-eg-advisory-icon" width="15" height="15" viewBox="0 0 24 24" fill="none"'
                    . ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
                    . '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>'
                    . '<line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>'
                    . '<span><strong>Writing integrity note (Medium ' . $egscore . '/100).</strong>'
                    . ' Elevated authenticity risk indicators detected. Review before accepting the AI grade. &nbsp;'
                    . '<a href="' . $detailurl->out(false) . '" target="_blank" class="aigrader-eg-link">'
                    . 'View Essay Guard detail &rarr;</a>'
                    . '</span>'
                    . '</div>';
            }

            // Two-column body: the learner's work on the left, the assessment on the right,
            // so the assessor reads the response and the criteria side by side instead of
            // scrolling between them. Collapses to one column on a narrow screen.
            echo '<div class="aigrader-card-body">';
            echo '<div class="aigrader-card-col aigrader-col-response">';

            // Question section.
            echo '<div class="aigrader-card-section aigrader-question-section">';
            echo '<div class="aigrader-section-label">' . get_string('question', 'quiz_aigrader') . '</div>';
            $formattedquestion = $r['questiondisplay'];
            echo '<div class="aigrader-question-text">' . $formattedquestion . '</div>';
            echo '</div>';

            // Answer section.
            echo '<div class="aigrader-card-section aigrader-answer-section">';
            echo '<div class="aigrader-section-label">'
                . get_string('learners_response', 'quiz_aigrader') . '</div>';
            $formattedanswer = $this->format_student_answer(
                $this->answer_with_file_urls($r['rawanswer'], (int)$r['qubaid'], (int)$r['slot'], $context),
                $context
            );
            echo '<div class="aigrader-answer-text" data-raw="' . s($r['rawanswer']) . '">'
                . $formattedanswer . '</div>';
            echo '</div>';

            echo '</div>';

            // Feedback and actions section - all essays are ungraded.
            echo '<div class="aigrader-card-col aigrader-col-feedback">';
            echo '<div class="aigrader-card-section aigrader-feedback-section">';
            echo '<div class="aigrader-initial-actions ag-flex-between ag-flex-wrap ag-gap-md"'
                . ' id="initial-actions-' . $r['rowid'] . '">';
            if (!empty($r['attachmentonly'])) {
                echo '<span class="aigrader-attachment-note">'
                    . get_string('error_attachmentonly', 'quiz_aigrader') . '</span>';
            } else {
                echo '<span class="ag-text-muted">' . get_string('not_yet_graded', 'quiz_aigrader') . '</span>';
            }
            echo '<div class="aigrader-card-actions ag-flex-center ag-gap-md">';
            echo '<span class="aigrader-grade aigrader-grade-pending" id="grade-' . $r['rowid'] . '">&mdash;</span>';
            // An attachment-only response has no text for the AI to read, so the button is
            // not offered at all rather than spending a credit to grade a filename.
            if (empty($r['attachmentonly'])) {
                echo '<button class="mds-btn btn btn-primary mds-btn--size-sm aigrader-btn aigrader-btn-sm'
                    . ' aigrader-btn-success aigrader-grade-btn'
                    . ' ag-btn-base ag-btn-success"
                        data-qubaid="' . $r['qubaid'] . '"
                        data-slot="' . $r['slot'] . '"
                        data-cmid="' . $r['cmid'] . '"
                        data-maxmark="' . $r['maxmark'] . '"
                        data-questiontext="' . s($r['questionfull']) . '">'
                    . get_string('ai_grade', 'quiz_aigrader') . '</button>';
            }
            echo '</div>';
            echo '</div>';
            echo '<div class="aigrader-feedback aigrader-feedback-hidden" id="feedback-' . $r['rowid'] . '"></div>';
            echo '</div>';
            echo '</div>';

            // End card body.
            echo '</div>';

            // End detail row and this response's tbody.
            echo '</td></tr>';
            echo '</tbody>';
        }

        echo '</table>';
        echo html_writer::end_div();
        // End cards container.
        echo '</div>';
        echo $OUTPUT->paging_bar($total, $page, $perpage, $pageurl);
        $this->render_sticky_bar();
    }

    /**
     * The bar that follows the open answer at the foot of the screen.
     *
     * It says whose answer is open and which question it is, and carries the three things a
     * grader does next: edit the feedback, skip to the next answer, or approve and move on.
     * Filled and shown by the grader module whenever an answer is open.
     *
     * @return void
     */
    private function render_sticky_bar() {
        echo html_writer::start_div('aigrader-stickybar', [
            'id' => 'aigrader-stickybar',
            'hidden' => 'hidden',
            'role' => 'region',
            'aria-label' => get_string('stickybar_region', 'quiz_aigrader'),
            'data-qcount' => count($this->queuemeta['counts'] ?? []),
        ]);
        echo html_writer::start_div('aigrader-stickybar-who ag-flex-center ag-gap-sm');
        echo html_writer::span('', 'aigrader-stickybar-avatar', ['aria-hidden' => 'true']);
        echo html_writer::start_div('aigrader-stickybar-text');
        echo html_writer::div('', 'aigrader-stickybar-name');
        echo html_writer::div('', 'aigrader-stickybar-question');
        echo html_writer::end_div();
        echo html_writer::end_div();
        echo html_writer::span(
            '',
            'aigrader-stickybar-suggested mds-badge mds-badge--pill mds-badge--info',
            ['hidden' => 'hidden']
        );
        echo html_writer::span('', 'aigrader-stickybar-position');
        echo html_writer::start_div('aigrader-stickybar-actions ag-flex-center ag-gap-sm');
        echo html_writer::tag(
            'button',
            '<i class="fa-solid fa-pen ag-icon-sm" aria-hidden="true"></i> ' . get_string('stickybar_edit', 'quiz_aigrader'),
            ['type' => 'button', 'class' => 'mds-btn btn btn-ghost mds-btn--size-md aigrader-stickybar-edit']
        );
        echo html_writer::tag(
            'button',
            get_string('stickybar_skip', 'quiz_aigrader')
                . ' <i class="fa-solid fa-arrow-right ag-icon-sm" aria-hidden="true"></i>',
            ['type' => 'button', 'class' => 'mds-btn btn btn-secondary mds-btn--size-md aigrader-stickybar-skip']
        );
        echo html_writer::tag(
            'button',
            '<i class="fa-solid fa-thumbs-up ag-icon-sm" aria-hidden="true"></i> '
                . html_writer::span(get_string('stickybar_approvenext', 'quiz_aigrader'), 'aigrader-stickybar-primary-label'),
            ['type' => 'button', 'class' => 'mds-btn btn btn-primary mds-btn--size-md aigrader-stickybar-approve']
        );
        echo html_writer::end_div();
        echo html_writer::end_div();
    }

    /**
     * The row under the toolbar: one chip per question when grading a question at a time, and a
     * plain line saying whose answers are shown when a search has narrowed the queue to one learner.
     *
     * @return void
     */
    private function render_queue_navigator() {
        $meta = $this->queuemeta;
        if (empty($meta)) {
            return;
        }
        $url = $meta['url'];

        if ($meta['groupby'] === \quiz_aigrader\local\queue::BY_QUESTION && count($meta['counts']) > 1) {
            echo html_writer::start_tag('nav', [
                'class' => 'aigrader-qchips ag-flex-center ag-flex-wrap ag-gap-sm',
                'aria-label' => get_string('qchips_label', 'quiz_aigrader'),
            ]);
            echo html_writer::span(get_string('qchips_label', 'quiz_aigrader'), 'aigrader-qchips-label');
            foreach ($meta['counts'] as $c) {
                $label = get_string('question_n', 'quiz_aigrader', $c['number']);
                $active = (int)$meta['qslot'] === (int)$c['slot'];
                // How far through the question the queue is: answers decided out of all of them.
                $total = max((int)($meta['totals'][(int)$c['slot']] ?? 0), (int)$c['left']);
                $done = $total - (int)$c['left'];
                $percent = $total > 0 ? (int)round($done * 100 / $total) : 100;
                $isdone = (int)$c['left'] === 0;
                $ring = html_writer::span(
                    $isdone
                        ? '<i class="fa-solid fa-check" aria-hidden="true"></i>'
                        : html_writer::span('Q' . (int)$c['number'], 'aigrader-qchip-num'),
                    'aigrader-qchip-ring',
                    ['style' => '--aigrader-qchip-p: ' . $percent . '%']
                );
                $text = html_writer::span(s($label), 'aigrader-qchip-title')
                    . html_writer::span(
                        $isdone
                            ? get_string('qchip_allmarked', 'quiz_aigrader')
                            : get_string('qchip_left', 'quiz_aigrader', $c['left']),
                        'aigrader-qchip-left'
                    );
                $attrs = [
                    'class' => 'aigrader-qchip' . ($active ? ' is-active' : '') . ($isdone ? ' aigrader-qchip-done' : ''),
                    'data-slot' => $c['slot'],
                    'data-left' => $c['left'],
                    'data-total' => $total,
                    'title' => get_string('qchip_progress', 'quiz_aigrader', (object)['done' => $done, 'total' => $total]),
                ];
                if ($isdone) {
                    // Nothing left to mark on this question: a statement, not a link.
                    echo html_writer::span($ring . html_writer::span($text, 'aigrader-qchip-text'), '', $attrs);
                    continue;
                }
                $target = $active
                    ? new moodle_url($url, ['qslot' => 0])
                    : new moodle_url($url, ['qslot' => $c['slot']]);
                $attrs['aria-current'] = $active ? 'true' : 'false';
                echo html_writer::link($target, $ring . html_writer::span($text, 'aigrader-qchip-text'), $attrs);
            }
            echo html_writer::end_tag('nav');
        }

        if (!empty($meta['learner'])) {
            echo html_writer::div(
                '<i class="fa-solid fa-filter ag-icon-sm" aria-hidden="true"></i> '
                    . get_string('onelearner', 'quiz_aigrader', (object)[
                        'shown' => html_writer::tag('strong', $meta['shown']),
                        'total' => $meta['total'],
                        'name' => html_writer::tag('strong', s($meta['learner'])),
                    ])
                    . ' ' . html_writer::link(
                        new moodle_url($url, ['search' => '']),
                        get_string('onelearner_clear', 'quiz_aigrader'),
                        ['class' => 'aigrader-onelearner-clear']
                    ),
                'aigrader-onelearner ag-flex-center ag-gap-sm'
            );
        }
    }

    /**
     * The line above the queue: how many responses are shown, the page size, and the pages.
     *
     * @param moodle_url $pageurl This page's address, without the page number.
     * @param string $search The active search, '' for none.
     * @param int $page The page shown, from 0.
     * @param int $perpage Responses per page.
     * @param int[] $perpageoptions The page sizes offered.
     * @param int $total Responses matching the filters.
     * @return void
     */
    private function render_queue_paging_summary(
        moodle_url $pageurl,
        string $search,
        int $page,
        int $perpage,
        array $perpageoptions,
        int $total
    ) {
        global $OUTPUT;
        echo html_writer::start_div('aigrader-queue-summary');
        if ($total > 0) {
            echo html_writer::div(get_string('queue_showing', 'quiz_aigrader', (object)[
                'from' => $page * $perpage + 1,
                'to' => min($total, ($page + 1) * $perpage),
                'total' => $total,
            ]), 'aigrader-queue-count');
        }
        if ($search !== '' && empty($this->queuemeta['learner'])) {
            echo html_writer::div(
                s(get_string('search_active', 'quiz_aigrader', $search)) . ' '
                    . html_writer::link(new moodle_url($pageurl, ['search' => '']), get_string('search_clear', 'quiz_aigrader')),
                'aigrader-queue-search'
            );
        }
        // Open every answer on the page at once, or close them all. Remembered per grader.
        $openall = !empty($this->queuemeta['openall']);
        if ($total > 0) {
            echo html_writer::link(
                new moodle_url($pageurl, ['openall' => $openall ? '0' : '1', 'page' => $page]),
                '<i class="fa-solid ' . ($openall ? 'fa-angles-up' : 'fa-angles-down') . ' ag-icon-sm" aria-hidden="true"></i> '
                    . get_string($openall ? 'queue_closeall' : 'queue_openall', 'quiz_aigrader'),
                [
                    'class' => 'mds-btn btn btn-secondary mds-btn--size-sm aigrader-openall',
                    'id' => 'aigrader-openall',
                    'title' => get_string('queue_openall_hint', 'quiz_aigrader'),
                ]
            );
        }
        // Inside each group: by name, or from the highest suggested mark down, so like answers
        // sit together and an odd mark stands out.
        if ($total > 1) {
            $orderurl = new moodle_url($pageurl);
            $orderurl->remove_params('order');
            $orderselect = new single_select(
                $orderurl,
                'order',
                [
                    \quiz_aigrader\local\queue::ORDER_NAME => get_string('order_name', 'quiz_aigrader'),
                    \quiz_aigrader\local\queue::ORDER_MARK => get_string('order_mark', 'quiz_aigrader'),
                ],
                $this->queuemeta['order'] ?? \quiz_aigrader\local\queue::ORDER_NAME,
                null,
                'aigrader-order'
            );
            $orderselect->set_label(get_string('order_label', 'quiz_aigrader'));
            $orderselect->class = 'aigrader-order';
            echo $OUTPUT->render($orderselect);
        }

        // Keyboard shortcuts, listed on request.
        if ($total > 0) {
            echo html_writer::link('#', '<i class="fa-regular fa-keyboard ag-icon-sm" aria-hidden="true"></i> '
                . get_string('shortcuts', 'quiz_aigrader'), [
                    'class' => 'aigrader-shortcuts-toggle',
                    'aria-controls' => 'aigrader-shortcuts',
                ]);
        }
        $options = [];
        foreach ($perpageoptions as $n) {
            $options[$n] = $n;
        }
        $selecturl = new moodle_url($pageurl);
        $selecturl->remove_params('perpage');
        $select = new single_select(
            $selecturl,
            'perpage',
            $options,
            $perpage,
            null,
            'aigrader-perpage'
        );
        $select->set_label(get_string('queue_perpage', 'quiz_aigrader'));
        $select->class = 'aigrader-perpage';
        echo $OUTPUT->render($select);
        echo html_writer::end_div();
        $keys = '';
        foreach (['j' => 'J', 'k' => 'K', 'o' => 'O', 'g' => 'G', 'e' => 'E', 'a' => 'A'] as $id => $key) {
            $keys .= html_writer::tag('li', html_writer::tag('kbd', $key) . ' ' . get_string('shortcut_' . $id, 'quiz_aigrader'));
        }
        echo html_writer::div(
            html_writer::tag('strong', get_string('shortcuts', 'quiz_aigrader'))
                . html_writer::tag('ul', $keys)
                . html_writer::span(get_string('shortcuts_hint', 'quiz_aigrader'), 'aigrader-shortcuts-hint'),
            'aigrader-shortcuts',
            ['id' => 'aigrader-shortcuts', 'hidden' => 'hidden']
        );
        echo $OUTPUT->paging_bar($total, $page, $perpage, $pageurl);
    }

    /**
     * Turn the stored @@PLUGINFILE@@ placeholders in a learner's answer into real file URLs.
     *
     * An image or file the learner embedded in their essay is stored against the response step,
     * and the stored text holds only a placeholder. Until 5.2.0 the marking card printed the
     * placeholder, so the image showed as broken. The question usage is loaded only for an
     * answer that actually holds one, so the queue stays one query for every other response.
     *
     * @param string $rawanswer The answer as stored.
     * @param int $qubaid The question usage id.
     * @param int $slot The slot in that usage.
     * @param context $context The quiz context the files belong to.
     * @return string The answer with working file URLs.
     */
    private function answer_with_file_urls(string $rawanswer, int $qubaid, int $slot, $context): string {
        if (strpos($rawanswer, '@@PLUGINFILE@@') === false) {
            return $rawanswer;
        }
        try {
            $qa = question_engine::load_questions_usage_by_activity($qubaid)->get_question_attempt($slot);
            $step = $qa->get_last_step_with_qt_var('answer');
            return $qa->rewrite_response_pluginfile_urls($rawanswer, $context->id, 'answer', $step);
        } catch (\Throwable $e) {
            debugging('AI Essay Grader: response file URLs not rewritten: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return $rawanswer;
        }
    }

    /**
     * Format student answer - just use Moodle's format_text, no other processing.
     *
     * @param string $rawanswer The raw answer HTML.
     * @param context $context The quiz context, so filters run as they do on the review page.
     * @return string The formatted HTML.
     */
    private function format_student_answer($rawanswer, $context) {
        return format_text($rawanswer, FORMAT_HTML, ['context' => $context]);
    }

    /**
     * Show a message when all essays have been graded.
     *
     * @return void
     */
    private function render_all_graded_state() {
        echo html_writer::start_div('aigrader-empty aigrader-all-graded');
        echo '<svg class="aigrader-empty-icon" xmlns="http://www.w3.org/2000/svg" width="64" height="64" fill="none"'
            . ' stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">'
            . '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>';
        echo html_writer::tag('h2', get_string('all_graded', 'quiz_aigrader'), ['class' => 'aigrader-empty-title']);
        echo html_writer::tag(
            'p',
            get_string('all_graded_message', 'quiz_aigrader'),
            ['class' => 'aigrader-empty-message']
        );
        echo html_writer::end_div();
    }

    /**
     * Render whichever empty state is truthful for the current filter.
     *
     * Telling a marker that everything is graded while a date filter is hiding outstanding
     * work is the one failure this feature must never produce, so every path that finds no
     * rows goes through here rather than calling the all-graded state directly.
     *
     * @param int $datefrom Start of the active date range, 0 when unset.
     * @param int $dateto End of the active date range, 0 when unset.
     * @return void
     */
    private function render_empty_state($datefrom, $dateto) {
        if ($datefrom > 0 || $dateto > 0) {
            $this->render_no_results_in_range();
        } else {
            $this->render_all_graded_state();
        }
    }

    /**
     * Empty state shown when a date filter is active and nothing falls inside it.
     *
     * Kept separate from the all-graded state so a marker is never told everything is
     * marked when the filter is simply hiding the outstanding work.
     *
     * @return void
     */
    private function render_no_results_in_range() {
        global $PAGE;

        $clearurl = new moodle_url($PAGE->url);
        $clearurl->remove_params('aigfilter', 'datefrom', 'dateto');
        $clearurl->param('aigclearfilter', 1);
        $clearurl->param('sesskey', sesskey());

        echo html_writer::start_div('aigrader-empty aigrader-no-results');
        echo html_writer::tag(
            'h2',
            get_string('filter_no_results', 'quiz_aigrader'),
            ['class' => 'aigrader-empty-title']
        );
        echo html_writer::tag(
            'p',
            get_string('filter_no_results_message', 'quiz_aigrader'),
            ['class' => 'aigrader-empty-message']
        );
        echo html_writer::link(
            $clearurl,
            get_string('filter_clear', 'quiz_aigrader'),
            ['class' => 'aigrader-date-filter-clear']
        );
        echo html_writer::end_div();
    }

    /**
     * Show which questions in the queue have marking criteria, before any marking starts.
     *
     * Grading reads each question's criteria from Information for graders, the question text
     * or General feedback. This shows the result of that for every question in the queue, so
     * a question with no criteria, too many, or criteria that do not add up to its mark is
     * found and fixed before any learner is marked against it, not discovered card by card.
     * Collapsed when every question is in order; open when any needs attention.
     *
     * @param array $questions One entry per question: questionid, slot, questiontext,
     *     generalfeedback, graderinfo, maxmark.
     * @param \stdClass $cm The quiz course module.
     * @param \context $context The quiz context.
     * @return void
     */
    /**
     * Notices for a setting whose off state is silent and has a consequence.
     *
     * A setting that is simply off is not worth anyone's attention. One whose off state
     * quietly stops something the assessor assumes is happening is, and they are told once,
     * where it matters, with the route to change it offered only to whoever can.
     *
     * @param \context $context The module context.
     * @return void
     */
    private function render_quiet_state_notices($context) {
        global $CFG;

        // What this AI does and does not do, for the people using it (EU AI Act Art 4,
        // AI literacy). Collapsed, so it is there when wanted and never in the way; its
        // open state is remembered per person by the browser's own <details> behaviour.
        echo '<details class="aigrader-literacy">'
            . '<summary class="aigrader-literacy-summary">'
            . get_string('literacy_heading', 'quiz_aigrader') . '</summary>'
            . '<div class="aigrader-literacy-body">'
            . '<p>' . get_string('literacy_what', 'quiz_aigrader') . '</p>'
            . '<p>' . get_string('literacy_limits', 'quiz_aigrader') . '</p>'
            . '<p>' . get_string('literacy_you', 'quiz_aigrader') . '</p>'
            . '<p>' . get_string('literacy_report', 'quiz_aigrader') . '</p>'
            . '</div></details>';

        // AI marking paused for the site. Not dismissible: it is a live state of the
        // system, not a one-off message, and an assessor needs it in front of them for as
        // long as it lasts (EU AI Act Art 26(5)).
        if (get_config('quiz_aigrader', 'ai_paused')) {
            echo '<div class="aigrader-notice aigrader-notice-paused">'
                . '<span class="aigrader-notice-text">'
                . get_string('notice_aipaused', 'quiz_aigrader') . '</span></div>';
        }

        // Learners not being told their work is marked: they may never come back to look.
        $notifying = get_config('quiz_aigrader', 'enable_student_notifications');
        $off = ($notifying !== false && $notifying !== null && !(int)$notifying);
        if (!$off || get_user_preferences('quiz_aigrader_hide_notifications_off', 0)) {
            return;
        }

        $cansetit = has_capability('moodle/site:config', \context_system::instance());
        $action = $cansetit
            ? html_writer::link(
                new moodle_url('/admin/settings.php', ['section' => 'quiz_aigrader']),
                get_string('notice_notifications_turnon', 'quiz_aigrader'),
                ['class' => 'aigrader-notice-action']
            )
            : '<span class="aigrader-notice-action">'
                . get_string('notice_notifications_askadmin', 'quiz_aigrader') . '</span>';

        echo '<div class="aigrader-notice aigrader-notice-quiet">'
            . '<span class="aigrader-notice-text">'
            . get_string('notice_notifications_off', 'quiz_aigrader') . '</span>'
            . $action
            . html_writer::link(
                new moodle_url('/mod/quiz/report.php', [
                    'id' => $this->currentcmid ?? optional_param('id', 0, PARAM_INT),
                    'mode' => 'aigrader',
                    'aigdismiss' => 'notifications_off',
                    'sesskey' => sesskey(),
                ]),
                get_string('notice_dismiss', 'quiz_aigrader'),
                ['class' => 'aigrader-notice-dismiss']
            )
            . '</div>';
    }

    /**
     * The Marking criteria check panel above the queue.
     *
     * @param array $questions The quiz's essay questions, with their resolved criteria.
     * @param \stdClass|\cm_info $cm The quiz's course module.
     * @param \context $context The quiz's context.
     * @return array The panel's markup and the strings its JavaScript needs.
     */
    private function render_criteria_check(array $questions, $cm, $context) {
        global $PAGE;

        if (empty($questions)) {
            return [];
        }
        usort($questions, function ($a, $b) {
            return $a['slot'] <=> $b['slot'];
        });

        $policy = \quiz_aigrader\local\criteria::policy();
        $attention = ['too_many', 'too_few', 'total_mismatch', 'declared_mismatch'];
        $confirming = \quiz_aigrader\local\confirmed::strict();
        $canconfirm = $confirming && has_capability('quiz/aigrader:confirmcriteria', $context);

        // Responses can span versions of a question (each edit is a new version, and attempts
        // keep the version they were started on), and a question in random slots can carry
        // different marks. Each is its own row and its own confirmation, labelled so the
        // assessor can tell them apart.
        $versions = [];
        $marks = [];
        foreach ($questions as $q) {
            $entry = $q['entryid'] ?? 0;
            $versions[$entry][$q['version'] ?? 0] = true;
            $marks[$q['questionid']][\quiz_aigrader\local\criteria::fmt($q['maxmark'])] = true;
        }

        $provenance = [];
        $rowshtml = '';
        $issues = 0;
        $shown = 0;
        $exact = 0;
        foreach ($questions as $q) {
            try {
                $resolved = \quiz_aigrader\local\criteria::for_fields(
                    $q['graderinfo'],
                    $q['questiontext'],
                    $q['generalfeedback'],
                    $q['maxmark'],
                    $q['defaultmark']
                );
                $state = \quiz_aigrader\local\confirmed::state(
                    (int)$cm->instance,
                    (int)$q['questionid'],
                    \quiz_aigrader\local\confirmed::fields_hash(
                        $q['graderinfo'],
                        $q['questiontext'],
                        $q['generalfeedback'],
                        $q['defaultmark']
                    ),
                    $q['maxmark']
                );
            } catch (\Throwable $e) {
                debugging('AI Essay Grader: criteria check failed for question ' . $q['questionid'] . ': '
                    . $e->getMessage(), DEBUG_DEVELOPER);
                continue;
            }

            $none = $resolved['confidence'] === \quiz_aigrader\local\criteria::NONE;
            $uncertain = $resolved['confidence'] === \quiz_aigrader\local\criteria::UNCERTAIN;
            $isconfirmed = $state['state'] === \quiz_aigrader\local\confirmed::STATE_CONFIRMED;
            $isstale = $state['state'] === \quiz_aigrader\local\confirmed::STATE_STALE;

            // Where this question's criteria come from, for the marking card to show the
            // assessor at the moment they approve. An assessor who cannot confirm anything
            // still needs to know how much to trust the breakdown in front of them.
            $provkey = (int)$q['questionid'] . '-' . \quiz_aigrader\local\criteria::fmt($q['maxmark']);
            if ($isconfirmed) {
                $who = core_user::get_user((int)$state['record']->confirmedby);
                $provenance[$provkey] = [
                    'kind' => 'confirmed',
                    'text' => get_string('provenance_confirmed', 'quiz_aigrader', (object)[
                        'name' => $who ? fullname($who) : get_string('provenance_someone', 'quiz_aigrader'),
                        'date' => userdate((int)$state['record']->timeconfirmed, get_string('strftimedate')),
                    ]),
                ];
            } else if ($none) {
                $provenance[$provkey] = [
                    'kind' => 'noguide',
                    'text' => get_string('provenance_noguide', 'quiz_aigrader'),
                ];
            } else {
                $provenance[$provkey] = [
                    'kind' => $uncertain ? 'read_uncertain' : 'read_exact',
                    'text' => get_string(
                        $uncertain ? 'provenance_read_uncertain' : 'provenance_read_exact',
                        'quiz_aigrader'
                    ),
                ];
            }
            $notes = [];
            if (!$isconfirmed) {
                foreach (\quiz_aigrader\local\criteria::warning_messages($resolved['warnings']) as $w) {
                    // With confirmation on, why the guidance cannot be used as written does not
                    // matter: nothing is used until the assessor confirms it. Without it, the
                    // row's own note already says what happens with guidance written as prose,
                    // and saying the same thing twice in two tempers read as two faults.
                    if ($w['code'] !== 'none_found' && $w['code'] !== 'uncertain') {
                        $notes[] = $w['message'];
                    }
                }
            }

            if ($confirming) {
                $flagged = !$isconfirmed;
                if ($isstale) {
                    $notes[] = get_string('criteriacheck_stale_note', 'quiz_aigrader');
                } else if (!$isconfirmed && $none) {
                    $notes[] = get_string('criteriacheck_none_confirm', 'quiz_aigrader');
                } else if (!$isconfirmed && $uncertain) {
                    $notes[] = \quiz_aigrader\local\confirmed::proposal($resolved, null)
                        ? get_string('criteriacheck_uncertain_confirm_note', 'quiz_aigrader')
                        : get_string('criteriacheck_noproposal', 'quiz_aigrader');
                }
            } else {
                if ($none) {
                    $notes[] = get_string('criteriacheck_policy_' . $policy, 'quiz_aigrader');
                }
                if ($uncertain) {
                    $notes[] = get_string('criteriacheck_uncertain_note', 'quiz_aigrader');
                }
                // A question marked from its own guidance is not a question needing attention.
                // There is nothing for an assessor to put right: the author wrote guidance, it
                // is being used, and the assessor still approves every mark. Counting it as an
                // issue put a site with ten prose marking guides in front of an amber panel
                // saying ten of ten questions need attention, which was not true of any of them.
                // What still counts: no marking guidance at all, so the criteria come from the
                // question alone; and guidance whose own numbers do not work - too many or too
                // few criteria, or marks that do not add up to the question's mark.
                $flagged = $none || array_intersect(array_column($resolved['warnings'], 'code'), $attention);
            }
            if ($flagged) {
                $issues++;
            }

            $shown++;
            // Lines joined with spaces and list markers dropped: one readable sentence.
            $plain = trim(preg_replace(
                '/\s*\n\s*(?:[*\-\x{2022}]\s+)?/u',
                ' ',
                \quiz_aigrader\local\formatter::rubric_text($q['questiontext'])
            ));
            $label = html_writer::span('Q' . $q['slot'], 'aigrader-critcheck-q')
                . ' ' . html_writer::span(s(shorten_text($plain, 90)), 'aigrader-critcheck-qtext');
            $tags = [];
            if (!empty($q['entryid']) && count($versions[$q['entryid']] ?? []) > 1) {
                $tags[] = get_string('criteriacheck_version', 'quiz_aigrader', (int)$q['version']);
            }
            if (count($marks[$q['questionid']] ?? []) > 1) {
                $tags[] = get_string('criteriacheck_atmark', 'quiz_aigrader', \quiz_aigrader\local\criteria::fmt($q['maxmark']));
            }
            if ($tags) {
                $label .= ' ' . html_writer::span(s(implode(' · ', $tags)), 'aigrader-critcheck-tag');
            }

            // Checked per question: in Moodle 5 a question can live in a shared question bank,
            // where the quiz's own permissions say nothing about who may edit it.
            $canedit = false;
            try {
                $canedit = question_has_capability_on($q['questionid'], 'edit');
            } catch (\Throwable $e) {
                $canedit = false;
            }
            if ($canedit) {
                $editurl = new moodle_url('/question/bank/editquestion/question.php', [
                    'id' => $q['questionid'],
                    'cmid' => $cm->id,
                    'returnurl' => $PAGE->url->out_as_local_url(false),
                ]);
                $label .= ' ' . html_writer::link(
                    $editurl,
                    get_string('criteriacheck_edit', 'quiz_aigrader'),
                    ['class' => 'aigrader-critcheck-edit']
                );
            }

            $source = '&mdash;';
            if (!$none) {
                $source = s(get_string('criteriasource_' . $resolved['source'], 'quiz_aigrader'));
                $source = core_text::strtoupper(core_text::substr($source, 0, 1)) . core_text::substr($source, 1);
            }

            // What the breakdown would use, or what is proposed for confirmation.
            $listed = [];
            if ($confirming) {
                $listed = $isconfirmed
                    ? $state['criteria']
                    : array_map(function ($c) {
                        return ['label' => $c['label'], 'max' => $c['max']];
                    }, \quiz_aigrader\local\confirmed::proposal($resolved, null));
            } else if (!$none && !$uncertain) {
                $listed = $resolved['criteria'];
            }

            // Every state carries the same small control explaining what it means. Only the
            // odd one out having one would make the control itself read as a warning, which
            // is the confusion this is here to settle.
            $tipname = get_string('criteriacheck_what', 'quiz_aigrader');
            if ($confirming) {
                if ($isconfirmed) {
                    $count = html_writer::span(
                        get_string('criteriacheck_confirmed', 'quiz_aigrader', count($state['criteria'])),
                        'mds-badge mds-badge--pill mds-badge--success aigrader-critcheck-pill'
                    );
                    $tip = get_string('criteriacheck_tip_confirmed', 'quiz_aigrader');
                } else {
                    $count = html_writer::span(
                        get_string($isstale ? 'criteriacheck_reconfirm' : 'criteriacheck_toconfirm', 'quiz_aigrader'),
                        'mds-badge mds-badge--pill mds-badge--warning aigrader-critcheck-pill aigrader-critcheck-pill-attention'
                    );
                    $tip = get_string('criteriacheck_tip_toconfirm', 'quiz_aigrader');
                }
            } else if ($none) {
                $count = html_writer::span(
                    get_string('criteriacheck_none', 'quiz_aigrader'),
                    'mds-badge mds-badge--pill mds-badge--warning aigrader-critcheck-pill aigrader-critcheck-pill-attention'
                );
                $tip = get_string('criteriacheck_tip_none', 'quiz_aigrader');
            } else if ($uncertain) {
                // Informational, not a warning. A question whose marking points were worked out
                // from its own guidance is being marked the way its author asked for, and there
                // is nothing for the assessor to put right. The amber this used to carry read as
                // a fault, which is what sent a site looking for a way to hide the column.
                $count = html_writer::span(
                    get_string('criteriacheck_uncertain', 'quiz_aigrader'),
                    'mds-badge mds-badge--pill mds-badge--info aigrader-critcheck-pill'
                );
                $tip = get_string('criteriacheck_tip_uncertain', 'quiz_aigrader');
            } else {
                $count = html_writer::span(
                    (string)count($resolved['criteria']),
                    'mds-badge mds-badge--pill aigrader-critcheck-pill'
                        . ($flagged
                            ? ' mds-badge--warning aigrader-critcheck-pill-attention'
                            : ' mds-badge--success')
                );
                $tip = get_string('criteriacheck_tip_exact', 'quiz_aigrader');
            }
            $count = \quiz_aigrader\local\mds::explained($count, $tip, $tipname);

            $noteshtml = '';
            if ($listed) {
                $labels = array_map(function ($c) {
                    $weight = isset($c['max']) && $c['max'] !== null
                        ? ' <span class="aigrader-critcheck-weight">'
                            . s(\quiz_aigrader\local\criteria::fmt((float)$c['max'])) . '</span>'
                        : '';
                    return s($c['label']) . $weight;
                }, $listed);
                $lead = $confirming && !$isconfirmed
                    ? '<span class="aigrader-critcheck-lead">' . get_string('criteriacheck_proposed', 'quiz_aigrader')
                        . '</span> '
                    : '';
                $noteshtml .= '<span class="aigrader-critcheck-labels">' . $lead . implode(' &middot; ', $labels) . '</span>';
            }
            if ($isconfirmed && $state['record']) {
                $confirmer = core_user::get_user((int)$state['record']->confirmedby);
                $confirmedby = get_string(
                    ($state['record']->method ?? '') === 'bulk' ? 'criteriacheck_bulkby' : 'criteriacheck_confirmedby',
                    'quiz_aigrader',
                    (object)[
                    'name' => $confirmer ? fullname($confirmer) : get_string('unknownuser'),
                    'date' => userdate((int)$state['record']->timeconfirmed, get_string('strftimedatefullshort', 'langconfig')),
                    ]
                );
                $noteshtml .= '<span class="aigrader-critcheck-by">' . s($confirmedby) . '</span>';
            }
            if ($notes) {
                $noteshtml .= '<ul class="aigrader-critcheck-notes">';
                foreach ($notes as $note) {
                    $noteshtml .= '<li>' . s($note) . '</li>';
                }
                $noteshtml .= '</ul>';
            }

            $attrs = ['class' => 'aigrader-critcheck-row' . ($flagged ? ' aigrader-critcheck-flagged' : '')];
            if ($canconfirm) {
                $readexact = !$isconfirmed && $resolved['confidence'] === \quiz_aigrader\local\criteria::CERTAIN;
                if ($readexact) {
                    $exact++;
                }
                $editorrows = \quiz_aigrader\local\confirmed::proposal($resolved, $isconfirmed ? $state['record'] : null);
                $attrs += [
                    'data-questionid' => (int)$q['questionid'],
                    'data-slot' => (int)$q['slot'],
                    'data-maxmark' => \quiz_aigrader\local\criteria::fmt($q['maxmark']),
                    'data-state' => $state['state'],
                    'data-since' => $state['record'] ? (int)$state['record']->timeconfirmed : 0,
                    'data-exact' => $readexact ? '1' : '0',
                    'data-proposal' => json_encode($editorrows, JSON_UNESCAPED_UNICODE),
                ];
                $noteshtml .= '<div class="aigrader-critcheck-actions">'
                    . html_writer::tag(
                        'button',
                        get_string($isconfirmed ? 'criteriacheck_editconfirmed' : 'criteriacheck_confirm', 'quiz_aigrader'),
                        [
                            'type' => 'button',
                            // MDS Button: one primary per view, so a question still to be
                            // confirmed gets the emphasis and an already-confirmed one is
                            // the quieter secondary.
                            'class' => 'mds-btn btn mds-btn--size-sm aigrader-critcheck-review'
                                . ($isconfirmed
                                    ? ' btn-secondary'
                                    : ' btn-primary aigrader-critcheck-review-primary'),
                        ]
                    )
                    . '</div>';
            }

            $rowshtml .= html_writer::start_tag('tr', $attrs)
                . '<td>' . $label . '</td>'
                . '<td class="aigrader-critcheck-statecell">' . $count . '</td>'
                . '<td>' . $source . '</td>'
                . '<td class="aigrader-critcheck-notescell">' . $noteshtml . '</td>'
                . '</tr>';
        }

        if ($rowshtml === '') {
            return $provenance;
        }

        $total = $shown;
        if ($confirming) {
            $summary = $issues
                ? get_string('criteriacheck_issues_confirm', 'quiz_aigrader', (object)['issues' => $issues, 'total' => $total])
                : get_string('criteriacheck_ok_confirm', 'quiz_aigrader', $total);
        } else {
            $summary = $issues
                ? get_string('criteriacheck_issues', 'quiz_aigrader', (object)['issues' => $issues, 'total' => $total])
                : get_string('criteriacheck_ok', 'quiz_aigrader', $total);
        }

        // The editor's wording, read by the criteria_editor module from the panel itself.
        $stringsattr = '';
        if ($canconfirm) {
            $editorstrings = [];
            foreach (
                [
                'critedit_add', 'critedit_cancel', 'critedit_criterion', 'critedit_error_duplicate',
                'critedit_error_label', 'critedit_error_mark', 'critedit_error_total', 'critedit_failed',
                'critedit_hint', 'critedit_intro', 'critedit_marks', 'critedit_remove', 'critedit_reset', 'critedit_scale',
                'critedit_save', 'critedit_saving', 'critedit_total', 'critedit_notconfirmed', 'criteriacheck_confirm',
                'criteriacheck_confirmed', 'criteriacheck_editconfirmed', 'criteriacheck_toconfirm',
                'criteriacheck_ok_confirm', 'criteriacheck_issues_confirm', 'criteriacheck_proposed',
                ] as $id
            ) {
                $editorstrings[$id] = get_string($id, 'quiz_aigrader');
            }
            $stringsattr = ' data-strings="' . s(json_encode($editorstrings, JSON_UNESCAPED_UNICODE)) . '"';
        }
        // It opens by itself when something needs attention, until the grader folds it away;
        // folded, it stays folded until what needs attention changes.
        $fingerprint = md5($summary);
        $folded = get_user_preferences('quiz_aigrader_critcheck_folded', '') === $fingerprint;
        echo '<details class="aigrader-critcheck' . ($issues ? ' aigrader-critcheck-has-issues' : '') . '"'
            . ' id="aigrader-critcheck" data-fingerprint="' . $fingerprint . '"' . $stringsattr
            . ($issues && !$folded ? ' open' : '') . '>';
        echo '<summary class="aigrader-critcheck-summary">'
            . '<span class="aigrader-critcheck-title">' . get_string('criteriacheck_heading', 'quiz_aigrader') . '</span>'
            . // A whole sentence is not a badge: MDS badges hold a short status, and this
            // summary is a line of prose, which at phone width made the panel 321px wide
            // and pushed the page sideways. It stays text, in the plugin's own tokens.
            '<span class="aigrader-critcheck-status">' . s($summary) . '</span>'
            . '</summary>';
        echo '<div class="aigrader-critcheck-body">';
        if ($confirming) {
            echo '<p class="aigrader-critcheck-intro">' . get_string('criteriacheck_intro_confirm', 'quiz_aigrader') . '</p>';
        } else if (
            has_capability('quiz/aigrader:confirmcriteria', $context)
            && !get_user_preferences('quiz_aigrader_hide_confirm_invite', 0)
        ) {
            // An invitation, not a task: the questions below are already marking against
            // their own guidance. Shown once per person, to whoever can actually act on it.
            echo '<div class="aigrader-critcheck-invite">'
                . '<p class="aigrader-critcheck-invite-text">'
                . get_string('criteriacheck_invite', 'quiz_aigrader') . '</p>'
                . html_writer::link(
                    new moodle_url('/mod/quiz/report.php', [
                        'id' => $cm->id,
                        'mode' => 'aigrader',
                        'aigdismiss' => 'confirm_invite',
                        'sesskey' => sesskey(),
                    ]),
                    get_string('notice_dismiss', 'quiz_aigrader'),
                    ['class' => 'aigrader-critcheck-invite-dismiss']
                )
                . '</div>';
        }
        if ($canconfirm && $exact > 0) {
            echo '<div class="aigrader-critcheck-bulk">'
                . html_writer::tag(
                    'button',
                    get_string('criteriacheck_confirmall', 'quiz_aigrader', $exact),
                    [
                        'type' => 'button',
                        'class' => 'mds-btn btn btn-secondary mds-btn--size-sm '
                            . 'aigrader-critcheck-confirmall',
                    ]
                )
                . '<span class="aigrader-critcheck-bulkhint">' . get_string('criteriacheck_confirmall_hint', 'quiz_aigrader')
                . '</span></div>';
        }
        echo '<table class="aigrader-critcheck-table">';
        echo '<thead><tr>'
            . '<th scope="col">' . get_string('criteriacheck_question', 'quiz_aigrader') . '</th>'
            . '<th scope="col">' . get_string('criteriacheck_criteria', 'quiz_aigrader') . '</th>'
            . '<th scope="col">' . get_string('criteriacheck_source', 'quiz_aigrader') . '</th>'
            . '<th scope="col">' . get_string('criteriacheck_notes', 'quiz_aigrader') . '</th>'
            . '</tr></thead><tbody>' . $rowshtml . '</tbody></table></div>';
        echo '</details>';

        return $provenance;
    }

    /**
     * Strip tags from a chunk of text and shorten it for preview display.
     *
     * @param string $text The text to shorten.
     * @return string The plain-text, shortened version.
     */
    private function truncate($text) {
        $clean = trim(strip_tags($text));
        return shorten_text($clean, 200);
    }

    /**
     * Render the plugin footer.
     *
     * @return void
     */
    private function render_footer() {
        echo html_writer::start_div('aigrader-footer');
        echo html_writer::tag(
            'span',
            get_string('powered_by', 'quiz_aigrader'),
            ['class' => 'aigrader-powered']
        );
        echo html_writer::end_div();
    }

    /**
     * Render the full-page loading overlay used while AI grading runs.
     *
     * @return void
     */
    private function render_loading_overlay() {
        echo html_writer::start_div('aigrader-loading-overlay', [
            'id' => 'aigrader-loading',
            'role' => 'status',
            'aria-live' => 'polite',
        ]);
        echo html_writer::start_div('aigrader-loading-content');
        echo html_writer::tag('div', '', ['class' => 'aigrader-loading-spinner']);
        echo html_writer::tag(
            'div',
            get_string('processing', 'quiz_aigrader'),
            ['class' => 'aigrader-loading-text']
        );
        echo html_writer::end_div();
        echo html_writer::end_div();
    }
}
