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
 * Decides the language a learner's feedback is written in.
 *
 * Until 5.1.7 the site setting default_feedback_language was saved and never read. A quiz
 * with no language of its own fell back to the assessor's interface language in the browser
 * and to a hardcoded 'en' on the server, so two assessors marking one cohort could produce
 * feedback in two languages. There is now one rule, here:
 *
 * 1. the language the quiz's own dropdown asked for;
 * 2. else the site default;
 * 3. and, only where the site default is "Learner's preferred language", the learner's own
 *    Moodle language, read from their user record. Never the assessor's.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class language {
    /** The site default that means "write in each learner's own language". */
    public const LEARNER = 'learner';

    /**
     * The site default, as stored.
     *
     * Unset is read as LEARNER, which is the value the setting declares as its default.
     *
     * @return string LEARNER or a language code.
     */
    public static function site_default(): string {
        $value = get_config('quiz_aigrader', 'default_feedback_language');
        $value = clean_param((string)$value, PARAM_ALPHANUMEXT);
        return $value === '' ? self::LEARNER : $value;
    }

    /**
     * The language a quiz with nothing chosen starts from.
     *
     * Empty when the site follows the learner: the quiz then has no single language, and the
     * server resolves one per response.
     *
     * @return string A language code, or '' to follow the learner.
     */
    public static function quiz_default(): string {
        $site = self::site_default();
        return $site === self::LEARNER ? '' : $site;
    }

    /**
     * Convert a Moodle language pack name to the code the grading service expects.
     *
     * 'en_au' becomes 'en-AU', 'zh_cn' becomes 'zh-CN', 'fr' stays 'fr'. Variant suffixes
     * such as the '_k12' in 'en_us_k12' are dropped.
     *
     * @param string $moodlelang A Moodle language pack name.
     * @return string
     */
    public static function normalise(string $moodlelang): string {
        $parts = explode('_', strtolower(trim($moodlelang)));
        $code = $parts[0] ?? '';
        if ($code === '') {
            return 'en';
        }
        if (isset($parts[1]) && preg_match('/^[a-z]{2}$/', $parts[1])) {
            $code .= '-' . strtoupper($parts[1]);
        }
        return $code;
    }

    /**
     * The learner's own Moodle language, falling back to the site's language.
     *
     * @param int $userid The learner.
     * @return string
     */
    public static function for_learner(int $userid): string {
        global $CFG, $DB;

        $lang = '';
        if ($userid > 0) {
            $lang = (string)$DB->get_field('user', 'lang', ['id' => $userid]);
        }
        // The learner's stated preference stands even if its language pack has since been
        // removed from the site: the grading service writes the language, not Moodle.
        if ($lang === '') {
            $lang = (string)($CFG->lang ?? 'en');
        }
        return self::normalise($lang);
    }

    /**
     * The language one response's feedback is written in.
     *
     * @param string $requested What the quiz asked for; '' when it asked for nothing.
     * @param int $learnerid The learner whose response is being marked.
     * @return string
     */
    public static function resolve(string $requested, int $learnerid): string {
        $requested = clean_param($requested, PARAM_ALPHANUMEXT);
        if ($requested !== '' && $requested !== self::LEARNER) {
            return $requested;
        }
        $site = self::site_default();
        if ($site !== self::LEARNER) {
            return $site;
        }
        return self::for_learner($learnerid);
    }
}
