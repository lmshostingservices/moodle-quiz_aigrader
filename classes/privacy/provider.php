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
 * Privacy Subsystem implementation for quiz_aigrader.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quiz_aigrader\privacy;

use context;
use context_module;
use context_system;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy Subsystem implementation for quiz_aigrader.
 *
 * The plugin stores per-user grading context, per-grader activity logs and
 * per-user scheduled report configurations. It also transmits question text
 * and student answers to an external grading service.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /**
     * Returns metadata about the data this plugin stores and transmits.
     *
     * @param collection $collection The initialised collection to add items to.
     * @return collection A listing of user data stored through this system.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'quiz_aigrader_attempt_ctx',
            [
                'quizid' => 'privacy:metadata:quiz_aigrader_attempt_ctx:quizid',
                'userid' => 'privacy:metadata:quiz_aigrader_attempt_ctx:userid',
                'questionid' => 'privacy:metadata:quiz_aigrader_attempt_ctx:questionid',
                'slot' => 'privacy:metadata:quiz_aigrader_attempt_ctx:slot',
                'attemptnum' => 'privacy:metadata:quiz_aigrader_attempt_ctx:attemptnum',
                'criteriamet' => 'privacy:metadata:quiz_aigrader_attempt_ctx:criteriamet',
                'feedbacksummary' => 'privacy:metadata:quiz_aigrader_attempt_ctx:feedbacksummary',
                'aicriteria' => 'privacy:metadata:quiz_aigrader_attempt_ctx:aicriteria',
                'aigrade' => 'privacy:metadata:quiz_aigrader_attempt_ctx:aigrade',
                'aicriteriamet' => 'privacy:metadata:quiz_aigrader_attempt_ctx:aicriteriamet',
                'aifeedback' => 'privacy:metadata:quiz_aigrader_attempt_ctx:aifeedback',
                'suggestedtime' => 'privacy:metadata:quiz_aigrader_attempt_ctx:suggestedtime',
                'lastgrade' => 'privacy:metadata:quiz_aigrader_attempt_ctx:lastgrade',
                'humanreview' => 'privacy:metadata:quiz_aigrader_attempt_ctx:humanreview',
                'autolocked' => 'privacy:metadata:quiz_aigrader_attempt_ctx:autolocked',
                'timecreated' => 'privacy:metadata:quiz_aigrader_attempt_ctx:timecreated',
                'timemodified' => 'privacy:metadata:quiz_aigrader_attempt_ctx:timemodified',
            ],
            'privacy:metadata:quiz_aigrader_attempt_ctx'
        );

        $collection->add_database_table(
            'quiz_aigrader_grading_logs',
            [
                'quizid' => 'privacy:metadata:quiz_aigrader_grading_logs:quizid',
                'courseid' => 'privacy:metadata:quiz_aigrader_grading_logs:courseid',
                'graderid' => 'privacy:metadata:quiz_aigrader_grading_logs:graderid',
                'qubaid' => 'privacy:metadata:quiz_aigrader_grading_logs:qubaid',
                'slot' => 'privacy:metadata:quiz_aigrader_grading_logs:slot',
                'timegraded' => 'privacy:metadata:quiz_aigrader_grading_logs:timegraded',
            ],
            'privacy:metadata:quiz_aigrader_grading_logs'
        );

        $collection->add_database_table(
            'quiz_aigrader_decisions',
            [
                'quizid' => 'privacy:metadata:quiz_aigrader_decisions:quizid',
                'courseid' => 'privacy:metadata:quiz_aigrader_decisions:courseid',
                'userid' => 'privacy:metadata:quiz_aigrader_decisions:userid',
                'graderid' => 'privacy:metadata:quiz_aigrader_decisions:graderid',
                'qubaid' => 'privacy:metadata:quiz_aigrader_decisions:qubaid',
                'questionid' => 'privacy:metadata:quiz_aigrader_decisions:questionid',
                'slot' => 'privacy:metadata:quiz_aigrader_decisions:slot',
                'maxmark' => 'privacy:metadata:quiz_aigrader_decisions:maxmark',
                'markchanged' => 'privacy:metadata:quiz_aigrader_decisions:markchanged',
                'feedbackchanged' => 'privacy:metadata:quiz_aigrader_decisions:feedbackchanged',
                'humanreview' => 'privacy:metadata:quiz_aigrader_decisions:humanreview',
                'autolocked' => 'privacy:metadata:quiz_aigrader_decisions:autolocked',
                'policymode' => 'privacy:metadata:quiz_aigrader_decisions:policymode',
                'criteriasource' => 'privacy:metadata:quiz_aigrader_decisions:criteriasource',
                'graderinfohash' => 'privacy:metadata:quiz_aigrader_decisions:graderinfohash',
                'attemptnum' => 'privacy:metadata:quiz_aigrader_decisions:attemptnum',
                'aimark' => 'privacy:metadata:quiz_aigrader_decisions:aimark',
                'finalmark' => 'privacy:metadata:quiz_aigrader_decisions:finalmark',
                'aifeedback' => 'privacy:metadata:quiz_aigrader_decisions:aifeedback',
                'finalfeedback' => 'privacy:metadata:quiz_aigrader_decisions:finalfeedback',
                'criteriamet' => 'privacy:metadata:quiz_aigrader_decisions:criteriamet',
                'acknowledgement' => 'privacy:metadata:quiz_aigrader_decisions:acknowledgement',
                'reviewseconds' => 'privacy:metadata:quiz_aigrader_decisions:reviewseconds',
                'timecreated' => 'privacy:metadata:quiz_aigrader_decisions:timecreated',
            ],
            'privacy:metadata:quiz_aigrader_decisions'
        );

        $collection->add_database_table(
            'quiz_aigrader_criteria',
            [
                'confirmedby' => 'privacy:metadata:quiz_aigrader_criteria:confirmedby',
                'criteria' => 'privacy:metadata:quiz_aigrader_criteria:criteria',
                'timeconfirmed' => 'privacy:metadata:quiz_aigrader_criteria:timeconfirmed',
            ],
            'privacy:metadata:quiz_aigrader_criteria'
        );

        $collection->add_database_table(
            'quiz_aigrader_pending',
            [
                'userid' => 'privacy:metadata:quiz_aigrader_pending:userid',
                'graderid' => 'privacy:metadata:quiz_aigrader_pending:graderid',
                'suggestedmark' => 'privacy:metadata:quiz_aigrader_pending:suggestedmark',
                'response' => 'privacy:metadata:quiz_aigrader_pending:response',
                'timecreated' => 'privacy:metadata:quiz_aigrader_pending:timecreated',
            ],
            'privacy:metadata:quiz_aigrader_pending'
        );

        $collection->add_database_table(
            'quiz_aigrader_comments',
            [
                'userid' => 'privacy:metadata:quiz_aigrader_comments:userid',
                'comment' => 'privacy:metadata:quiz_aigrader_comments:comment',
                'timecreated' => 'privacy:metadata:quiz_aigrader_comments:timecreated',
            ],
            'privacy:metadata:quiz_aigrader_comments'
        );

        $collection->add_database_table(
            'quiz_aigrader_schedules',
            [
                'userid' => 'privacy:metadata:quiz_aigrader_schedules:userid',
                'frequency' => 'privacy:metadata:quiz_aigrader_schedules:frequency',
                'recipients' => 'privacy:metadata:quiz_aigrader_schedules:recipients',
                'lastrun' => 'privacy:metadata:quiz_aigrader_schedules:lastrun',
                'nextrun' => 'privacy:metadata:quiz_aigrader_schedules:nextrun',
                'enabled' => 'privacy:metadata:quiz_aigrader_schedules:enabled',
                'format' => 'privacy:metadata:quiz_aigrader_schedules:format',
                'timecreated' => 'privacy:metadata:quiz_aigrader_schedules:timecreated',
                'timemodified' => 'privacy:metadata:quiz_aigrader_schedules:timemodified',
            ],
            'privacy:metadata:quiz_aigrader_schedules'
        );

        $collection->add_user_preference(
            'quiz_aigrader_datefrom',
            'privacy:metadata:preference:datefrom'
        );
        $collection->add_user_preference(
            'quiz_aigrader_dateto',
            'privacy:metadata:preference:dateto'
        );
        $collection->add_user_preference(
            'quiz_aigrader_report_startdate',
            'privacy:metadata:preference:reportstartdate'
        );
        $collection->add_user_preference(
            'quiz_aigrader_report_enddate',
            'privacy:metadata:preference:reportenddate'
        );
        $collection->add_user_preference(
            'quiz_aigrader_report_graderid',
            'privacy:metadata:preference:reportgraderid'
        );
        $collection->add_user_preference(
            'quiz_aigrader_groupby',
            'privacy:metadata:preference:groupby'
        );
        $collection->add_user_preference(
            'quiz_aigrader_openall',
            'privacy:metadata:preference:openall'
        );
        $collection->add_user_preference(
            'quiz_aigrader_order',
            'privacy:metadata:preference:order'
        );
        $collection->add_user_preference(
            'quiz_aigrader_critcheck_folded',
            'privacy:metadata:preference:critcheckfolded'
        );

        // Everything sent to the grading service is declared, not only the question and the
        // answer. The previous feedback summary is up to 300 characters of assessment
        // feedback about an identified learner, and the criteria and attempt number describe
        // their progress through the assessment; omitting them understated what leaves the
        // site.
        $collection->add_external_location_link(
            'essaygraderai_api',
            [
                'questiontext' => 'privacy:metadata:essaygraderai_api:questiontext',
                'answer' => 'privacy:metadata:essaygraderai_api:answer',
                'previousfeedbacksummary' => 'privacy:metadata:essaygraderai_api:previousfeedbacksummary',
                'previouslymetcriteria' => 'privacy:metadata:essaygraderai_api:previouslymetcriteria',
                'attemptnumber' => 'privacy:metadata:essaygraderai_api:attemptnumber',
                'referencedocuments' => 'privacy:metadata:essaygraderai_api:referencedocuments',
                'attemptidentifiers' => 'privacy:metadata:essaygraderai_api:attemptidentifiers',
                'language' => 'privacy:metadata:essaygraderai_api:language',
                'markingguidance' => 'privacy:metadata:essaygraderai_api:markingguidance',
                'criteria' => 'privacy:metadata:essaygraderai_api:criteria',
            ],
            'privacy:metadata:essaygraderai_api'
        );

        // Bring your own AI: with it on, the question and answer go to the site's own AI provider instead.
        $collection->add_external_location_link(
            'byok_aiprovider',
            [
                'questiontext' => 'privacy:metadata:byok_aiprovider:questiontext',
                'answer' => 'privacy:metadata:byok_aiprovider:answer',
            ],
            'privacy:metadata:byok_aiprovider'
        );

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * @param int $userid The user to search.
     * @return contextlist The contextlist containing the list of contexts used in this plugin.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        $sql = "SELECT ctx.id
                  FROM {quiz_aigrader_attempt_ctx} ac
                  JOIN {quiz} q ON q.id = ac.quizid
                  JOIN {course_modules} cm ON cm.instance = q.id
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE ac.userid = :userid";
        $contextlist->add_from_sql($sql, [
            'modname' => 'quiz',
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $userid,
        ]);

        $sql = "SELECT ctx.id
                  FROM {quiz_aigrader_grading_logs} gl
                  JOIN {quiz} q ON q.id = gl.quizid
                  JOIN {course_modules} cm ON cm.instance = q.id
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE gl.graderid = :graderid";
        $contextlist->add_from_sql($sql, [
            'modname' => 'quiz',
            'contextlevel' => CONTEXT_MODULE,
            'graderid' => $userid,
        ]);

        // A decision record names the learner assessed and the assessor who decided it, and
        // either of them may hold the only record of that quiz in this plugin.
        $sql = "SELECT ctx.id
                  FROM {quiz_aigrader_decisions} d
                  JOIN {quiz} q ON q.id = d.quizid
                  JOIN {course_modules} cm ON cm.instance = q.id
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE d.userid = :learnerid OR d.graderid = :assessorid";
        $contextlist->add_from_sql($sql, [
            'modname' => 'quiz',
            'contextlevel' => CONTEXT_MODULE,
            'learnerid' => $userid,
            'assessorid' => $userid,
        ]);

        $sql = "SELECT ctx.id
                  FROM {quiz_aigrader_criteria} cr
                  JOIN {quiz} q ON q.id = cr.quizid
                  JOIN {course_modules} cm ON cm.instance = q.id
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE cr.confirmedby = :confirmedby AND cr.confirmedby > 0";
        $contextlist->add_from_sql($sql, [
            'modname' => 'quiz',
            'contextlevel' => CONTEXT_MODULE,
            'confirmedby' => $userid,
        ]);

        $sql = "SELECT ctx.id
                  FROM {quiz_aigrader_pending} p
                  JOIN {quiz} q ON q.id = p.quizid
                  JOIN {course_modules} cm ON cm.instance = q.id
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE p.userid = :learnerid OR p.graderid = :assessorid";
        $contextlist->add_from_sql($sql, [
            'modname' => 'quiz',
            'contextlevel' => CONTEXT_MODULE,
            'learnerid' => $userid,
            'assessorid' => $userid,
        ]);

        if (self::has_schedules($userid) || self::has_comments($userid)) {
            $contextlist->add_system_context();
        }

        return $contextlist;
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist The userlist containing the list of users who have data in this context.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();

        if ($context instanceof context_module) {
            $params = ['cmid' => $context->instanceid, 'modname' => 'quiz'];

            $sql = "SELECT ac.userid
                      FROM {quiz_aigrader_attempt_ctx} ac
                      JOIN {quiz} q ON q.id = ac.quizid
                      JOIN {course_modules} cm ON cm.instance = q.id
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                     WHERE cm.id = :cmid";
            $userlist->add_from_sql('userid', $sql, $params);

            $sql = "SELECT gl.graderid
                      FROM {quiz_aigrader_grading_logs} gl
                      JOIN {quiz} q ON q.id = gl.quizid
                      JOIN {course_modules} cm ON cm.instance = q.id
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                     WHERE cm.id = :cmid";
            $userlist->add_from_sql('graderid', $sql, $params);

            $sql = "SELECT d.userid
                      FROM {quiz_aigrader_decisions} d
                      JOIN {quiz} q ON q.id = d.quizid
                      JOIN {course_modules} cm ON cm.instance = q.id
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                     WHERE cm.id = :cmid";
            $userlist->add_from_sql('userid', $sql, $params);

            $sql = "SELECT d.graderid
                      FROM {quiz_aigrader_decisions} d
                      JOIN {quiz} q ON q.id = d.quizid
                      JOIN {course_modules} cm ON cm.instance = q.id
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                     WHERE cm.id = :cmid";
            $userlist->add_from_sql('graderid', $sql, $params);

            $sql = "SELECT cr.confirmedby
                      FROM {quiz_aigrader_criteria} cr
                      JOIN {quiz} q ON q.id = cr.quizid
                      JOIN {course_modules} cm ON cm.instance = q.id
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                     WHERE cm.id = :cmid AND cr.confirmedby > 0";
            $userlist->add_from_sql('confirmedby', $sql, $params);

            foreach (['userid', 'graderid'] as $field) {
                $sql = "SELECT p.$field
                          FROM {quiz_aigrader_pending} p
                          JOIN {quiz} q ON q.id = p.quizid
                          JOIN {course_modules} cm ON cm.instance = q.id
                          JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                         WHERE cm.id = :cmid";
                $userlist->add_from_sql($field, $sql, $params);
            }
        } else if ($context instanceof context_system) {
            $sql = "SELECT s.userid FROM {quiz_aigrader_schedules} s";
            $userlist->add_from_sql('userid', $sql, []);
            $sql = "SELECT c.userid FROM {quiz_aigrader_comments} c";
            $userlist->add_from_sql('userid', $sql, []);
        }
    }

    /**
     * Export all user data for the specified user, in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts to export information for.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof context_module) {
                $cm = get_coursemodule_from_id('quiz', $context->instanceid, 0, false, IGNORE_MISSING);
                if (!$cm) {
                    continue;
                }

                $records = $DB->get_records(
                    'quiz_aigrader_attempt_ctx',
                    ['quizid' => $cm->instance, 'userid' => $userid]
                );
                if ($records) {
                    $data = [];
                    foreach ($records as $record) {
                        $data[] = (object) [
                            'questionid' => $record->questionid,
                            'slot' => $record->slot,
                            'attemptnum' => $record->attemptnum,
                            'criteriamet' => $record->criteriamet,
                            'feedbacksummary' => $record->feedbacksummary,
                            'aicriteria' => $record->aicriteria ?? null,
                            'lastgrade' => $record->lastgrade,
                            'aigrade' => $record->aigrade ?? null,
                            'aicriteriamet' => $record->aicriteriamet ?? null,
                            'aifeedback' => $record->aifeedback ?? null,
                            'suggestedtime' => !empty($record->suggestedtime)
                                ? transform::datetime($record->suggestedtime) : null,
                            'humanreview' => transform::yesno($record->humanreview),
                            'autolocked' => transform::yesno($record->autolocked),
                            'timecreated' => transform::datetime($record->timecreated),
                            'timemodified' => transform::datetime($record->timemodified),
                        ];
                    }
                    writer::with_context($context)->export_data(
                        [get_string('privacy:path:attemptcontext', 'quiz_aigrader')],
                        (object) ['gradingcontext' => $data]
                    );
                }

                $logs = $DB->get_records(
                    'quiz_aigrader_grading_logs',
                    ['quizid' => $cm->instance, 'graderid' => $userid]
                );
                if ($logs) {
                    $data = [];
                    foreach ($logs as $log) {
                        $data[] = (object) [
                            'qubaid' => $log->qubaid,
                            'slot' => $log->slot,
                            'timegraded' => transform::datetime($log->timegraded),
                        ];
                    }
                    writer::with_context($context)->export_data(
                        [get_string('privacy:path:gradinglogs', 'quiz_aigrader')],
                        (object) ['gradinglogs' => $data]
                    );
                }

                // Assessment decisions: those about this user as the learner, and those this
                // user made as the assessor. Exported separately so each reads plainly.
                $decisionsets = [
                    'aslearner' => ['quizid' => $cm->instance, 'userid' => $userid],
                    'asassessor' => ['quizid' => $cm->instance, 'graderid' => $userid],
                ];
                foreach ($decisionsets as $role => $conditions) {
                    $decisions = $DB->get_records('quiz_aigrader_decisions', $conditions, 'timecreated ASC');
                    if (!$decisions) {
                        continue;
                    }
                    $data = [];
                    foreach ($decisions as $decision) {
                        $data[] = (object) [
                            'questionid' => $decision->questionid,
                            'slot' => $decision->slot,
                            'attemptnum' => $decision->attemptnum,
                            'maxmark' => $decision->maxmark,
                            'aimark' => $decision->aimark,
                            'finalmark' => $decision->finalmark,
                            'markchanged' => transform::yesno($decision->markchanged),
                            'feedbackchanged' => transform::yesno($decision->feedbackchanged),
                            'aifeedback' => $decision->aifeedback,
                            'finalfeedback' => $decision->finalfeedback,
                            'criteriamet' => $decision->criteriamet,
                            'humanreview' => transform::yesno($decision->humanreview),
                            'acknowledgement' => $decision->acknowledgement,
                            'reviewseconds' => $decision->reviewseconds,
                            'timecreated' => transform::datetime($decision->timecreated),
                        ];
                    }
                    writer::with_context($context)->export_data(
                        [
                            get_string('privacy:path:decisions', 'quiz_aigrader'),
                            get_string('privacy:path:decisions_' . $role, 'quiz_aigrader'),
                        ],
                        (object) ['decisions' => $data]
                    );
                }

                $pending = $DB->get_records_select(
                    'quiz_aigrader_pending',
                    'quizid = :quizid AND (userid = :learnerid OR graderid = :assessorid)',
                    ['quizid' => $cm->instance, 'learnerid' => $userid, 'assessorid' => $userid]
                );
                if ($pending) {
                    $data = [];
                    foreach ($pending as $p) {
                        $data[] = (object) [
                            'slot' => $p->slot,
                            'aslearner' => transform::yesno((int)$p->userid === (int)$userid),
                            'asassessor' => transform::yesno((int)$p->graderid === (int)$userid),
                            'suggestedmark' => $p->suggestedmark,
                            'suggestion' => $p->response,
                            'timecreated' => transform::datetime($p->timecreated),
                        ];
                    }
                    writer::with_context($context)->export_data(
                        [get_string('privacy:path:pending', 'quiz_aigrader')],
                        (object) ['pending' => $data]
                    );
                }

                $confirmations = $DB->get_records(
                    'quiz_aigrader_criteria',
                    ['quizid' => $cm->instance, 'confirmedby' => $userid]
                );
                if ($confirmations) {
                    $data = [];
                    foreach ($confirmations as $confirmation) {
                        $data[] = (object) [
                            'questionid' => $confirmation->questionid,
                            'criteria' => $confirmation->criteria,
                            'timeconfirmed' => transform::datetime($confirmation->timeconfirmed),
                        ];
                    }
                    writer::with_context($context)->export_data(
                        [get_string('privacy:path:criteria', 'quiz_aigrader')],
                        (object) ['criteria' => $data]
                    );
                }
            } else if ($context instanceof context_system) {
                $comments = $DB->get_records('quiz_aigrader_comments', ['userid' => $userid], 'timecreated ASC');
                if ($comments) {
                    $data = [];
                    foreach ($comments as $comment) {
                        $data[] = (object) [
                            'comment' => $comment->comment,
                            'timecreated' => transform::datetime($comment->timecreated),
                        ];
                    }
                    writer::with_context($context)->export_data(
                        [get_string('privacy:path:comments', 'quiz_aigrader')],
                        (object) ['comments' => $data]
                    );
                }

                $schedules = $DB->get_records('quiz_aigrader_schedules', ['userid' => $userid]);
                if ($schedules) {
                    $data = [];
                    foreach ($schedules as $schedule) {
                        $data[] = (object) [
                            'frequency' => $schedule->frequency,
                            'recipients' => $schedule->recipients,
                            'format' => $schedule->format,
                            'enabled' => transform::yesno($schedule->enabled),
                            'lastrun' => $schedule->lastrun ? transform::datetime($schedule->lastrun) : null,
                            'nextrun' => $schedule->nextrun ? transform::datetime($schedule->nextrun) : null,
                            'timecreated' => transform::datetime($schedule->timecreated),
                            'timemodified' => transform::datetime($schedule->timemodified),
                        ];
                    }
                    writer::with_context($context)->export_data(
                        [get_string('privacy:path:schedules', 'quiz_aigrader')],
                        (object) ['schedules' => $data]
                    );
                }
            }
        }
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * @param context $context The specific context to delete data for.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(context $context) {
        global $DB;

        if ($context instanceof context_module) {
            $cm = get_coursemodule_from_id('quiz', $context->instanceid, 0, false, IGNORE_MISSING);
            if (!$cm) {
                return;
            }
            $DB->delete_records('quiz_aigrader_attempt_ctx', ['quizid' => $cm->instance]);
            $DB->delete_records('quiz_aigrader_grading_logs', ['quizid' => $cm->instance]);
            $DB->delete_records('quiz_aigrader_decisions', ['quizid' => $cm->instance]);
            $DB->delete_records('quiz_aigrader_pending', ['quizid' => $cm->instance]);
            // Confirmed criteria are the quiz's marking setup and stay; who confirmed them goes.
            $DB->set_field('quiz_aigrader_criteria', 'confirmedby', 0, ['quizid' => $cm->instance]);
        } else if ($context instanceof context_system) {
            $DB->delete_records('quiz_aigrader_schedules');
            $DB->delete_records('quiz_aigrader_comments');
        }
    }

    /**
     * Delete all user data for the specified user, in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts and user information to delete information for.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof context_module) {
                $cm = get_coursemodule_from_id('quiz', $context->instanceid, 0, false, IGNORE_MISSING);
                if (!$cm) {
                    continue;
                }
                $DB->delete_records(
                    'quiz_aigrader_attempt_ctx',
                    ['quizid' => $cm->instance, 'userid' => $userid]
                );
                $DB->delete_records(
                    'quiz_aigrader_grading_logs',
                    ['quizid' => $cm->instance, 'graderid' => $userid]
                );
                // A decision row names the learner assessed and the grader who approved it. The
                // learner's request removes it. The grader's request removes the grader from
                // it but keeps the record, which is the learner's evidence of how a result was
                // reached.
                $DB->delete_records(
                    'quiz_aigrader_decisions',
                    ['quizid' => $cm->instance, 'userid' => $userid]
                );
                $DB->set_field(
                    'quiz_aigrader_decisions',
                    'acknowledgement',
                    null,
                    ['quizid' => $cm->instance, 'graderid' => $userid]
                );
                $DB->set_field(
                    'quiz_aigrader_decisions',
                    'graderid',
                    0,
                    ['quizid' => $cm->instance, 'graderid' => $userid]
                );
                $DB->set_field(
                    'quiz_aigrader_criteria',
                    'confirmedby',
                    0,
                    ['quizid' => $cm->instance, 'confirmedby' => $userid]
                );
                // A waiting suggestion is only a draft: either person's request removes it.
                $DB->delete_records_select(
                    'quiz_aigrader_pending',
                    'quizid = :quizid AND (userid = :learnerid OR graderid = :assessorid)',
                    ['quizid' => $cm->instance, 'learnerid' => $userid, 'assessorid' => $userid]
                );
            } else if ($context instanceof context_system) {
                $DB->delete_records('quiz_aigrader_schedules', ['userid' => $userid]);
                $DB->delete_records('quiz_aigrader_comments', ['userid' => $userid]);
            }
        }
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved context and user information to delete information for.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        $context = $userlist->get_context();
        $userids = $userlist->get_userids();

        if (empty($userids)) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);

        if ($context instanceof context_module) {
            $cm = get_coursemodule_from_id('quiz', $context->instanceid, 0, false, IGNORE_MISSING);
            if (!$cm) {
                return;
            }
            $params = array_merge($inparams, ['quizid' => $cm->instance]);
            $DB->delete_records_select(
                'quiz_aigrader_attempt_ctx',
                "quizid = :quizid AND userid {$insql}",
                $params
            );
            $DB->delete_records_select(
                'quiz_aigrader_grading_logs',
                "quizid = :quizid AND graderid {$insql}",
                $params
            );
            $DB->delete_records_select(
                'quiz_aigrader_decisions',
                "quizid = :quizid AND userid {$insql}",
                $params
            );
            $DB->set_field_select(
                'quiz_aigrader_decisions',
                'acknowledgement',
                null,
                "quizid = :quizid AND graderid {$insql}",
                $params
            );
            $DB->set_field_select(
                'quiz_aigrader_decisions',
                'graderid',
                0,
                "quizid = :quizid AND graderid {$insql}",
                $params
            );
            $DB->set_field_select(
                'quiz_aigrader_criteria',
                'confirmedby',
                0,
                "quizid = :quizid AND confirmedby {$insql}",
                $params
            );
            [$insql2, $inparams2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'g');
            $DB->delete_records_select(
                'quiz_aigrader_pending',
                "quizid = :quizid AND (userid {$insql} OR graderid {$insql2})",
                array_merge($params, $inparams2)
            );
        } else if ($context instanceof context_system) {
            $DB->delete_records_select('quiz_aigrader_schedules', "userid {$insql}", $inparams);
            $DB->delete_records_select('quiz_aigrader_comments', "userid {$insql}", $inparams);
        }
    }

    /**
     * Export the saved filter preferences for the specified user.
     *
     * The grading-screen date range is stored one preference per course module, so those
     * are looked up by name prefix rather than from a fixed list.
     *
     * @param int $userid The user whose preferences should be exported.
     * @return void
     */
    public static function export_user_preferences(int $userid) {
        $simple = [
            'quiz_aigrader_report_startdate' => 'privacy:preference:reportstartdate',
            'quiz_aigrader_report_enddate' => 'privacy:preference:reportenddate',
            'quiz_aigrader_report_graderid' => 'privacy:preference:reportgraderid',
            'quiz_aigrader_groupby' => 'privacy:preference:groupby',
            'quiz_aigrader_openall' => 'privacy:preference:openall',
            'quiz_aigrader_order' => 'privacy:preference:order',
            'quiz_aigrader_critcheck_folded' => 'privacy:preference:critcheckfolded',
        ];

        foreach ($simple as $name => $stringid) {
            $value = get_user_preferences($name, null, $userid);
            if ($value !== null) {
                writer::export_user_preference(
                    'quiz_aigrader',
                    $name,
                    $value,
                    get_string($stringid, 'quiz_aigrader')
                );
            }
        }

        foreach (self::get_date_filter_preferences($userid) as $name => $value) {
            writer::export_user_preference(
                'quiz_aigrader',
                $name,
                $value,
                get_string('privacy:preference:datefilter', 'quiz_aigrader')
            );
        }
    }

    /**
     * Every per-course-module grading date filter preference held for a user.
     *
     * @param int $userid The user to look up.
     * @return array Preference name to stored value.
     */
    protected static function get_date_filter_preferences(int $userid): array {
        global $DB;

        $like = $DB->sql_like('name', ':pattern');
        $records = $DB->get_records_select(
            'user_preferences',
            "userid = :userid AND {$like}",
            [
                'userid' => $userid,
                'pattern' => $DB->sql_like_escape('quiz_aigrader_date') . '%',
            ],
            '',
            'id, name, value'
        );

        $found = [];
        foreach ($records as $record) {
            $found[$record->name] = $record->value;
        }

        return $found;
    }

    /**
     * Whether the given user has saved any feedback comments.
     *
     * @param int $userid The user to check.
     * @return bool True if the user has at least one comment.
     */
    protected static function has_comments(int $userid): bool {
        global $DB;
        return $DB->record_exists('quiz_aigrader_comments', ['userid' => $userid]);
    }

    /**
     * Whether the given user owns any scheduled report configuration.
     *
     * @param int $userid The user to check.
     * @return bool True if the user has at least one schedule.
     */
    protected static function has_schedules(int $userid): bool {
        global $DB;
        return $DB->record_exists('quiz_aigrader_schedules', ['userid' => $userid]);
    }
}
