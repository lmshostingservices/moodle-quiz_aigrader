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
 * Feedback comments an assessor keeps to reuse.
 *
 * Each assessor has their own list, used across every quiz they mark.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class comments {
    /** @var string The table. */
    const TABLE = 'quiz_aigrader_comments';

    /** @var int The most comments one assessor keeps. */
    const MAX = 50;

    /** @var int The longest comment kept, in characters. */
    const MAXLENGTH = 2000;

    /**
     * One assessor's saved comments, newest first.
     *
     * @param int $userid The assessor.
     * @return array List of ['id' => int, 'comment' => string].
     */
    public static function list(int $userid): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records(self::TABLE, ['userid' => $userid], 'timecreated DESC, id DESC', 'id, comment') as $r) {
            $out[] = ['id' => (int)$r->id, 'comment' => (string)$r->comment];
        }
        return $out;
    }

    /**
     * Save a comment for an assessor. The same text twice is kept once.
     *
     * @param int $userid The assessor.
     * @param string $comment The text.
     * @return array The assessor's comments after saving.
     */
    public static function add(int $userid, string $comment): array {
        global $DB;
        $comment = trim(\core_text::substr($comment, 0, self::MAXLENGTH));
        if ($comment === '') {
            return self::list($userid);
        }
        foreach (self::list($userid) as $existing) {
            if ($existing['comment'] === $comment) {
                return self::list($userid);
            }
        }
        $DB->insert_record(self::TABLE, (object)['userid' => $userid, 'comment' => $comment, 'timecreated' => time()]);
        // Keep the list to a size that still fits on screen: the oldest go first.
        $all = self::list($userid);
        foreach (array_slice($all, self::MAX) as $old) {
            $DB->delete_records(self::TABLE, ['id' => $old['id'], 'userid' => $userid]);
        }
        return self::list($userid);
    }

    /**
     * Remove one of an assessor's comments.
     *
     * @param int $userid The assessor; only their own comment is removed.
     * @param int $id The comment.
     * @return array The assessor's comments after removing it.
     */
    public static function delete(int $userid, int $id): array {
        global $DB;
        $DB->delete_records(self::TABLE, ['id' => $id, 'userid' => $userid]);
        return self::list($userid);
    }
}
