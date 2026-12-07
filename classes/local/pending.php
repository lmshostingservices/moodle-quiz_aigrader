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

/**
 * AI suggestions waiting for an assessor's decision.
 *
 * A suggestion used to live only on the page that asked for it: reloading, moving to the
 * next page or coming back the next day lost it, and the credit it cost was spent again
 * to see it a second time. It is now kept here until the answer is approved, and the
 * marking screen shows it again wherever the answer appears.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pending {
    /** @var string The table. */
    const TABLE = 'quiz_aigrader_pending';

    /**
     * Keep a suggestion until the answer is approved, replacing any earlier one for it.
     *
     * @param int $quizid The quiz.
     * @param int $qubaid The question usage.
     * @param int $slot The slot.
     * @param int $questionattemptid The question attempt the suggestion is for.
     * @param int $userid The learner.
     * @param int $graderid The assessor who asked.
     * @param array $response The suggestion as returned to the marking screen.
     * @return void
     */
    public static function save(
        int $quizid,
        int $qubaid,
        int $slot,
        int $questionattemptid,
        int $userid,
        int $graderid,
        array $response
    ): void {
        global $DB;
        $mark = isset($response['grade100']) && is_numeric($response['grade100']) ? (float)$response['grade100'] : null;
        // Nothing that is about one request (credits left, the request id) is worth keeping.
        unset($response['credits'], $response['requestid']);
        $record = (object)[
            'quizid' => $quizid,
            'qubaid' => $qubaid,
            'slot' => $slot,
            'questionattemptid' => $questionattemptid,
            'userid' => $userid,
            'graderid' => $graderid,
            'suggestedmark' => $mark,
            'response' => json_encode($response),
            'timecreated' => time(),
        ];
        $existing = $DB->get_record(self::TABLE, ['qubaid' => $qubaid, 'slot' => $slot], 'id');
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE, $record);
        } else {
            $DB->insert_record(self::TABLE, $record);
        }
    }

    /**
     * The suggestions waiting for a quiz, keyed qubaid-slot.
     *
     * A suggestion is only returned for the question attempt it was made for, so a
     * regraded or replaced attempt never shows a suggestion for different work.
     *
     * @param int $quizid The quiz.
     * @param array $rows Queue rows with qubaid, slot and questionattemptid.
     * @return array Map of "qubaid-slot" to the stored response.
     */
    public static function for_rows(int $quizid, array $rows): array {
        global $DB;
        if (!$rows) {
            return [];
        }
        $want = [];
        foreach ($rows as $r) {
            $want[(int)$r['qubaid'] . '-' . (int)$r['slot']] = (int)($r['questionattemptid'] ?? 0);
        }
        $out = [];
        $records = $DB->get_recordset(self::TABLE, ['quizid' => $quizid], '', 'id, qubaid, slot, questionattemptid, response');
        foreach ($records as $rec) {
            $key = (int)$rec->qubaid . '-' . (int)$rec->slot;
            if (!isset($want[$key]) || ($want[$key] && $want[$key] !== (int)$rec->questionattemptid)) {
                continue;
            }
            $response = json_decode($rec->response, true);
            if (is_array($response)) {
                $out[$key] = $response;
            }
        }
        $records->close();
        return $out;
    }

    /**
     * Suggested marks (as a percentage) for a quiz, keyed qubaid-slot, for ordering the queue.
     *
     * @param int $quizid The quiz.
     * @return array Map of "qubaid-slot" to the suggested percentage.
     */
    public static function marks(int $quizid): array {
        global $DB;
        $out = [];
        $records = $DB->get_recordset(self::TABLE, ['quizid' => $quizid], '', 'id, qubaid, slot, suggestedmark');
        foreach ($records as $rec) {
            if ($rec->suggestedmark !== null) {
                $out[(int)$rec->qubaid . '-' . (int)$rec->slot] = (float)$rec->suggestedmark;
            }
        }
        $records->close();
        return $out;
    }

    /**
     * Forget the suggestion for an answer, once it has been decided.
     *
     * @param int $qubaid The question usage.
     * @param int $slot The slot.
     * @return void
     */
    public static function clear(int $qubaid, int $slot): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['qubaid' => $qubaid, 'slot' => $slot]);
    }
}
