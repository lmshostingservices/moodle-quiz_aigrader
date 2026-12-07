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
 * How the marking queue is ordered and summarised for the grader.
 *
 * The queue is one row per answer. A grader works through it in one of two ways: a learner at a
 * time (every answer that person gave, then the next person), or a question at a time (every
 * answer to question 1, then question 2), which keeps one marking guide in mind for a whole run.
 * This class holds those rules so the page and the tests agree on them.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class queue {
    /** Group the queue by learner: each person's answers together. */
    public const BY_STUDENT = 'student';

    /** Group the queue by question: every answer to one question together. */
    public const BY_QUESTION = 'question';

    /** The user preference that remembers the grader's choice. */
    public const PREF = 'quiz_aigrader_groupby';

    /** Answers in each group in name (or question) order. */
    public const ORDER_NAME = 'name';

    /** Answers in each group from the highest suggested mark down, unsuggested last. */
    public const ORDER_MARK = 'mark';

    /** The user preference that remembers the order chosen. */
    public const PREF_ORDER = 'quiz_aigrader_order';

    /** The user preference that remembers whether every answer opens at once. */
    public const PREF_OPENALL = 'quiz_aigrader_openall';

    /**
     * Whether every answer on the page opens at once, remembered per grader.
     *
     * A choice made on the page is saved, so the queue opens the way the grader left it.
     *
     * @param string $requested The openall parameter on this request: '1', '0', or '' when absent.
     * @return bool True when every answer should start open.
     */
    public static function open_all(string $requested): bool {
        if ($requested === '1' || $requested === '0') {
            if ((string)get_user_preferences(self::PREF_OPENALL, '0') !== $requested) {
                set_user_preference(self::PREF_OPENALL, $requested);
            }
            return $requested === '1';
        }
        return (string)get_user_preferences(self::PREF_OPENALL, '0') === '1';
    }

    /**
     * The grouping to use: the one asked for on this request, else the grader's last choice.
     *
     * A choice made on the page is remembered, so the queue opens the way the grader left it.
     *
     * @param string $requested The groupby parameter on this request, '' when absent.
     * @return string BY_STUDENT or BY_QUESTION.
     */
    public static function grouping(string $requested): string {
        if (in_array($requested, [self::BY_STUDENT, self::BY_QUESTION], true)) {
            if (get_user_preferences(self::PREF, self::BY_STUDENT) !== $requested) {
                set_user_preference(self::PREF, $requested);
            }
            return $requested;
        }
        $saved = (string)get_user_preferences(self::PREF, self::BY_STUDENT);
        return $saved === self::BY_QUESTION ? self::BY_QUESTION : self::BY_STUDENT;
    }

    /**
     * The order of answers within each group, remembered per grader.
     *
     * @param string $requested The order parameter on this request, '' when absent.
     * @return string ORDER_NAME or ORDER_MARK.
     */
    public static function order(string $requested): string {
        if (in_array($requested, [self::ORDER_NAME, self::ORDER_MARK], true)) {
            if (get_user_preferences(self::PREF_ORDER, self::ORDER_NAME) !== $requested) {
                set_user_preference(self::PREF_ORDER, $requested);
            }
            return $requested;
        }
        return get_user_preferences(self::PREF_ORDER, self::ORDER_NAME) === self::ORDER_MARK
            ? self::ORDER_MARK : self::ORDER_NAME;
    }

    /**
     * Order the rows for the chosen grouping.
     *
     * By learner: name, then question. By question: question, then name. Rows that tie keep the
     * order of their attempt, so a resubmission sits after the first attempt.
     *
     * By suggested mark (ORDER_MARK), the answers inside each group run from the highest
     * suggested mark down, so like answers sit together for moderation; answers without a
     * suggestion yet come last.
     *
     * @param array $rows Rows with fullname, slot and qubaid.
     * @param string $groupby BY_STUDENT or BY_QUESTION.
     * @param string $order ORDER_NAME or ORDER_MARK.
     * @param array $marks Suggested percentages keyed "qubaid-slot", for ORDER_MARK.
     * @return array The rows in order.
     */
    public static function sort(array $rows, string $groupby, string $order = self::ORDER_NAME, array $marks = []): array {
        usort($rows, function ($a, $b) use ($groupby, $order, $marks) {
            $byname = strcasecmp((string)$a['fullname'], (string)$b['fullname']);
            $byslot = (int)$a['slot'] <=> (int)$b['slot'];
            if ($order === self::ORDER_MARK) {
                $ma = $marks[(int)$a['qubaid'] . '-' . (int)$a['slot']] ?? -1;
                $mb = $marks[(int)$b['qubaid'] . '-' . (int)$b['slot']] ?? -1;
                $bymark = $mb <=> $ma;
                $primary = $groupby === self::BY_QUESTION ? [$byslot, $bymark, $byname] : [$byname, $bymark, $byslot];
            } else {
                $primary = $groupby === self::BY_QUESTION ? [$byslot, $byname] : [$byname, $byslot];
            }
            foreach ($primary as $c) {
                if ($c !== 0) {
                    return $c;
                }
            }
            return (int)$a['qubaid'] <=> (int)$b['qubaid'];
        });
        return $rows;
    }

    /**
     * One entry per essay question in the quiz, with how many answers to it are still waiting.
     *
     * A question with nothing waiting is still listed, as all marked: that is the news the grader
     * wants when working a question at a time.
     *
     * @param array $rows The queue: rows with slot.
     * @param int[] $slots Every essay slot in the quiz, in order.
     * @return array[] Each with slot, number (1-based position among the essay questions) and left.
     */
    public static function question_counts(array $rows, array $slots): array {
        $left = array_fill_keys(array_map('intval', $slots), 0);
        foreach ($rows as $r) {
            $slot = (int)$r['slot'];
            $left[$slot] = ($left[$slot] ?? 0) + 1;
        }
        ksort($left);
        $out = [];
        $n = 0;
        foreach ($left as $slot => $count) {
            $out[] = ['slot' => $slot, 'number' => ++$n, 'left' => $count];
        }
        return $out;
    }

    /**
     * Restrict the queue to one question.
     *
     * @param array $rows The queue.
     * @param int $slot The slot to keep, 0 for every question.
     * @return array The rows for that question.
     */
    public static function only_question(array $rows, int $slot): array {
        if ($slot <= 0) {
            return $rows;
        }
        return array_values(array_filter($rows, function ($r) use ($slot) {
            return (int)$r['slot'] === $slot;
        }));
    }

    /**
     * The learner a filtered queue belongs to, when every row left is the same person.
     *
     * Searching a name usually leaves one learner's answers, and the grader is then told so in
     * words ("Showing 4 of 32 answers for Grace Ellis") rather than left to count rows.
     *
     * @param array $rows The filtered rows, with userid and fullname.
     * @return string|null Their name, or null when the rows belong to nobody or to several people.
     */
    public static function one_learner(array $rows): ?string {
        $names = [];
        foreach ($rows as $r) {
            $names[(int)$r['userid']] = (string)$r['fullname'];
        }
        return count($names) === 1 ? reset($names) : null;
    }
}
