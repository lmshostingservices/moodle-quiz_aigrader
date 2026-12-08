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
 * AI Essay Grader marking screen.
 *
 * Handles:
 *  - Fetching credits
 *  - Grading individual essays
 *  - Grading all essays
 *  - Expand/collapse answers
 *
 * @module     quiz_aigrader/aigrader
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['jquery', 'core/ajax', 'core/str', 'core/notification', 'core/log'],
    function($, Ajax, Str, Notification, Log) {

    let config = {};
    let strings = {};

    // Class lists for the buttons and badges built in the template literals below.
    //
    // They live here, rather than inline, because Moodle's line-length limit would
    // otherwise force a class attribute to be wrapped across two lines, and a wrapped
    // attribute puts the newline and its indentation into the rendered HTML. The
    // browser forgives that in a class list, but it is still several hundred stray
    // characters on every graded row, so the limit is met by naming the lists instead.
    const BADGE_PILL = 'mds-badge mds-badge--pill';
    const BADGE_PILL_SUBTLE = BADGE_PILL + ' mds-badge--subtle mds-badge--secondary';
    const BTN_SM_OUTLINE = 'mds-btn btn btn-outline-secondary mds-btn--size-sm aigrader-btn'
        + ' aigrader-btn-sm aigrader-btn-outline';
    const BTN_SM_PRIMARY = 'mds-btn btn btn-primary mds-btn--size-sm aigrader-btn'
        + ' aigrader-btn-sm aigrader-btn-primary';
    const BTN_MD_PRIMARY = 'mds-btn btn btn-primary mds-btn--size-md aigrader-btn'
        + ' aigrader-btn-primary';

    /**
     * Write a diagnostic line, if the site is in developer debug mode.
     *
     * Diagnostic logging, off unless the site is in developer debug mode.
     * These lines carry the graded response and the feedback written about it. That is a
     * learner's work, so it does not belong in the browser console of every assessor on a
     * production site; and core/log is Moodle's own logger, which is what a reviewer
     * expects to see rather than a bare console call.
     *
     * @param {String} msg What happened.
     * @param {*} [data] The payload to log beside it.
     * @return {void}
     */
    function log(msg, data) {
        if (!config.debug) {
            return;
        }
        Log.debug('[AI Essay Grader] ' + msg, data ?? '');
    }

    /**
     * Show or hide the full-screen progress overlay.
     *
     * @param {Boolean} show True to show the overlay, false to hide it.
     * @param {String} [text] The message to show while it is up.
     * @return {void}
     */
    function showLoading(show, text) {
        const $overlay = $('#aigrader-loading');
        if (!$overlay.length) {
            return;
        }

        if (show) {
            $overlay.find('.aigrader-loading-text').text(text || strings.processing);
            $overlay.addClass('is-visible');
        } else {
            $overlay.removeClass('is-visible');
        }
    }

    /**
     * Replace any current alert with a new one above the report.
     *
     * @param {String} type One of success, warning, error or info; selects the icon and colour.
     * @param {String} title The heading, already translated.
     * @param {String} message The body, which may have come from the grading service.
     * @return {void}
     */
    /**
     * An MDS-shaped alert.
     *
     * @param {String} type    info, success, warning or error
     * @param {String} title   what happened, never repeating the type in words
     * @param {String} message the detail, escaped
     * @param {Object} [opts]  {action: {url, label}} to make it actionable,
     *                         {persist: true} to keep it until the page changes
     */
    function showAlert(type, title, message, opts) {
        opts = opts || {};
        $('.aigrader-alert').remove();

        const typeClass = 'aigrader-alert-' + type;

        let icon = '';
        if (type === 'error') {
            icon = '<circle cx="12" cy="12" r="10"></circle>' +
                   '<line x1="9" y1="9" x2="15" y2="15"></line>' +
                   '<line x1="15" y1="9" x2="9" y2="15"></line>';
        } else if (type === 'success') {
            icon = '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>' +
                   '<polyline points="22 4 12 14.01 9 11.01"/>';
        } else {
            icon = '<circle cx="12" cy="12" r="10"></circle>' +
                   '<line x1="12" y1="8" x2="12" y2="12"></line>' +
                   '<line x1="12" y1="16" x2="12.01" y2="16"></line>';
        }

        const html =
            `<div class="aigrader-alert ${typeClass} ag-flex-center ag-gap-md">
                <svg class="aigrader-alert-icon ag-icon-md ag-icon-fixed" xmlns="http://www.w3.org/2000/svg"
                     viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    ${icon}
                </svg>
                <div class="aigrader-alert-content">
                    <p class="aigrader-alert-title">${escapeHtml(title)}</p>
                    <p class="aigrader-alert-message">${escapeHtml(message)}</p>
                    ${opts.action ? `<p class="aigrader-alert-action">` +
                        `<a href="${escapeHtml(opts.action.url)}">` +
                        `${escapeHtml(opts.action.label)}</a></p>` : ''}
                </div>
            </div>`;

        $('.aigrader-header').after(html);

        // A state the person has to act on stays until they do. Only transient messages
        // time out, and 4 seconds is already short for anything worth reading.
        if (!opts.persist) {
            setTimeout(() => {
                $('.aigrader-alert').fadeOut(300, function() {
                    $(this).remove();
                });
            }, 6000);
        }
    }

    /**
     * Update the credits badge in the report header.
     *
     * @param {Number} credits Credits remaining.
     * @param {Boolean} [isUnlimited] True for an unmetered site, which shows an infinity symbol.
     * @param {Boolean} [byok] True when essays are graded on the site's own AI (no credits used).
     * @return {void}
     */
    function updateCredits(credits, isUnlimited, byok) {
        const badge = $('#aigrader-credits-badge');
        const count = $('#aigrader-credits-count');

        // Bring your own API key: no credits are counted, so say whose AI is used instead.
        if (byok) {
            badge.find('.aigrader-credits-label').text(strings.byok_badge_label);
            badge.find('.aigrader-credits-icon i').attr('class', 'fa-solid fa-key ag-icon-xs');
            count.text(strings.byok_badge_value);
            badge.removeClass('aigrader-credits-low aigrader-credits-empty')
                .addClass('aigrader-credits-unlimited aigrader-credits-byok');
            badge.attr('title', strings.byok_badge_title);
            return;
        }

        // Display "infinity" for unlimited credits
        if (isUnlimited || credits === -1) {
            count.text('infinity');
            badge.removeClass('aigrader-credits-low aigrader-credits-empty');
            badge.addClass('aigrader-credits-unlimited');
            return;
        }

        count.text(credits);

        badge.removeClass('aigrader-credits-low aigrader-credits-empty aigrader-credits-unlimited');

        if (credits === 0) {
            badge.addClass('aigrader-credits-empty');
        } else if (credits < 10) {
            badge.addClass('aigrader-credits-low');
        }
    }

    /**
     * Ask the server how many credits are left and update the badge.
     * @return {void}
     */
    function fetchCredits() {
        log('Fetching credits...');
        log('Using ajaxurl:', config.ajaxurl);

        $.post(config.ajaxurl, {
            action: 'credits_status',
            cmid: config.cmid,
            sesskey: config.sesskey
        }, null, 'json')
        .done(resp => {
            log('Credits response:', resp);

            if (resp.ok) {
                updateCredits(resp.credits, resp.isUnlimited, resp.byok);
                $('#aigrader-credits-badge').show();
            } else if (resp.error_code === 'NOT_CONFIGURED') {
                // A site that has not been set up yet is not a failure, so it is not
                // titled as one. MDS: an alert does not repeat its type in words.
                $('#aigrader-credits-badge').hide();
                showAlert(
                    'warning',
                    strings.setup_needed,
                    resp.message || strings.error_fetching_credits,
                    {
                        persist: true,
                        action: resp.setupurl
                            ? {url: resp.setupurl, label: strings.setup_open} : null
                    }
                );
            } else {
                $('#aigrader-credits-badge').hide();
                showAlert('warning', strings.error_fetching_credits_title, resp.message
                    || strings.error_fetching_credits);
            }
        })
        .fail(() => {
            $('#aigrader-credits-badge').hide();
            showAlert('error', strings.error, strings.error_connection);
        });
    }


    /* ---------------------------------------------------------
     * Feedback section headings
     *
     * One place decides what counts as a heading and which kind it is. Both the renderer
     * and the full-marks filter below call this, so there is no way for them to disagree
     * about where a section starts.
     * --------------------------------------------------------- */

    // Lines longer than this are prose, not headings. Without the limit a sentence such as
    // "There are no significant areas for improvement" opens a second improvements section.
    const HEADING_MAX_LENGTH = 80;

    // What may precede a heading's words: whitespace, list and quote markers, and emoji. The
    // grading service writes its headings with a leading emoji ("\u{1F44D} What you did well",
    // "\u{1F4C9} Areas for improvement", "\u{1F4A1} Suggestions for next time"); without
    // emoji here no heading was recognised, the card fell back to flat text and the
    // full-marks policy had no sections to filter.
    const HEADING_LEAD = /^(?:[\s*#>\-\u2022]|\p{Extended_Pictographic}|[\u{1F3FB}-\u{1F3FF}]|\uFE0E|\uFE0F|\u200D)+/u;

    /**
     * Classify one line.
     *
     * @param {String} line Trimmed line of feedback text.
     * @return {String|null} 'success', 'warning', 'info', or null when it is not a heading.
     */
    function detectSectionType(line) {
        if (line.length > HEADING_MAX_LENGTH) {
            return null;
        }

        // A heading is not a sentence. Requiring heading shape stops a line such as
        // "Your answer has real strengths." from opening a section mid-prose - which in
        // 'strengths' mode was actively harmful, because a spurious success heading
        // appearing after an improvements heading reset the filter and let the remaining
        // improvement text through to a learner on full marks.
        const bare = line.replace(HEADING_LEAD, '').replace(/[:\uff1a]\s*$/, '').trim();
        if (bare === '' || /[.!?\u3002\uff01\uff1f]$/.test(bare)) {
            return null;
        }

        if (/^(\[thumbs-up\]|what you did well|strengths|good work|well done)/i.test(bare)) {
            return 'success';
        }
        if (/^(\[chart-down\]|what needs improvement|areas? (for|of|to) improve(ment)?|improvements?|needs work|could improve)/i
                .test(bare)) {
            return 'warning';
        }
        if (/^(\[tip\]|\u2753|how to improve|suggestions|recommendations|next steps|tips|kaizen-houhou|kaizen-kaitou)/iu
                .test(bare)) {
            return 'info';
        }
        return null;
    }

    // Bullet markers the grading service may put in front of an item: list markers, round
    // bullets and the coloured circle emoji it uses to colour-code each section.
    const BULLET_LEAD = /^(?:[\s*\-•●○◦⚪⚫⬤]|[\u{1F534}\u{1F535}]|[\u{1F7E0}-\u{1F7EB}]|️)+/u;

    /**
     * Turn the grading service's feedback into clean text for the assessor to edit.
     *
     * The service writes headings with an emoji and colour-codes every item with a coloured
     * circle. The card already shows the sections in colour, so the text box carries plain
     * headings and plain bullets: easier to read and edit, and nothing decorative reaches
     * the learner. A blank line separates the sections.
     *
     * @param {String} text Feedback as the service returned it.
     * @return {String} The same feedback with plain headings and bullets.
     */
    function cleanFeedbackText(text) {
        if (typeof text !== 'string' || text === '') {
            return text;
        }
        const out = [];
        for (const raw of text.split('\n')) {
            const line = raw.trim();
            if (line === '') {
                if (out.length && out[out.length - 1] !== '') {
                    out.push('');
                }
                continue;
            }
            if (detectSectionType(line) !== null) {
                if (out.length && out[out.length - 1] !== '') {
                    out.push('');
                }
                out.push(line.replace(HEADING_LEAD, '').replace(/[:：]\s*$/, '').trim());
                continue;
            }
            const bare = line.replace(BULLET_LEAD, '').trim();
            out.push(bare !== line && bare !== '' ? '• ' + bare : line);
        }
        return out.join('\n').trim();
    }

    /**
     * Lay out the saved summary of a previous attempt.
     *
     * The summary is plain text taken from the approved feedback: a criterion line such as
     * "Defines active listening 0 / 2" followed by its comment. Shown as raw text it read as
     * a wall of lines; here each criterion becomes a row with its score in a pill, its comment
     * underneath, and the repeated "marked against ... criteria" heading is dropped (the wording
     * before 5.3.0 included, so older feedback is handled too).
     *
     * @param {String} text The saved summary.
     * @return {String} HTML.
     */
    function renderPreviousSummary(text) {
        const SCORE = /^(.+?)\s+(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/;
        let html = '';
        let open = false;
        const close = () => {
            if (open) {
                html += '</div>';
                open = false;
            }
        };
        for (const raw of String(text || '').split('\n')) {
            const line = raw.trim();
            if (line === '' || /marked against (your grading criteria|the criteria for this question)/i.test(line)) {
                continue;
            }
            const m = line.match(SCORE);
            if (m) {
                close();
                const full = parseFloat(m[2]) >= parseFloat(m[3]);
                html += '<div class="aigrader-prev-crit"><div class="aigrader-prev-crit-head">'
                    + '<span>' + escapeHtml(m[1]) + '</span>'
                    + '<span class="aigrader-prev-score ' + (full ? 'is-full' : 'is-short') + '">'
                    + escapeHtml(m[2] + ' / ' + m[3]) + '</span></div>';
                open = true;
            } else if (detectSectionType(line) !== null) {
                close();
                html += '<div class="aigrader-prev-heading">' + escapeHtml(line.replace(HEADING_LEAD, '')) + '</div>';
            } else {
                html += '<div class="aigrader-prev-line">'
                    + escapeHtml(line.replace(BULLET_LEAD, '').trim()) + '</div>';
            }
        }
        close();
        return html;
    }

    /* ---------------------------------------------------------
     * Marks
     *
     * Marks are handled as absolute values everywhere, never as a percentage of the
     * question's maximum. Routing a mark through an integer percentage cannot represent
     * 2/3 or 5/7: releases up to 4.3.0 stored 2.01 for a selected 2/3 and 4.97 for 5/7,
     * so the mark in the gradebook was not the mark the assessor chose. The percentage is
     * now derived from the mark for display only.
     * --------------------------------------------------------- */

    // A question's maximum mark is a float, so every comparison needs a tolerance.
    const MARK_EPSILON = 1e-9;

    // Refuse to build a scale longer than this. A misconfigured question with a huge
    // maximum would otherwise lock the browser building an unusable dropdown.
    const MARK_SCALE_MAX_OPTIONS = 200;

    /**
     * Round a mark to two decimal places, the precision Moodle stores marks at.
     *
     * @param {Number} value Raw mark.
     * @return {Number} Rounded mark.
     */
    function roundMark(value) {
        return Math.round(value * 100) / 100;
    }

    /**
     * Render a mark for display, without trailing zeros.
     *
     * @param {Number} value Mark.
     * @return {String} e.g. '3', '2.5'.
     */
    function formatMark(value) {
        return String(roundMark(value));
    }

    // The steps a mark may move in, coarsest first.
    const MARK_STEPS = [1, 0.5, 0.25, 0.1, 0.05, 0.01];

    /**
     * Whether a value is a whole number of steps.
     *
     * @param {Number} value
     * @param {Number} step
     * @return {Boolean}
     */
    function isMultiple(value, step) {
        const n = value / step;
        return Math.abs(n - Math.round(n)) < 1e-6;
    }

    /**
     * The step a criterion is scored in: the coarsest that divides its maximum and still
     * leaves room for part marks, so a criterion worth 0.5 can be given 0.25.
     *
     * @param {Number} max The criterion's maximum.
     * @return {Number}
     */
    function criterionStep(max) {
        for (const step of MARK_STEPS) {
            if (step <= max / 2 + MARK_EPSILON && isMultiple(max, step)) {
                return step;
            }
        }
        return 0.01;
    }

    /**
     * The step the question's mark moves in. Whole marks for a whole-number maximum and
     * halves otherwise, made finer when the question's criteria need it: criteria worth 0.5
     * each on a 1-mark question must be able to add up to 0.5 or 0.75, not be rounded to 0 or 1.
     *
     * @param {Number} max The question's maximum mark.
     * @param {Array} criteria Normalised criteria, or nothing.
     * @return {Number}
     */
    function scaleStep(max, criteria) {
        let step = Number.isInteger(max) ? 1 : 0.5;
        if (Array.isArray(criteria) && criteria.length) {
            criteria.forEach(function(c) {
                if (c.max > 0) {
                    step = Math.min(step, criterionStep(c.max));
                }
            });
            // The step must also fit the question's maximum.
            const fits = MARK_STEPS.filter(s => s <= step && isMultiple(max, s));
            step = fits.length ? fits[0] : 0.01;
            // Never so fine that the list would be cut short: criteria of 3.33, 3.33 and 3.34 on
            // a 10-mark question would otherwise step in hundredths and stop at 1.99. The
            // coarsest step that still fits the maximum and keeps the list whole is used.
            if (max / step > MARK_SCALE_MAX_OPTIONS - 1) {
                const whole = MARK_STEPS.filter(s => s > step && isMultiple(max, s) && max / s <= MARK_SCALE_MAX_OPTIONS - 1);
                if (whole.length) {
                    step = whole[whole.length - 1];
                } else {
                    step = Number.isInteger(max) ? 1 : 0.5;
                }
            }
        }
        return step;
    }

    /**
     * Build the list of marks a question can be awarded.
     *
     * A whole-number maximum keeps whole-mark steps. A maximum that is not a whole number
     * steps in halves and always ends exactly on the maximum, so full marks are reachable:
     * the old integer loop offered 0, 1, 2 on a 2.5-mark question, making full marks
     * impossible, and offered only 0 on a 0.5-mark question.
     *
     * @param {Number} maxMark The question's maximum mark.
     * @param {Array} criteria The question's criteria, when there is a breakdown.
     * @return {Array} Ascending list of awardable marks, always including 0 and maxMark.
     */
    function buildMarkScale(maxMark, criteria) {
        const max = roundMark(maxMark);
        if (!(max > 0)) {
            return [];
        }
        const step = scaleStep(max, criteria);
        const marks = [];
        for (let v = 0; v <= max + MARK_EPSILON && marks.length < MARK_SCALE_MAX_OPTIONS; v = roundMark(v + step)) {
            marks.push(v);
        }
        if (marks.length === 0 || Math.abs(marks[marks.length - 1] - max) > MARK_EPSILON) {
            marks.push(max);
        }
        return marks;
    }

    /**
     * Build the grade dropdown's options.
     *
     * Option values are absolute marks. The option closest to the suggested mark is
     * preselected, so a suggestion that does not land exactly on the scale still selects
     * the nearest awardable mark rather than silently falling back to zero.
     *
     * @param {Number} maxMark The question's maximum mark.
     * @param {Number} suggestedMark The mark the grading service suggested.
     * @param {Array} criteria The criteria on the card, if any: they set how finely marks step.
     * @return {String} HTML option elements.
     */
    function buildMarkOptions(maxMark, suggestedMark, criteria) {
        const marks = buildMarkScale(maxMark, criteria);
        if (marks.length === 0) {
            return '';
        }
        let closest = marks[0];
        if (typeof suggestedMark === 'number' && isFinite(suggestedMark)) {
            marks.forEach(function(m) {
                if (Math.abs(m - suggestedMark) < Math.abs(closest - suggestedMark)) {
                    closest = m;
                }
            });
        }
        const maxLabel = formatMark(marks[marks.length - 1]);
        return marks.map(function(m) {
            const selected = m === closest ? ' selected' : '';
            return `<option value="${formatMark(m)}"${selected}>${formatMark(m)} / ${maxLabel}</option>`;
        }).join('');
    }

    /**
     * Read the question's maximum mark out of a grading response.
     *
     * Returns null rather than guessing. Earlier releases defaulted to 3, which built a
     * dropdown for a scale the question does not have and then saved a mark against it.
     *
     * @param {Object} resp Grading response.
     * @return {Number|null} The maximum mark, or null when it is unusable.
     */
    function responseMaxMark(resp) {
        const max = parseFloat(resp && resp.maxmark);
        return isFinite(max) && max > 0 ? roundMark(max) : null;
    }

    /**
     * Work out the mark the grading service suggested.
     *
     * @param {Object} resp Grading response.
     * @param {Number} maxMark The question's maximum mark.
     * @return {Number} Suggested mark, clamped into range.
     */
    function responseSuggestedMark(resp, maxMark) {
        let mark = parseFloat(resp && resp.scaledmark);
        if (!isFinite(mark)) {
            const pct = parseFloat(resp && resp.grade100);
            mark = isFinite(pct) ? (pct / 100) * maxMark : 0;
        }
        return Math.min(Math.max(roundMark(mark), 0), maxMark);
    }

    /* ---------------------------------------------------------
     * Grading criteria
     *
     * The assessment is shown broken down by criterion, with a bar for each, on the
     * assessor's card and in the feedback the learner receives. Until 4.4.0 the plugin
     * sent the rubric to the grading service and got a single number back: the mark and
     * the reasoning were independent, and the criteria the service did report were never
     * displayed anywhere at all.
     *
     * Two shapes are accepted. When the service returns scored criteria the bar shows the
     * proportion awarded. When it returns only the flat met/not-met list, which is what it
     * does today, the bar is full or empty - which is the honest rendering of a binary
     * competency judgement anyway.
     * --------------------------------------------------------- */

    /**
     * Normalise whatever criteria the grading service returned into one shape.
     *
     * @param {Object} resp Grading response.
     * @return {Array} Objects with label, awarded, max and comment.
     */
    function normaliseCriteria(resp) {
        if (!resp) {
            return [];
        }

        // Preferred shape: the service scored each criterion.
        if (Array.isArray(resp.criteria) && resp.criteria.length > 0) {
            return resp.criteria.map(function(c) {
                const max = parseFloat(c.max);
                const awarded = parseFloat(c.awarded);
                return {
                    key: String(c.key || c.label || ''),
                    label: String(c.label || c.key || ''),
                    awarded: isFinite(awarded) ? awarded : 0,
                    max: isFinite(max) && max > 0 ? max : 1,
                    // What the learner did on this criterion, and what would make it
                    // better. Held separately so the second can be withheld when the
                    // criterion is fully met - telling a learner how to improve something
                    // they scored full marks on contradicts the mark.
                    comment: String(c.comment || ''),
                    improve: String(c.improve || ''),
                    // Criteria the AI derived for a question that had none. Carried through
                    // to the decision record so it shows what the mark was measured against.
                    inferred: c.inferred === true,
                    // Condensed by the AI from the assessor's own guidance and checked against it.
                    extracted: c.extracted === true
                };
            }).filter(c => c.label !== '');
        }

        // No criteria: one overall mark and no breakdown. Until 5.0.4 this fell back to the
        // service's flat met/not-met identifiers, which on a question without criteria were
        // a fixed vendor list of fifteen, most shown at zero. The server now sends the
        // question's own criteria or none, and a breakdown is never invented here.
        return [];
    }

    /**
     * Say where the criteria came from, and anything the assessor should check.
     *
     * Shown above the criteria on the assessor's card only, never to the learner. A mark is
     * only as good as what it was measured against, so the assessor sees at a glance whether
     * that was the question's own criteria, criteria the AI derived, or none.
     *
     * @param {Object} resp Grading response.
     * @return {String} HTML, or an empty string when there is nothing to say.
     */
    function renderCriteriaContext(resp) {
        if (!resp || !resp.criteriacontext) {
            return '';
        }
        const source = String(resp.criteriasource || '');
        // Drop "none found" when the line above already says so.
        const warnings = (Array.isArray(resp.criteriawarnings) ? resp.criteriawarnings : [])
            .filter(w => w && w.message && !(w.code === 'none_found'));
        const items = warnings.map(w => `<li>${escapeHtml(w.message)}</li>`).join('');
        // Amber whenever there is something to check: derived criteria, none at all, or a
        // warning about the question's own criteria.
        const attention = source === 'inferred' || source === 'extracted' || source === 'none' || warnings.length > 0;
        const icon = attention
            ? '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>'
                + '<line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>'
            : '<path d="M9 11l3 3L22 4"/>'
                + '<path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>';

        return `<div class="aigrader-critctx ${attention ? 'aigrader-critctx-attention' : ''}" role="note">
            <svg class="aigrader-critctx-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">${icon}</svg>
            <div class="aigrader-critctx-body">
                <div class="aigrader-critctx-source">${escapeHtml(resp.criteriacontext)}</div>
                ${items ? `<ul class="aigrader-critctx-warnings">${items}</ul>` : ''}
            </div>
        </div>`;
    }

    /**
     * The heading over a criteria breakdown.
     *
     * "Your grading criteria" is true only of criteria the assessor wrote. Criteria the AI
     * derived for a question that had none are described as what they are.
     *
     * @param {Array} criteria Normalised criteria.
     * @return {String}
     */
    function criteriaHeading(criteria) {
        const all = flag => Array.isArray(criteria) && criteria.length > 0 && criteria.every(c => c[flag] === true);
        if (all('inferred')) {
            return strings.criteria_heading_inferred || strings.criteria_heading;
        }
        if (all('extracted')) {
            return strings.criteria_heading_extracted || strings.criteria_heading;
        }
        return strings.criteria_heading || 'AI feedback · marked against the criteria for this question';
    }

    /**
     * Render the criteria breakdown as HTML, for the learner.
     *
     * One card per criterion, headed by the criterion's own name from the question's
     * grading criteria. The feedback sits under the criterion it belongs to rather than
     * under three generic headings, so a learner reading "Clarity and structure 7 / 10"
     * sees immediately what cost them the three marks.
     *
     * Every style is inline. This markup is saved to the database as the learner's
     * feedback and is rendered on the quiz review page, where the plugin's stylesheet is
     * not loaded, so a class-based version would appear unstyled to the learner.
     *
     * @param {Array} criteria Normalised criteria.
     * @return {String} HTML, or an empty string when there is nothing to show.
     */
    function renderCriteriaHtml(criteria) {
        if (!Array.isArray(criteria) || criteria.length === 0) {
            return '';
        }

        const cards = criteria.map(function(c) {
            const max = c.max > 0 ? c.max : 1;
            const awarded = Math.min(Math.max(c.awarded, 0), max);
            const pct = Math.round((awarded / max) * 100);
            const scoreLabel = `${formatMark(awarded)} / ${formatMark(max)}`;

            const comment = c.comment
                ? `<div style="margin:9px 0 0;font-size:13px;line-height:1.5;color:#5f6368;">`
                    + escapeHtml(c.comment) + `</div>`
                : '';

            // How to improve is shown only where there are marks still to win. At full
            // marks it contradicts the score, which is the same reasoning behind the
            // site's full-marks policy for the overall remark.
            const improve = (c.improve && awarded < max)
                ? `<div style="margin:7px 0 0;padding:8px 11px;font-size:13px;line-height:1.5;`
                    + `color:#8a4b06;background:#fdf3e7;border-radius:6px;">`
                    + escapeHtml(c.improve) + `</div>`
                : '';

            return `<div style="margin:0 0 10px;padding:13px 16px;background:#ffffff;`
                + `border:1px solid #e3e8ef;border-radius:8px;">`
                // A two-cell table, not flex: this HTML is cleaned before it is saved, and the
                // cleaner removes display rules.
                + `<table class="table-reboot" role="presentation"`
                + ` style="border:0;border-collapse:collapse;width:100%;margin:0 0 9px;">`
                + `<tbody style="border:0;"><tr style="border:0;">`
                + `<td style="border:0;padding:0;vertical-align:bottom;font-size:14.5px;font-weight:600;color:#202124;">`
                + escapeHtml(c.label) + `</td>`
                + `<td style="border:0;padding:0 0 0 12px;vertical-align:bottom;text-align:right;white-space:nowrap;`
                + `font-size:14.5px;font-weight:700;color:#202124;">`
                + escapeHtml(scoreLabel) + `</td>`
                + `</tr></tbody></table>`
                + `<div role="img" aria-label="${escapeHtml(c.label)}: ${escapeHtml(scoreLabel)}"`
                + ` style="height:6px;background:#e8eaed;border-radius:999px;overflow:hidden;">`
                + `<div style="height:6px;width:${pct}%;background:#21a44a;border-radius:999px;"></div>`
                + `</div>`
                + comment
                + improve
                + `</div>`;
        }).join('');

        return `<div style="margin:0 0 18px;">`
            + `<div style="margin:0 0 12px;font-size:15px;font-weight:600;color:#1a73e8;">`
            + escapeHtml(criteriaHeading(criteria))
            + `</div>`
            + cards
            + `</div>`;
    }

    /**
     * Total a set of criteria.
     *
     * @param {Array} criteria Normalised criteria.
     * @return {Object} {awarded, max, pct}.
     */
    function criteriaTotal(criteria) {
        let awarded = 0;
        let max = 0;
        criteria.forEach(function(c) {
            const cmax = c.max > 0 ? c.max : 1;
            awarded += Math.min(Math.max(c.awarded, 0), cmax);
            max += cmax;
        });
        return {
            awarded: roundMark(awarded),
            max: roundMark(max),
            pct: max > 0 ? Math.round((awarded / max) * 100) : 0
        };
    }

    /**
     * Render the criteria for the assessor, with the score on each one editable.
     *
     * The assessor sets every number. That is the point: a mark built from criteria the
     * assessor scored, against criteria the assessor wrote, is defensible in a way that
     * one number from a grading service is not. Where the service supplies per-criterion
     * scores they arrive pre-filled and the assessor confirms or changes them; where it
     * does not, which is today, the assessor fills them in and the bars still work.
     *
     * Classes rather than inline styles here: this only ever renders inside the marking
     * screen, where the plugin's stylesheet is loaded.
     *
     * @param {Array} criteria Normalised criteria.
     * @param {String} id Card identifier.
     * @return {String} HTML, or an empty string when there is nothing to show.
     */
    function renderCriteriaEditor(criteria, id) {
        if (!Array.isArray(criteria) || criteria.length === 0) {
            return '';
        }

        const rows = criteria.map(function(c, i) {
            const max = c.max > 0 ? c.max : 1;
            const awarded = Math.min(Math.max(c.awarded, 0), max);
            const pct = Math.round((awarded / max) * 100);
            const step = criterionStep(max);

            // What to improve. Shown straight away only where marks were lost; otherwise it
            // is still carried, hidden, so it can be revealed if the mark is lowered here.
            let improve = '';
            if (c.improve) {
                const hidden = awarded < max ? '' : ' hidden';
                improve = `<p class="aigrader-crit-improve" id="critimp-${id}-${i}"${hidden}>`
                    + `${escapeHtml(c.improve)}</p>`;
            }

            return `<div class="aigrader-crit">
                <div class="aigrader-crit-head">
                    <label class="aigrader-crit-label" for="crit-${id}-${i}">${escapeHtml(c.label)}</label>
                    <span class="aigrader-crit-score">
                        <span class="mds-input aigrader-crit-inputwrap">
                            <span class="mds-input-field-wrapper">
                                <input type="number" class="mds-input-field aigrader-crit-input"
                                    id="crit-${id}-${i}"
                                    data-card="${id}" data-index="${i}"
                                    value="${formatMark(awarded)}" min="0" max="${formatMark(max)}"
                                    step="${step}" inputmode="decimal">
                            </span>
                        </span>
                        <span class="aigrader-crit-max">/ ${formatMark(max)}</span>
                    </span>
                </div>
                <div class="aigrader-crit-track">
                    <div class="aigrader-crit-fill" id="critbar-${id}-${i}" style="width: ${pct}%"></div>
                </div>
                ${c.comment ? `<p class="aigrader-crit-comment">${escapeHtml(c.comment)}</p>` : ''}
                ${improve}
            </div>`;
        }).join('');

        const t = criteriaTotal(criteria);
        return `<div class="aigrader-crit-block">
            <div class="aigrader-crit-heading">${escapeHtml(criteriaHeading(criteria))}</div>
            ${rows}
            <div class="aigrader-crit-total">
                <span class="aigrader-crit-total-label">${escapeHtml(strings.criteria_total)}</span>
                <span class="aigrader-crit-total-value" id="crittotal-${id}">
                    ${formatMark(t.awarded)} / ${formatMark(t.max)}</span>
            </div>
        </div>`;
    }

    /**
     * Read a card's criteria back out of the hidden field.
     *
     * @param {String} id Card identifier.
     * @return {Array} Normalised criteria, or an empty array.
     */
    function readCriteria(id) {
        const raw = $('#criteriadata-' + id).val();
        if (!raw) {
            return [];
        }
        try {
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) {
            return [];
        }
    }

    /**
     * Apply the assessor's criterion scores to the card.
     *
     * Recomputes the total, moves the bar, picks the nearest awardable mark on the
     * question's own scale, updates the headline figure, and regenerates the HTML the
     * learner will receive. The mark becomes the sum of the criteria rather than a
     * separate number that happens to sit beside them.
     *
     * @param {String} id Card identifier.
     */
    function applyCriteriaScores(id) {
        const criteria = readCriteria(id);
        if (criteria.length === 0) {
            return;
        }

        const maxMark = parseFloat($('#maxmark-' + id).val());
        const total = criteriaTotal(criteria);

        // Bars, and the improve note, which is hidden once a criterion is fully met.
        criteria.forEach(function(c, i) {
            const cmax = c.max > 0 ? c.max : 1;
            const awarded = Math.min(Math.max(c.awarded, 0), cmax);
            $('#critbar-' + id + '-' + i).css('width', Math.round((awarded / cmax) * 100) + '%');
            const $imp = $('#critimp-' + id + '-' + i);
            if ($imp.length) {
                $imp.prop('hidden', awarded >= cmax);
            }
        });

        $('#crittotal-' + id).text(`${formatMark(total.awarded)} / ${formatMark(total.max)}`);

        // The criteria are scored on their own scale; the question has its own maximum.
        // Scale between them rather than assuming they agree.
        if (isFinite(maxMark) && maxMark > 0 && total.max > 0) {
            const wanted = (total.awarded / total.max) * maxMark;
            const scale = buildMarkScale(maxMark, criteria);
            // Nearest awardable mark, and on an exact tie the LOWER one. A criteria total
            // that lands halfway between two awardable marks should not quietly round in
            // the learner's favour; the assessor raises it if they judge it should be
            // raised, and that judgement is then theirs and is recorded as theirs.
            let closest = scale.length ? scale[0] : 0;
            scale.forEach(function(m) {
                if (Math.abs(m - wanted) < Math.abs(closest - wanted)) {
                    closest = m;
                }
            });
            $('#grade-select-' + id).val(formatMark(closest));
            $('#suggested-' + id).text(
                strings.suggested_grade
                    .replace('{$a->mark}', String(Math.round((closest / maxMark) * 100)))
                    .replace('{$a->maxmark}', '100')
            );
        }

        // Regenerate what the learner will receive, then re-run the feedback pipeline so
        // the preview and the full-marks policy both see the new mark.
        $('#criteria-' + id).val(renderCriteriaHtml(criteria));
        refreshFeedbackForCard(id);
    }

    /**
     * Apply the site's full-marks policy to feedback text.
     *
     * Competency-based assessment is a binary judgement. A learner who has met every
     * criterion is competent, and telling them what to improve or what to do differently
     * next time implies a gap the grade says is not there. By default, then, a learner on
     * full marks keeps the strengths and any notices and nothing else. Sites that want the
     * older behaviour, or everything regardless, choose that in the plugin settings.
     *
     * This runs as the feedback is loaded into the card, before the marker sees it, so the
     * editor holds exactly what the learner will receive and the two can never disagree.
     * The marker remains free to write whatever they like afterwards.
     *
     * Returns what was removed as well as what was kept, so the assessor can be shown the
     * withheld text rather than having it silently discarded, and so a policy that
     * recognised no sections at all can say so instead of quietly delivering the opposite
     * of what the site configured.
     *
     * @param {String} text Raw feedback text.
     * @param {String} mode 'strengths', 'nosuggestions' or 'all'.
     * @return {Object} {text, removed, recognised}.
     */
    function applyFullMarksPolicy(text, mode) {
        if (typeof text !== 'string' || text === '' || mode === 'all') {
            return {text: typeof text === 'string' ? text : '', removed: [], recognised: true};
        }

        // 'nosuggestions' keeps the improvements section and drops only the suggestions.
        const dropTypes = mode === 'nosuggestions' ? ['info'] : ['warning', 'info'];

        const kept = [];
        const removed = [];
        let dropping = false;
        let recognised = false;

        for (const rawline of text.split('\n')) {
            const type = detectSectionType(rawline.trim());
            if (type !== null) {
                recognised = true;
                dropping = dropTypes.indexOf(type) !== -1;
            }
            if (dropping) {
                removed.push(rawline);
            } else {
                kept.push(rawline);
            }
        }

        return {text: kept.join('\n').trim(), removed: removed, recognised: recognised};
    }

    /**
     * Re-derive a card's feedback from the unfiltered original.
     *
     * Called when the card is built and again whenever the assessor changes the mark. The
     * policy was applied once at render until 4.4.0, which desynchronised the moment the
     * mark moved: an assessor lowering a suggested full mark delivered a reduced mark with
     * the gap analysis already deleted and no way to get it back, and one raising a mark to
     * full delivered "what to improve next time" to a learner judged competent.
     *
     * @param {String} id Card identifier.
     */
    function refreshFeedbackForCard(id) {
        const $source = $('#feedback-source-' + id);
        if ($source.length === 0) {
            return;
        }

        const source = cleanFeedbackText($source.val() || '');
        const maxMark = parseFloat($('#maxmark-' + id).val());
        const mark = parseFloat($('#grade-select-' + id).val());
        const mode = config.fullMarksFeedback || 'strengths';
        const atFullMarks = isFinite(mark) && isFinite(maxMark) && maxMark > 0
            && mark >= maxMark - MARK_EPSILON;

        let result = {text: source, removed: [], recognised: true};
        if (atFullMarks) {
            result = applyFullMarksPolicy(source, mode);
        }

        $('#feedback-edit-' + id).val(result.text);
        $('#feedback-preview-' + id).html(
            ($('#criteria-' + id).val() || '') + formatFeedbackHtml(result.text)
        );

        // Tell the assessor what the site policy did. Text removed by policy is never
        // delivered to the learner, but it is the clearest statement of why the AI judged
        // as it did, so it stays available to the person making the decision.
        const $note = $('#policy-note-' + id);
        if ($note.length === 0) {
            return;
        }
        if (atFullMarks && mode !== 'all' && !result.recognised) {
            $note.html(
                `<div class="aigrader-policy-note aigrader-policy-warn">
                    ${escapeHtml(strings.policy_not_applied)}</div>`
            );
        } else if (result.removed.length > 0) {
            const withheld = result.removed.join('\n').trim();
            $note.html(
                `<details class="aigrader-policy-note">
                    <summary>${escapeHtml(strings.policy_withheld)}</summary>
                    <pre class="aigrader-policy-withheld">${escapeHtml(withheld)}</pre>
                </details>`
            );
        } else {
            $note.empty();
        }
    }

    /**
     * Split feedback text into its headed sections and anything written above the first heading.
     *
     * @param {String} text The feedback as plain text.
     * @return {Object} {sections: Array, preamble: Array}
     */
    function parseFeedbackSections(text) {
        // Parse text into sections. Any line that appears before the first recognised
        // heading is kept as preamble rather than discarded, so notices prepended by the
        // server (auto-lock, human review) and anything a marker types above the first
        // heading still reach the student.
        const sections = [];
        const preamble = [];
        let currentSection = null;

        // Strip any bullet prefix the model or the assessor used: bullets, squares, triangles,
        // dashes, middle dots, arrows and the coloured circle emoji the model sometimes returns,
        // plus numbered markers such as "1." "1)" or "1:". Applied repeatedly for "* * text".
        // eslint-disable-next-line max-len -- one regex literal; wrapping it would change the pattern.
        const STRIP = /^(?:[*>\u2022\u2023\u2043\u25CF\u25CB\u25E6\u25AA\u25AB\u25B8\u25B9\u25BA\u25BB\u25C6\u25C7\u2010\u2011\u2012\u2013\u2014\u00B7\u2219\u22C5\u2192\u21D2\u27A4\u{1F7E0}\u{1F7E1}\u{1F7E2}\u{1F7E3}\u{1F7E4}\u{1F534}\u{1F535}\u{1F7E5}\u{1F7E6}\u{1F7E7}\u{1F7E8}\u{1F7E9}\u{1F7EA}\u{1F7EB}\u26AB\u26AA\u2B24]+\s*|\d+[.):]\s*|[-*+]\s+)/u;

        const lines = text.split('\n');

        for (let i = 0; i < lines.length; i++) {
            const line = lines[i].trim();
            if (!line) {
                continue;
            }

            const headingType = detectSectionType(line);
            if (headingType === 'success') {
                if (currentSection) {
                    sections.push(currentSection);
                }
                const title = line.replace(/^(\[thumbs-up\]|\s)+/, '').replace(HEADING_LEAD, '').trim()
                    || strings.feedback_strengths;
                currentSection = {type: 'success', title: title, icon: 'success', items: []};
            } else if (headingType === 'warning') {
                if (currentSection) {
                    sections.push(currentSection);
                }
                const title = line.replace(/^(\[chart-down\]|\s)+/, '').replace(HEADING_LEAD, '').trim()
                    || strings.feedback_improvements;
                currentSection = {type: 'warning', title: title, icon: 'warning', items: []};
            } else if (headingType === 'info') {
                if (currentSection) {
                    sections.push(currentSection);
                }
                const title = line.replace(/^(\[tip\]|\u2753|\s)+/u, '').replace(HEADING_LEAD, '').trim()
                    || strings.feedback_suggestions;
                currentSection = {type: 'info', title: title, icon: 'info', items: []};
            } else {
                // Add as bullet item - strip bullets/emoji repeatedly for double bullets like "* * text"
                let cleanText = line;
                let prevLen = 0;
                while (cleanText.length !== prevLen && STRIP.test(cleanText)) {
                    prevLen = cleanText.length;
                    cleanText = cleanText.replace(STRIP, '').trim();
                }
                if (cleanText) {
                    if (currentSection) {
                        currentSection.items.push(cleanText);
                    } else {
                        // No heading has been seen yet, so this is preamble. Keeping it means
                        // nothing the marker wrote is silently dropped on its way to the student.
                        preamble.push(cleanText);
                    }
                }
            }
        }

        // Push last section
        if (currentSection) {
            sections.push(currentSection);
        }

        return {sections: sections, preamble: preamble};
    }

    /**
     * Render the AI's feedback as the learner will see it.
     *
     * The markup carries inline styles because this HTML is stored on the attempt and
     * shown again on Moodle's review page, which does not load this plugin's stylesheet.
     *
     * Format feedback into styled cards - with inline styles
     * Uses inline styles so it looks good in Moodle's review attempt view
     * Three sections: success (green), warning (amber), info (blue)
     *
     * @param {String} text The feedback as the grading service returned it.
     * @return {String} The feedback as HTML.
     */
    function formatFeedbackHtml(text) {
        // Defensive: ensure text is a string
        if (typeof text !== 'string') {
            log('formatFeedbackHtml received non-string:', typeof text, text);
            if (text === null || text === undefined) {
                return '<div style="font-size:14px;color:#626c7a;font-style:italic;">' +
                    escapeHtml(strings.feedback_none) + '</div>';
            }
            // Try to stringify objects
            try {
                text = JSON.stringify(text, null, 2);
            } catch (e) {
                text = String(text);
            }
        }

        const {sections, preamble} = parseFeedbackSections(text);

        // Section and item markers are plain characters in a tinted chip. The HTML is cleaned
        // on the server before it is saved (Moodle's HTML cleaner removes SVG, flex layout and
        // display rules), so everything here uses only markup that survives cleaning: a small
        // presentational table for alignment, colours, borders and radii.
        // One icon per card, in a round chip of the same size for all three; the items under it
        // take a plain dot in the card's colour, so the icon is not repeated on every line.
        const icons = {success: '&#10003;', warning: '!', info: '&#8594;'};

        // Palette for the section cards.
        // Palette from the LMS Labs design system. Values are precomputed rather than
        // written with color-mix(), because this markup is saved to the database and
        // rendered later on Moodle's review page, where the plugin's stylesheet is not
        // guaranteed to load. Everything that matters has to survive as inline style.
        const styles = {
            success: {
                cardClass: 'feedback-card feedback-card-success',
                bg: '#f0faf4',
                border: '1px solid #b4e2c5',
                chipBg: '#def2e6',
                accent: '#16a34a',
                titleColor: '#166534'
            },
            warning: {
                cardClass: 'feedback-card feedback-card-warning',
                bg: '#fdf7f0',
                border: '1px solid #f3d4af',
                chipBg: '#faecdc',
                accent: '#d97706',
                titleColor: '#92400e'
            },
            info: {
                cardClass: 'feedback-card feedback-card-info',
                bg: '#f2f6fe',
                border: '1px solid #b9cdf9',
                chipBg: '#e0e9fc',
                accent: '#2563eb',
                titleColor: '#1e40af'
            }
        };

        // No font family: the card takes the site's own font, as the rest of the review page does.
        const TEXT = '#1d2129';

        let html = '<div class="aigrader-feedback" style="line-height:1.6;color:' + TEXT + ';">';

        // Anything written above the first heading - including the competency and
        // assessor-review notices the service prepends - is shown as a notice card rather
        // than loose paragraphs, so it reads as deliberate instead of stray text.
        if (preamble.length > 0) {
            html += '<div class="feedback-notice" style="background:#f6f7f8;border:1px solid #dee2e8;' +
                'border-left:3px solid #64748b;border-radius:10px;padding:12px 16px;margin:0 0 12px 0;">';
            for (let i = 0; i < preamble.length; i++) {
                html += '<p style="margin:' + (i === 0 ? '0' : '8px 0 0') + ';font-size:13px;' +
                    'line-height:1.6;color:' + TEXT + ';">' + escapeHtml(preamble[i]) + '</p>';
            }
            html += '</div>';
        }

        for (const section of sections) {
            const s = styles[section.type] || styles.info;
            const icon = icons[section.type] || icons.info;

            html += '<div class="' + s.cardClass + '" style="background:' + s.bg + ';border:' + s.border +
                ';border-radius:12px;padding:16px 18px;margin:0 0 12px 0;">';

            // Title row: a round chip of fixed size holding the icon, then the heading. A small
            // table keeps the chip round and centred after Moodle's HTML cleaner has run.
            html += '<table class="feedback-card-title table-reboot" role="presentation" ' +
                'style="border:0;border-collapse:separate;border-spacing:0;margin:0 0 10px 0;"><tbody style="border:0;">' +
                '<tr style="border:0;">';
            html += '<td style="width:24px;height:24px;min-width:24px;padding:0;border:0;border-radius:50%;' +
                'background:' + s.chipBg + ';color:' + s.accent + ';text-align:center;vertical-align:middle;' +
                'font-size:13px;font-weight:700;line-height:24px;">' + icon + '</td>';
            html += '<td style="padding:0 0 0 10px;border:0;vertical-align:middle;font-size:14px;font-weight:700;' +
                'line-height:1.4;color:' + s.titleColor + ';">' + escapeHtml(section.title) + '</td>';
            html += '</tr></tbody></table>';

            if (section.items.length > 0) {
                // Each item carries a small dot in the card's colour, lined up under the chip.
                html += '<table class="feedback-card-list table-reboot" role="presentation" ' +
                    'style="border:0;border-collapse:collapse;width:100%;margin:0;"><tbody style="border:0;">';
                for (const item of section.items) {
                    html += '<tr class="feedback-card-item" style="border:0;">';
                    html += '<td class="feedback-bullet" style="width:34px;border:0;padding:0 0 6px 0;vertical-align:top;' +
                        'text-align:center;font-size:9px;line-height:23px;color:' + s.accent + ';">&#9679;</td>';
                    html += '<td style="border:0;padding:0 0 6px 0;vertical-align:top;font-size:14px;line-height:1.65;' +
                        'color:' + TEXT + ';">' + escapeHtml(item) + '</td>';
                    html += '</tr>';
                }
                html += '</tbody></table>';
            }

            html += '</div>';
        }

        html += '</div>';

        // If no sections found, show as formatted plain text with paragraph breaks
        if (sections.length === 0) {
            const paragraphs = text.split('\n').filter(p => p.trim());
            html = '<div class="feedback-plain" style="font-size:14px;line-height:1.65;color:' + TEXT + ';">';
            for (const p of paragraphs) {
                html += '<p style="margin:0 0 10px 0;">' + escapeHtml(p.trim()) + '</p>';
            }
            html += '</div>';
        }

        return html;
    }

    /**
     * Escape a value for insertion into markup, in text or in an attribute.
     *
     * The previous version assigned to textContent and read back innerHTML, which escapes
     * the angle brackets and the ampersand but leaves both quote characters alone. That is
     * safe between tags and unsafe inside an attribute, and this function was being used
     * in both places, so a value carrying a quote could close the attribute it sat in.
     *
     * @param {*} text The value to escape.
     * @return {String} The escaped value, '' for null or undefined.
     */
    function escapeHtml(text) {
        if (text === null || text === undefined) {
            return '';
        }
        return String(text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    /* ---------------------------------------------------------
     * Grade ONE essay - shows editable feedback for teacher approval
     * --------------------------------------------------------- */
    /**
     * Turn feedback that arrived as an object of sections into the plain text the card parses.
     *
     * @param {*} raw The feedback as the server returned it.
     * @return {String} The feedback as text.
     */
    function feedbackToText(raw) {
        if (!raw) {
            return '';
        }
        if (typeof raw !== 'object') {
            return String(raw);
        }
        if (raw.sections) {
            return Object.entries(raw.sections)
                .map(([key, val]) => `${key}:\n${Array.isArray(val) ? val.join('\n') : val}`)
                .join('\n\n');
        }
        return Object.entries(raw)
            .map(([key, val]) => {
                const header = key.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
                const content = Array.isArray(val) ? val.map(v => `- ${v}`).join('\n') : val;
                return `${header}:\n${content}`;
            })
            .join('\n\n');
    }

    /**
     * The badge saying which attempt this is, and out of how many when the quiz limits them.
     *
     * @param {Object} resp The suggestion response.
     * @return {String} The badge markup.
     */
    function renderAttemptBadge(resp) {
        const attemptNum = resp.attemptnum || 1;
        const maxAttempts = resp.maxattempts || 0;
        return maxAttempts > 0
            ? `<span class="aigrader-attempt-badge mds-badge badge mds-badge--info mds-badge--subtle">${escapeHtml(
                strings.attemptnumberofmax.replace('{$a->num}', attemptNum).replace('{$a->total}', maxAttempts))}</span>`
            : `<span class="aigrader-attempt-badge mds-badge badge mds-badge--info mds-badge--subtle">${escapeHtml(
                strings.attemptnumber.replace('{$a}', attemptNum))}</span>`;

    }

    /**
     * The collapsible panel showing the mark and feedback the learner was given last time.
     *
     * @param {Object} resp The suggestion response.
     * @return {String} The panel markup, or '' when there is no earlier attempt.
     */
    function renderPreviousAttempt(resp) {
        if (!resp.previousattempt || (!resp.previousattempt.feedback && resp.previousattempt.grade === null)) {
            return '';
        }
        const prevGrade = resp.previousattempt.grade;
        const prevFeedback = resp.previousattempt.feedback || strings.feedback_notrecorded;
        const prevGradeDisplay = prevGrade !== null && !isNaN(parseFloat(prevGrade))
            ? `${Math.round(parseFloat(prevGrade))}%` : strings.notgraded;
        // Learner work is never marked in red: a mark below full is shown in amber,
        // because it says what is still to come, not that the learner failed.
        const prevGradeNum = prevGrade === null ? null : parseFloat(prevGrade);
        const prevGradeBadgeClass = prevGradeNum !== null && prevGradeNum >= 100
            ? 'mds-badge--success' : 'mds-badge--warning';
        return `
            <div class="aigrader-previous-attempt">
                <button type="button" class="aigrader-previous-toggle" data-expanded="false">
                    <i class="fa-solid fa-chevron-right aigrader-chevron ag-icon-xs" aria-hidden="true"></i>
                    <span>${escapeHtml(strings.previousattempt)}</span>
                    <span class="aigrader-previous-grade mds-badge badge mds-badge--subtle ${prevGradeBadgeClass}"
                          >${prevGradeDisplay}</span>
                </button>
                <div class="aigrader-previous-content" style="display: none;">
                    <div class="aigrader-previous-feedback">${renderPreviousSummary(prevFeedback)}</div>
                </div>
            </div>`;
    }

    /**
     * Grade one response
     *
     * One implementation serves both the single AI Grade button and Grade All. They used
     * to be two near-identical 200-line copies, which is how a fix to one of them (the
     * expand-on-grade call) reached only one screen. The single difference the callers
     * actually need is whether a failure is announced: on its own a failure is an alert,
     * and inside a bulk run it is not, so the queue keeps moving.
     *
     * @param {Number} qubaid The question usage this response belongs to.
     * @param {Number} slot The slot within that usage.
     * @param {jQuery} $btn The AI Grade button that was pressed.
     * @param {Function|null} callback Called when this response is finished, in a bulk run.
     * @return {void}
     */
    function gradeRequest(qubaid, slot, $btn, callback) {
        const id = `${qubaid}-${slot}`;

        $btn.prop('disabled', true)
            .html(`<span class="aigrader-spinner"></span> ${strings.grading}`);
        setRowStatus(id, 'grading');
        renderDecision(id, 'grading');

        $.post(config.ajaxurl, {
            action: 'suggest',
            sesskey: config.sesskey,
            cmid: config.cmid,
            qubaid: qubaid,
            slot: slot,
            // The quiz's own feedback language, so the pill on the card names the language the
            // feedback is written in, not the assessor's interface language.
            language: $('#aigrader-feedback-language').val() || config.language || ''
        }, null, 'json')
        .done(resp => {
            log('GRADE response:', resp);

            if (!resp.ok) {
                $btn.prop('disabled', false).text(strings.ai_grade);
                // A question with no criteria on a site that marks only against written
                // criteria: the row says so, so it is not mistaken for one still waiting.
                // Both mean the assessor marks this one themselves, but they are different
                // situations: NO_CRITERIA is a question with no marking guidance written
                // anywhere, CRITERIA_UNCONFIRMED is a question whose guidance is fine but
                // which nobody has confirmed on a site that requires it.
                setRowStatus(
                    id,
                    (resp.error_code === 'NO_CRITERIA'
                        || resp.error_code === 'CRITERIA_UNCONFIRMED'
                        || resp.error_code === 'AI_PAUSED')
                        ? 'manual' : 'pending'
                );
                renderDecision(id, 'pending');
                if (callback) {
                    // Grading the whole queue: stay quiet and move to the next response,
                    // rather than stacking one alert per failure on top of the grader. The
                    // queue reads the reply, so it can stop and say why when every request
                    // would fail the same way.
                    callback(resp);
                } else {
                    showAlert('error', strings.error_grading, resp.message);
                }
                return;
            }

            if (!showSuggestion(id, qubaid, slot, $btn, resp, {quiet: !!callback})) {
                if (callback) {
                    callback({ok: false});
                }
                return;
            }
            if (callback) {
                callback({ok: true});
            }
        })
        .fail((xhr) => {
            log('GRADE ajax failure:', xhr.responseText);
            $btn.prop('disabled', false).text(strings.ai_grade);
            setRowStatus(id, 'pending');
            renderDecision(id, 'pending');
            if (callback) {
                callback({ok: false, 'error_code': 'CONNECTION', message: strings.error_connection});
            } else {
                showAlert('error', strings.error, strings.error_connection);
            }
        });
    }

    /**
     * Show a suggestion on its answer: the card, the row's decision and the mark.
     *
     * Used for a suggestion that has just arrived and for one kept from earlier, which the
     * page shows again when it loads, so the two always look the same.
     *
     * @param {String} id The row identifier, qubaid-slot.
     * @param {Number} qubaid The question usage.
     * @param {Number} slot The slot.
     * @param {jQuery} $btn The answer's AI grade button.
     * @param {Object} resp The suggestion.
     * @param {Object} opts quiet: part of a bulk run, leave the card closed; restored: kept from earlier.
     * @return {Boolean} False when the suggestion could not be shown.
     */
    function showSuggestion(id, qubaid, slot, $btn, resp, opts) {
        // Build the grade dropdown from the question's own mark scale. Option values are
        // absolute marks, so what is saved is exactly what the assessor selected.
        const maxMark = responseMaxMark(resp);
        if (maxMark === null) {
            $btn.prop('disabled', false).text(strings.ai_grade);
            if (!opts.restored) {
                showAlert('error', strings.error_grading, strings.error_nomaxmark);
            }
            return false;
        }
        const suggestedMark = responseSuggestedMark(resp, maxMark);
        const gradeOptions = buildMarkOptions(maxMark, suggestedMark, normaliseCriteria(resp));
        // The headline figure on the card, on the question's own scale, the same as the
        // row, the bar and the gradebook show it (it read "70 / 100" beside "7 / 10").
        const suggestedLabel = strings.suggested_grade
            .replace('{$a->mark}', formatMark(suggestedMark))
            .replace('{$a->maxmark}', formatMark(maxMark));

        // Feedback may arrive as an object of sections rather than a string.
        const feedbackRaw = feedbackToText(resp.feedback);
        // The criteria breakdown the learner will see, and the unfiltered feedback the
        // card re-derives from whenever the assessor changes the mark. The preview and
        // the textarea are filled by refreshFeedbackForCard() once the card is in the
        // DOM, so there is exactly one code path that decides what the learner receives.
        // The criteria are held as data on the card. The editor is rendered from it,
        // and the learner-facing HTML is regenerated from it whenever a score changes,
        // so the two can never drift apart.
        const criteriaData = normaliseCriteria(resp);
        const criteriaHtml = renderCriteriaHtml(criteriaData);
        const criteriaEditor = renderCriteriaEditor(criteriaData, id);
        const feedbackPreview = '';

        log('Attempt context:', {
            attemptNum: resp.attemptnum,
            maxAttempts: resp.maxattempts,
            previousAttempt: resp.previousattempt
        });

        const attemptBadge = renderAttemptBadge(resp);
        const previousAttemptHtml = renderPreviousAttempt(resp);

        // Hide the initial actions row and show the feedback area
        $('#initial-actions-' + id).hide();

        // Show full-width feedback with beautiful formatted preview
        $('#feedback-' + id)
            .show()
            .css('display', 'block')
            .html(`
                <div class="aigrader-feedback-card aigrader-pending-approval">
                    <div class="aigrader-feedback-topline">${attemptBadge}</div>
                    ${previousAttemptHtml}
                    <input type="hidden" id="feedback-source-${id}" value="${escapeHtml(feedbackRaw)}">
                    <input type="hidden" id="criteria-${id}" value="${escapeHtml(criteriaHtml)}">
                    <input type="hidden" id="criteriadata-${id}" value="${escapeHtml(JSON.stringify(criteriaData))}">
                    <input type="hidden" id="maxmark-${id}" value="${maxMark}">
                    ${renderCriteriaContext(resp)}
                    <div id="criteria-editor-${id}">${criteriaEditor}</div>
                    <div class="aigrader-preview-label">${escapeHtml(strings.learner_preview)}</div>
                    <div class="aigrader-feedback-preview" id="feedback-preview-${id}">${feedbackPreview}</div>
                    <div id="policy-note-${id}"></div>
                    <div class="aigrader-feedback-barline">
                        <span class="aigrader-feedback-label">${escapeHtml(strings.feedback_to_learner)}</span>
                        <span class="aigrader-feedback-barline-right">
                            ${resp.languagelabel
                                ? `<span class="${BADGE_PILL_SUBTLE} aigrader-lang-pill">`
                                    + `${escapeHtml(resp.languagelabel)}</span>`
                                : ''}
                            <span class="mds-badge mds-badge--pill mds-badge--success aigrader-saved-pill"
                                  id="saved-pill-${id}"
                                  hidden>${escapeHtml(strings.changes_saved)}</span>
                            <span class="mds-select aigrader-grade-select">
                                <span class="mds-select-label-row">
                                    <label class="mds-select-label"
                                           for="grade-select-${id}">${strings.grade_label}</label>
                                </span>
                                <span class="mds-select-field-wrapper">
                                    <select class="mds-select-field aigrader-grade-dropdown"
                                            id="grade-select-${id}">
                                        ${gradeOptions}
                                    </select>
                                </span>
                            </span>
                            <button type="button" data-id="${id}"
                                    class="${BTN_SM_OUTLINE} aigrader-toggle-edit-btn">
                                <i class="fa-solid fa-pen ag-icon-sm" aria-hidden="true"></i>
                                ${escapeHtml(strings.edit)}
                            </button>
                            <span class="aigrader-edit-actions" id="edit-actions-${id}" hidden>
                                <button type="button" data-id="${id}"
                                        class="${BTN_SM_PRIMARY} aigrader-save-edit-btn">
                                    <svg class="ag-icon-xs" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                                         fill="none" stroke="currentColor" stroke-width="2">
                                        <polyline points="20 6 9 17 4 12"/>
                                    </svg>
                                    ${escapeHtml(strings.save_changes)}
                                </button>
                                <button type="button" data-id="${id}"
                                        class="${BTN_SM_OUTLINE} aigrader-cancel-edit-btn">
                                    ${escapeHtml(strings.cancel)}
                                </button>
                            </span>
                        </span>
                    </div>
                    <textarea class="mds-textarea-field aigrader-feedback-edit" id="feedback-edit-${id}" readonly
                              aria-label="${escapeHtml(strings.feedback_to_learner)}"></textarea>
                    <div class="aigrader-approval-actions">
                        <span class="aigrader-review-hint" id="review-hint-${id}"
                              hidden>${escapeHtml(strings.read_answer_first)}</span>
                        <button type="button"
                                class="${BTN_MD_PRIMARY} aigrader-approve-btn ag-btn-base ag-btn-primary"
                                data-qubaid="${qubaid}" data-slot="${slot}" data-id="${id}">
                            <i class="fa-solid fa-thumbs-up ag-icon-sm" aria-hidden="true"></i>
                            ${strings.approve_save}
                        </button>
                    </div>
                </div>`
            );

        // FIX: Set textarea value directly via DOM .value (bypasses jQuery .html()
        // HTML-entity parsing). Without this, AI feedback containing &, <, >, or the
        // string </textarea> gets mangled by the browser's HTML parser when the card
        // is injected via .html()  -  causing .val() to return corrupt/empty text at
        // approve time, silently saving wrong or empty feedback to Moodle.
        // One path fills the textarea and the preview, so they cannot disagree.
        refreshFeedbackForCard(id);
        setRowStatus(id, 'graded');
        // The row's own Decision cell: the suggested mark on the question's own scale, and Approve.
        $(`.aigrader-card[data-rowid="${id}"]`)
            .attr('data-suggested', formatMark(suggestedMark) + ' / ' + formatMark(maxMark));
        renderDecision(id, 'graded');
        // Grading one response opens its card. Grade all leaves the queue closed, so
        // the assessor sees each row turn to Graded instead of the page filling with
        // every card at once.
        if (!opts.quiet && !opts.restored) {
            setRowExpanded(id, true);
        }

        // The headline figure belongs in the card header, top right, per the reference.
        $('#suggested-' + id)
            .text(suggestedLabel)
            .addClass('aigrader-suggested-grade mds-badge badge mds-badge--success mds-badge--subtle');

        // The Grade column: the same mark, with the result word when the service gives one.
        const resultWord = (typeof resp.grade === 'string' && !/^[\d.\s/%]+$/.test(resp.grade)) ? resp.grade : '';
        $('#grade-' + id)
            .text(formatMark(suggestedMark) + ' / ' + formatMark(maxMark) + (resultWord ? ' · ' + resultWord : ''))
            .addClass('aigrader-grade-pending');

        // Update credits
        if (resp.credits !== undefined && !opts.restored) {
            updateCredits(resp.credits);
        }

        // Hide the AI Grade button: it is replaced by the Approve flow, and the
        // essay count is taken from the buttons still showing.
        $btn.hide().css('display', 'none').prop('disabled', true);

        // Start review countdown on this approve button if min_review_time is set
        var $approveBtn = $(`.aigrader-approve-btn[data-id="${id}"]`);
        if ($approveBtn.length) {
            startReviewCountdown($approveBtn);
        }
        needSuggestion.delete(id);
        updateEssayCount();
        return true;
    }

    /**
     * Grade one response, on its own.
     *
     * @param {Number} qubaid The question usage this response belongs to.
     * @param {Number} slot The slot within that usage.
     * @param {jQuery} $btn The AI Grade button that was pressed.
     * @return {void}
     */
    function gradeOne(qubaid, slot, $btn) {
        gradeRequest(qubaid, slot, $btn, null);
    }

    /**
     * Grade one response as part of a bulk run.
     *
     * @param {Number} qubaid The question usage this response belongs to.
     * @param {Number} slot The slot within that usage.
     * @param {jQuery} $btn The AI Grade button for that row.
     * @param {Function} callback Called when this response is finished.
     * @return {void}
     */
    function gradeOneAsync(qubaid, slot, $btn, callback) {
        gradeRequest(qubaid, slot, $btn, callback);
    }


    /**
     * Lock an approve button for the configured minimum review time.
     *
     * The countdown is a prompt, not the control: the server checks the elapsed time
     * again before it accepts the decision.
     *
     * Minimum review time countdown on approve buttons
     * Locks the button with a visible countdown + reminder message.
     *
     * @param {jQuery} $btn The approve button to lock.
     * @return {void}
     */
    function startReviewCountdown($btn) {
        var seconds = parseInt(config.minReviewTime, 10) || 0;
        if (seconds <= 0) {
            return;
        }

        var id = $btn.data('id');
        var originalHtml = $btn.html();
        $btn.data('ag-original-html', originalHtml);
        $btn.prop('disabled', true).addClass('aigrader-approve-locked');
        $('#review-hint-' + id).prop('hidden', false);

        var label = String(strings.approve_save);
        var remaining = seconds;

        /**
         * Format a number of seconds as m:ss for the countdown label.
         *
         * @param {Number} total Seconds remaining.
         * @return {String} The formatted time.
         */
        function clockFace(total) {
            var m = Math.floor(total / 60);
            var sec = total % 60;
            return m + ':' + (sec < 10 ? '0' : '') + sec;
        }

        /**
         * Count one second off the review timer and unlock the button at zero.
         * @return {void}
         */
        function tick() {
            if (remaining <= 0) {
                $btn.prop('disabled', false).removeClass('aigrader-approve-locked').html(originalHtml);
                $('#review-hint-' + id).prop('hidden', true);
                return;
            }
            // The reference shows the button keeping its own label with the remaining time
            // appended, behind a padlock, rather than being replaced by a countdown.
            $btn.html(
                '<i class="fa-solid fa-lock ag-icon-sm" aria-hidden="true"></i> '
                + escapeHtml(label) + ' \u00b7 ' + clockFace(remaining)
            );
            remaining--;
            // The handle is stored so the chain can be stopped when the card is replaced.
            // Without it the timer kept ticking against a detached node for the rest of the
            // page's life, once per card graded.
            $btn.data('ag-countdown-timer', setTimeout(tick, 1000));
        }

        cancelReviewCountdown($btn);
        tick();
    }

    /**
     * Stop a card's review countdown.
     *
     * @param {Object} $btn The approve button the countdown is attached to.
     */
    function cancelReviewCountdown($btn) {
        const handle = $btn.data('ag-countdown-timer');
        if (handle) {
            clearTimeout(handle);
            $btn.removeData('ag-countdown-timer');
        }
    }

    /**
     * Start the review countdown on the next approve button to appear.
     *
     * Grading replaces a row's buttons, so the countdown has to be attached after the
     * new approve button exists rather than when the page loads.
     * @return {void}
     */
    function lockNextApproveButton() {
        var seconds = parseInt(config.minReviewTime, 10) || 0;
        if (seconds <= 0) {
            return;
        }

        var $next = $('.aigrader-approve-btn:not(:disabled):not(.aigrader-approve-locked)').first();
        if ($next.length) {
            startReviewCountdown($next);
        }
    }

    /**
     * Set a queue row's status cell.
     *
     * @param {String} id Row identifier.
     * @param {String} state 'pending', 'grading', 'graded' or 'approved'.
     */
    /**
     * Expand or collapse a response's detail row.
     *
     * The queue is a table of responses; the marking card lives in a row beneath each one
     * and is revealed on demand. Grading a row opens it automatically, so the assessor
     * never has to hunt for the card they just asked for.
     *
     * This lived inside registerHandlers() until 4.5.1, where the click handlers could
     * reach it but grading could not: the call that opens a row the moment its mark comes
     * back threw a ReferenceError, which also abandoned the rest of that success handler.
     *
     * @param {String} id The row identifier, qubaid-slot.
     * @param {Boolean} expanded True to reveal the marking card, false to close it.
     * @return {void}
     */
    function setRowExpanded(id, expanded) {
        $('#detail-' + id).prop('hidden', !expanded);
        $(`.aigrader-expand-btn[data-rowid="${id}"]`)
            .attr('aria-expanded', expanded ? 'true' : 'false')
            .toggleClass('is-open', expanded);
        if (expanded) {
            currentId = id;
        } else if (currentId === id) {
            const $open = $('.aigrader-qdetail:not([hidden])').last();
            currentId = $open.length ? String($open.attr('id')).replace(/^detail-/, '') : null;
        }
        updateStickyBar();
    }

    /** @var {Number} Answers approved since the page opened. */
    let approvedThisVisit = 0;

    /**
     * When the last answer in this view is approved, say so: the queue is finished.
     *
     * @return {void}
     */
    function checkAllMarked() {
        const $queue = $('.aigrader-queue');
        const shown = parseInt($queue.attr('data-shown'), 10) || 0;
        if (!shown || approvedThisVisit < shown || $('#aigrader-finished').length) {
            return;
        }
        const $done = $(`<div id="aigrader-finished" class="aigrader-finished" role="status">
            <i class="fa-solid fa-circle-check aigrader-finished-icon" aria-hidden="true"></i>
            <div>
                <div class="aigrader-finished-title">${escapeHtml(strings.finished_title)}</div>
                <div class="aigrader-finished-text">${escapeHtml(strings.finished_text.replace('{$a}', approvedThisVisit))}</div>
            </div>
            <a class="${BTN_SM_PRIMARY} aigrader-finished-back" href="${escapeHtml(config.quizurl || '#')}">`
                + `${escapeHtml(strings.finished_back)}</a>
        </div>`);
        $queue.before($done);
        window.scrollTo({top: Math.max(0, $done.offset().top - 120), behavior: 'smooth'});
        hideStickyBar();
    }

    /** @var {Map} Answers in this view still without a suggestion, on every page: id to {q, s}. */
    const needSuggestion = new Map();

    /** @var {Number} Answers on other pages given a suggestion by the current Grade all. */
    let offPageDone = 0;

    /**
     * Read what the page holds: answers still to suggest, and suggestions kept from earlier.
     *
     * A kept suggestion is shown on its answer exactly as when it first arrived, without
     * spending anything to see it again.
     *
     * @return {void}
     */
    function restoreSuggestions() {
        let todo = [];
        let kept = {};
        try {
            todo = JSON.parse($('#aigrader-needsuggestion-data').text() || '[]');
            kept = JSON.parse($('#aigrader-pending-data').text() || '{}');
        } catch (e) {
            log('Could not read the kept suggestions', e);
        }
        todo.forEach(entry => needSuggestion.set(`${entry.q}-${entry.s}`, entry));
        Object.keys(kept).forEach(id => {
            const $card = $(`.aigrader-card[data-rowid="${id}"]`);
            const $btn = $card.find('.aigrader-grade-btn');
            const parts = id.split('-');
            if ($card.length && $btn.length) {
                showSuggestion(id, parseInt(parts[0], 10), parseInt(parts[1], 10), $btn, kept[id], {restored: true});
            }
        });
    }

    /** @var {String|null} The answer the bar at the foot of the screen is about. */
    let currentId = null;

    /**
     * Show a row's decision in its Decision cell, without opening the card.
     *
     * Waiting: an AI grade button. Graded: the suggested mark and Approve. Approved: a badge.
     *
     * @param {String} id The row identifier, qubaid-slot.
     * @param {String} state One of pending, grading, graded or approved.
     * @return {void}
     */
    function renderDecision(id, state) {
        const $cell = $('#decision-' + id);
        const $card = $(`.aigrader-card[data-rowid="${id}"]`);
        if (!$cell.length) {
            return;
        }
        const name = escapeHtml($card.attr('data-name') || '');
        if (state === 'graded') {
            $cell.html(
                `<span class="${BADGE_PILL_SUBTLE} aigrader-decision-mark">`
                + `${escapeHtml($card.attr('data-suggested') || '')}</span>`
                + `<button type="button" class="${BTN_SM_PRIMARY} aigrader-decision-approve" data-id="${id}">`
                + `<i class="fa-solid fa-thumbs-up ag-icon-sm" aria-hidden="true"></i> `
                + `${escapeHtml(strings.decision_approve)}`
                + `<span class="aigrader-sr-only"> ${name}</span></button>`
            );
        } else if (state === 'approved') {
            $cell.html(
                `<span class="${BADGE_PILL} mds-badge--success aigrader-decision-approved">`
                + `<i class="fa-solid fa-check ag-icon-sm" aria-hidden="true"></i> `
                + `${escapeHtml(strings.status_approved)}</span>`
            );
        } else {
            const busy = state === 'grading';
            $cell.html(
                `<button type="button" class="${BTN_SM_OUTLINE} aigrader-decision-grade" data-id="${id}"`
                + `${busy ? ' disabled' : ''}>`
                + (busy ? '<span class="aigrader-spinner"></span> '
                    : '<i class="fa-solid fa-wand-magic-sparkles ag-icon-sm" aria-hidden="true"></i> ')
                + `${escapeHtml(busy ? strings.grading : strings.ai_grade)}`
                + `<span class="aigrader-sr-only"> ${name}</span></button>`
            );
        }
        updateApproveAllCount();
        if (id === currentId) {
            updateStickyBar();
        }
    }

    /**
     * One fewer answer left on a question's chip; at none left, the chip says it is all marked.
     *
     * @param {Number} slot The slot of the question just approved.
     * @return {void}
     */
    function countDownQuestionChip(slot) {
        const $chip = $(`.aigrader-qchip[data-slot="${slot}"]`);
        if (!$chip.length) {
            return;
        }
        const left = Math.max(0, (parseInt($chip.attr('data-left'), 10) || 0) - 1);
        const total = Math.max(left, parseInt($chip.attr('data-total'), 10) || 0);
        $chip.attr('data-left', left);
        // The ring fills as the question's answers are marked.
        const percent = total > 0 ? Math.round(((total - left) * 100) / total) : 100;
        $chip.find('.aigrader-qchip-ring').css('--aigrader-qchip-p', percent + '%');
        if (left > 0) {
            $chip.find('.aigrader-qchip-left').text(strings.qchip_left.replace('{$a}', left));
            return;
        }
        // All marked: the whole icon turns green, with a tick in place of the number.
        $chip.addClass('aigrader-qchip-done');
        $chip.find('.aigrader-qchip-left').text(strings.qchip_allmarked);
        $chip.find('.aigrader-qchip-ring').html('<i class="fa-solid fa-check" aria-hidden="true"></i>');
        checkAllMarked();
    }

    /**
     * Count the graded answers still waiting for approval, on the Approve all graded button.
     *
     * @return {void}
     */
    function updateApproveAllCount() {
        const n = $('.aigrader-card:not(.aigrader-search-hidden) .aigrader-status-graded').length;
        $('#aigrader-approveall-count').text(n);
        $('#aigrader-approveall-btn').prop('disabled', n === 0);
    }

    /**
     * Approve every graded answer that is ready, one after another.
     *
     * An answer whose Approve is still locked by the minimum review time, or that turns out to
     * need a written reason, is left for the grader to open: nothing is approved around a rule.
     *
     * @return {void}
     */
    async function approveAllGraded() {
        const ids = $('.aigrader-card:not(.aigrader-search-hidden)').filter(function() {
            return $(this).find('.aigrader-status-graded').length > 0;
        }).map(function() {
            return String($(this).data('rowid'));
        }).get();
        if (!ids.length) {
            return;
        }
        try {
            await Notification.saveCancelPromise(
                strings.approve_all_title,
                strings.approve_all_confirm.replace('{$a}', ids.length),
                strings.approve_all
            );
        } catch (e) {
            // Cancelled: nothing to do.
            return;
        }
        let approved = 0;
        let left = 0;
        for (let i = 0; i < ids.length; i++) {
            const id = ids[i];
            const $btn = $(`.aigrader-approve-btn[data-id="${id}"]`);
            showLoading(true, `${strings.saving} ${i + 1}/${ids.length}`);
            if (!$btn.length || $btn.prop('disabled')) {
                left++;
                continue;
            }
            let resp = null;
            try {
                resp = await approveGrade($btn.data('qubaid'), $btn.data('slot'), id);
            } catch (e) {
                resp = null;
            }
            if (resp && resp.ok) {
                approved++;
            } else {
                left++;
            }
        }
        showLoading(false);
        showAlert('success', strings.success, left
            ? strings.approve_all_done.replace('{$a->approved}', approved).replace('{$a->left}', left)
            : strings.approve_all_doneall.replace('{$a}', approved));
    }

    /**
     * The answers the bar steps through: every row the search leaves visible.
     *
     * @return {jQuery} The visible cards, in queue order.
     */
    function visibleCards() {
        return $('.aigrader-card:not(.aigrader-search-hidden)');
    }

    /**
     * Hide the bar and release the space it kept clear.
     *
     * @return {void}
     */
    function hideStickyBar() {
        $('#aigrader-stickybar').prop('hidden', true);
        $('body').removeClass('aigrader-has-stickybar');
        document.documentElement.style.scrollPaddingBottom = '';
    }

    /**
     * Whether the open answer's own next step (AI grade, or Approve once graded) is on screen.
     *
     * While it is, the bar steps aside: it would only repeat that button, and must never sit on
     * top of it.
     *
     * @param {jQuery} $card The open answer.
     * @param {Boolean} graded Whether it has a suggestion waiting.
     * @return {Boolean}
     */
    function ownStepOnScreen($card, graded) {
        const own = $card.find(graded ? '.aigrader-approve-btn' : '.aigrader-grade-btn').filter(':visible').get(0);
        if (!own) {
            return false;
        }
        const r = own.getBoundingClientRect();
        return r.bottom > 0 && r.top < window.innerHeight;
    }

    /**
     * Write who, which question and where in the queue into the bar.
     *
     * @param {jQuery} $bar The bar.
     * @param {jQuery} $card The open answer.
     * @return {void}
     */
    function fillStickyBarText($bar, $card) {
        const name = $card.attr('data-name') || '';
        const initials = name.split(/\s+/).filter(Boolean).map(w => w.charAt(0)).slice(0, 2).join('').toUpperCase();
        const $cards = visibleCards();
        $bar.find('.aigrader-stickybar-avatar').text(initials);
        $bar.find('.aigrader-stickybar-name').text(name);
        $bar.find('.aigrader-stickybar-question').text(strings.stickybar_question
            .replace('{$a->number}', $card.attr('data-qnum') || '')
            .replace('{$a->count}', $bar.attr('data-qcount') || '')
            .replace('{$a->title}', $card.attr('data-qtitle') || ''));
        $bar.find('.aigrader-stickybar-position').text(strings.stickybar_position
            .replace('{$a->current}', $cards.index($card) + 1)
            .replace('{$a->total}', $cards.length));
    }

    /**
     * Set the bar's mark and buttons for the state the open answer is in.
     *
     * @param {jQuery} $bar The bar.
     * @param {jQuery} $card The open answer.
     * @param {Boolean} graded Whether it has a suggestion waiting.
     * @param {Boolean} approved Whether it has been approved.
     * @return {void}
     */
    function fillStickyBarState($bar, $card, graded, approved) {
        const suggested = $card.attr('data-suggested') || '';
        const $pill = $bar.find('.aigrader-stickybar-suggested');
        $pill.prop('hidden', !(graded || approved));
        if (approved) {
            $pill.text(strings.status_approved);
        } else if (graded) {
            $pill.text(strings.suggested_grade.replace('{$a->mark} / {$a->maxmark}', suggested)
                .replace('{$a->mark}/{$a->maxmark}', suggested));
        }
        const ready = graded || approved;
        $bar.find('.aigrader-stickybar-edit').prop('disabled', !graded);
        $bar.find('.aigrader-stickybar-primary-label')
            .text(ready ? strings.stickybar_approvenext : strings.stickybar_gradefirst);
        $bar.find('.aigrader-stickybar-approve').prop('disabled', approved)
            .find('i').attr('class', (ready ? 'fa-solid fa-thumbs-up' : 'fa-solid fa-wand-magic-sparkles') + ' ag-icon-sm');
    }

    /**
     * Fill the bar at the foot of the screen for the open answer, or hide it when none is open.
     *
     * @return {void}
     */
    function updateStickyBar() {
        const $bar = $('#aigrader-stickybar');
        const $card = currentId ? $(`.aigrader-card[data-rowid="${currentId}"]`) : $();
        if (!$bar.length || !$card.length) {
            hideStickyBar();
            return;
        }
        const graded = $card.find('.aigrader-status-graded').length > 0;
        const approved = $card.hasClass('aigrader-row-approved');
        if (!approved && ownStepOnScreen($card, graded)) {
            hideStickyBar();
            return;
        }
        fillStickyBarText($bar, $card);
        fillStickyBarState($bar, $card, graded, approved);
        $bar.prop('hidden', false);
        $('body').addClass('aigrader-has-stickybar');
        // Anything scrolled into view (a focused control, a click) stops above the bar, never under it.
        document.documentElement.style.scrollPaddingBottom = ($bar.outerHeight() + 16) + 'px';
    }

    /**
     * When more than one answer is open, make the one being read the bar's answer.
     *
     * The one being read is the last open answer whose top has passed 40% of the way down
     * the window. With a single answer open, the answer the grader opened stays the one.
     *
     * @return {void}
     */
    function followOpenAnswer() {
        const $open = $('.aigrader-qdetail:not([hidden])');
        if ($open.length < 2) {
            return;
        }
        const line = window.innerHeight * 0.4;
        let pick = null;
        $open.each(function() {
            const $card = $(this).closest('.aigrader-card');
            if ($card.hasClass('aigrader-search-hidden')) {
                return;
            }
            if (this.closest('.aigrader-card').getBoundingClientRect().top <= line || pick === null) {
                pick = String($card.data('rowid'));
            }
        });
        if (pick !== null && pick !== currentId) {
            currentId = pick;
            updateStickyBar();
        }
    }

    /** @var {Array|null} The assessor's saved comments, once loaded. */
    let savedComments = null;

    /**
     * Fill every comment picker on the page from the saved comments.
     *
     * @return {void}
     */
    function renderCommentPickers() {
        const list = savedComments || [];
        const options = `<option value="">${escapeHtml(list.length ? strings.comments_insert : strings.comments_none)}</option>`
            + list.map(c => `<option value="${c.id}">${escapeHtml(c.comment.length > 90
                ? c.comment.slice(0, 87) + '...' : c.comment)}</option>`).join('');
        $('.aigrader-comment-picker').each(function() {
            $(this).html(options).prop('disabled', !list.length);
        });
        $('.aigrader-comment-remove').prop('disabled', !list.length);
    }

    /**
     * Ask the server for the comments, or change them, and redraw the pickers.
     *
     * @param {Object} data The action and its parameters.
     * @return {void}
     */
    function commentsRequest(data) {
        $.post(config.ajaxurl, Object.assign({sesskey: config.sesskey, cmid: config.cmid}, data), null, 'json')
            .done(resp => {
                if (resp && resp.ok) {
                    savedComments = resp.comments || [];
                    renderCommentPickers();
                }
            });
    }

    /**
     * Show or hide the saved-comments bar under an answer's feedback while it is being edited.
     *
     * @param {String} id The row identifier, qubaid-slot.
     * @param {Boolean} show Whether the feedback is being edited.
     * @return {void}
     */
    function showCommentBar(id, show) {
        let $bar = $('#comment-bar-' + id);
        if (!$bar.length) {
            $bar = $(`<div class="aigrader-comment-bar" id="comment-bar-${id}" hidden>
                <label class="aigrader-sr-only" for="comment-picker-${id}">${escapeHtml(strings.comments_insert)}</label>
                <select class="${config.selectClass || 'form-select'} aigrader-comment-picker" id="comment-picker-${id}"
                        data-id="${id}"></select>
                <button type="button" class="${BTN_SM_OUTLINE} aigrader-comment-save" data-id="${id}">
                    <i class="fa-regular fa-bookmark ag-icon-sm" aria-hidden="true"></i> ${escapeHtml(strings.comments_save)}
                </button>
                <button type="button" class="${BTN_SM_OUTLINE} aigrader-comment-remove" data-id="${id}"
                        title="${escapeHtml(strings.comments_remove_hint)}">
                    ${escapeHtml(strings.comments_remove)}
                </button>
            </div>`);
            $('#feedback-edit-' + id).after($bar);
        }
        $bar.prop('hidden', !show);
        if (show) {
            if (savedComments === null) {
                savedComments = [];
                commentsRequest({action: 'listcomments'});
            }
            renderCommentPickers();
        }
    }

    /**
     * Open the answer before the current one.
     *
     * @return {void}
     */
    function goToPreviousAnswer() {
        const $cards = visibleCards();
        const from = currentId ? $cards.index($(`.aigrader-card[data-rowid="${currentId}"]`)) : $cards.length;
        if (from <= 0) {
            return;
        }
        const $prev = $cards.eq(from - 1);
        if (currentId) {
            setRowExpanded(currentId, false);
        }
        const id = String($prev.data('rowid'));
        setRowExpanded(id, true);
        window.scrollTo({top: $prev.offset().top - 90, behavior: 'smooth'});
    }

    /**
     * Keyboard shortcuts on the marking screen.
     *
     * J and K move to the next and previous answer, O opens or closes it, G asks for a
     * suggestion, E edits the feedback, A approves, and ? lists them. Never while typing.
     *
     * @param {KeyboardEvent} e The key press.
     * @return {void}
     */
    function handleShortcut(e) {
        if (e.ctrlKey || e.metaKey || e.altKey) {
            return;
        }
        const t = e.target;
        if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) {
            return;
        }
        const key = e.key;
        const $card = currentId ? $(`.aigrader-card[data-rowid="${currentId}"]`) : $();
        const actions = {
            j: () => goToNextAnswer(),
            k: () => goToPreviousAnswer(),
            o: () => {
                if (currentId) {
                    setRowExpanded(currentId, $('#detail-' + currentId).prop('hidden'));
                } else {
                    goToNextAnswer();
                }
            },
            g: () => $card.find('.aigrader-grade-btn:visible:not(:disabled)').first().trigger('click'),
            e: () => $('.aigrader-stickybar-edit').trigger('click'),
            a: () => {
                const $approve = $card.find('.aigrader-approve-btn:not(:disabled)').first();
                if ($approve.length) {
                    $approve.trigger('click');
                }
            },
            '?': () => $('#aigrader-shortcuts').prop('hidden', !$('#aigrader-shortcuts').prop('hidden')),
        };
        const run = actions[key === '?' ? '?' : String(key).toLowerCase()];
        if (run && (key !== 'e' || currentId)) {
            e.preventDefault();
            run();
        }
    }

    /**
     * Close the open answer and open the next one that is not yet approved.
     *
     * @return {void}
     */
    function goToNextAnswer() {
        const $cards = visibleCards();
        const from = currentId ? $cards.index($(`.aigrader-card[data-rowid="${currentId}"]`)) : -1;
        const $next = $cards.slice(from + 1).not('.aigrader-row-approved').first();
        if (currentId) {
            setRowExpanded(currentId, false);
        }
        if (!$next.length) {
            currentId = null;
            updateStickyBar();
            return;
        }
        const id = String($next.data('rowid'));
        setRowExpanded(id, true);
        const top = $next.offset().top - 90;
        window.scrollTo({top: top, behavior: 'smooth'});
    }

    /**
     * Set the status pill on a response's row.
     *
     * @param {String} id The row identifier, qubaid-slot.
     * @param {String} state One of pending, grading, graded or approved.
     * @return {void}
     */
    function setRowStatus(id, state) {
        const labels = {
            pending: strings.status_pending,
            grading: strings.status_grading,
            graded: strings.status_graded,
            approved: strings.status_approved,
            manual: strings.status_manual
        };
        const variants = {
            pending: 'mds-badge--subtle mds-badge--secondary',
            grading: 'mds-badge--info',
            graded: 'mds-badge--success',
            approved: 'mds-badge--success',
            manual: 'mds-badge--warning'
        };
        $('#status-' + id)
            .removeClass('aigrader-status-pending aigrader-status-grading '
                + 'aigrader-status-graded aigrader-status-approved aigrader-status-manual '
                + 'mds-badge--subtle mds-badge--secondary mds-badge--info '
                + 'mds-badge--success mds-badge--warning')
            .addClass('aigrader-status-' + state)
            .addClass(variants[state] || variants.pending)
            .text(labels[state] || labels.pending);
    }

    /**
     * Send the assessor's decision to the server and save the mark.
     *
     * The mark is read from the dropdown as an absolute value and sent unchanged; the
     * criteria scores and the edited feedback go with it, so the record stores what the
     * assessor actually approved.
     *
     * Approve and save grade to Moodle
     *
     * @param {Number} qubaid The question usage this response belongs to.
     * @param {Number} slot The slot within that usage.
     * @param {String} id The row identifier, qubaid-slot.
     * @return {void}
     */
    function approveGrade(qubaid, slot, id) {
        // The dropdown's value is an absolute mark. It is sent as-is and the server stores
        // it unchanged; nothing is routed through a percentage on the way.
        const $select = $('#grade-select-' + id);
        const mark = parseFloat($select.val());
        if (!isFinite(mark)) {
            showAlert('error', strings.error, strings.error_nomarkselected);
            return $.Deferred().resolve({ok: false}).promise();
        }
        const feedbackRaw = $('#feedback-edit-' + id).val();
        // The criteria breakdown is saved with the feedback so the learner sees it on the
        // quiz review page, where the plugin's stylesheet is not loaded - which is why that
        // markup carries inline styles.
        const criteriaHtml = $('#criteria-' + id).val() || '';
        const feedbackHtml = criteriaHtml + formatFeedbackHtml(feedbackRaw);
        const $btn = $(`.aigrader-approve-btn[data-id="${id}"]`);


        $btn.prop('disabled', true)
            .html(`<span class="aigrader-spinner"></span> ${strings.saving}`);

        // Sent through Moodle's web service layer (quiz_aigrader_approve_mark, 5.2.0), which checks
        // the session, the login and every parameter's type before the plugin's own checks run.
        const args = {
            cmid: Number(config.cmid),
            qubaid: Number(qubaid),
            slot: Number(slot),
            mark: String(mark),
            feedbackhtml: feedbackHtml,
            // Recorded on the decision so the feedback the learner received can be explained.
            policymode: config.fullMarksFeedback || 'strengths',
            // The breakdown behind the mark, recorded with the decision.
            criteria: $('#criteriadata-' + id).val() || '',
            // Present only once the assessor has acknowledged a flagged attempt. The server
            // decides whether an acknowledgement was required; sending one never implies it was.
            acknowledgement: $(`#aigrader-ack-${id} textarea`).val() || ''
        };

        return Ajax.call([{methodname: 'quiz_aigrader_approve_mark', args: args}])[0]
        .done(resp => {
            log('APPROVE response:', resp);

            if (!resp.ok) {
                $btn.prop('disabled', false).html(strings.approve_save);

                // The attempt is flagged for assessor review. Ask for the reason in the card
                // rather than in a browser dialog, which would block every later tool call,
                // and resend only once the assessor has written something.
                if (resp.needsacknowledgement && $(`#aigrader-ack-${id}`).length === 0) {
                    $btn.before(
                        `<div id="aigrader-ack-${id}" class="mds-textarea aigrader-ack">` +
                        `<div class="mds-textarea-label-row">` +
                        `<label class="mds-textarea-label"` +
                        ` for="aigrader-ack-input-${id}">${escapeHtml(resp.message)}</label>` +
                        `</div>` +
                        `<div class="mds-textarea-field-wrapper">` +
                        `<textarea id="aigrader-ack-input-${id}"` +
                        ` class="mds-textarea-field aigrader-ack-input" rows="2"></textarea>` +
                        `</div>` +
                        `</div>`
                    );
                    $(`#aigrader-ack-input-${id}`).trigger('focus');
                    return;
                }

                showAlert('error', strings.error, resp.message);
                return;
            }

            // Show saved state
            const $card = $('#feedback-' + id + ' .aigrader-feedback-card');
            $card.removeClass('aigrader-pending-approval').addClass('aigrader-approved');

            // Replace the editable area with static feedback. The label reports the mark the
            // server confirmed it stored, not the one the browser sent, so a rejected or
            // adjusted mark can never be displayed back as if it had been saved.
            const savedMark = resp.mark !== undefined ? parseFloat(resp.mark) : mark;
            const savedMax = responseMaxMark(resp);
            const gradeLabel = formatMark(savedMark) + ' / ' + (savedMax === null ? '?' : formatMark(savedMax));

            // The card is kept, not rebuilt: the assessor keeps the criteria breakdown and
            // the feedback in front of them, and only the controls change state. Rebuilding
            // it threw away the breakdown at the moment the decision was recorded.
            setRowStatus(id, 'approved');
            $('#saved-pill-' + id).prop('hidden', true);
            $('#review-hint-' + id).prop('hidden', true);
            $(`.aigrader-toggle-edit-btn[data-id="${id}"]`).prop('hidden', true);
            $('#edit-actions-' + id).prop('hidden', true);
            $('#grade-select-' + id).prop('disabled', true);
            $('#feedback-edit-' + id).prop('readonly', true).removeClass('is-editing');
            $('#suggested-' + id).text(gradeLabel);

            $btn.removeClass('btn-primary')
                .addClass('aigrader-btn-saved')
                .prop('disabled', true)
                .html(`<i class="fa-solid fa-circle-check ag-icon-sm" aria-hidden="true"></i> `
                    + escapeHtml(strings.savedtogradebook));

            // Update grade column
            $('#grade-' + id)
                .text(gradeLabel)
                .removeClass('aigrader-grade-pending');

            showAlert('success', strings.success, strings.grade_saved);

            // The row stays in the queue, marked Approved, so the grader keeps their place and can
            // see what is done; it leaves the queue the next time the page is opened. Its card
            // closes after a moment, unless the bar has already moved on to the next answer.
            renderDecision(id, 'approved');
            $(`.aigrader-card[data-rowid="${id}"]`).addClass('aigrader-row-approved');
            approvedThisVisit++;
            countDownQuestionChip(slot);
            updateEssayCount();
            checkAllMarked();
            setTimeout(() => {
                if (currentId !== id) {
                    setRowExpanded(id, false);
                }
                lockNextApproveButton();
            }, 1500);
        })
        .fail((ex) => {
            $btn.prop('disabled', false).html(strings.approve_save);
            // Surface the server's own reason (for example an expired session) when there is one,
            // instead of always showing a generic connection error.
            showAlert('error', strings.error, (ex && ex.message) || strings.error_connection);
        });
    }

    /**
     * Update the count on the Grade All button.
     *
     * Counts only the rows the current search leaves visible, because those are the
     * ones Grade All will act on.
     *
     * Update the essay count badge on Grade All button
     * Shows how many essays will be graded (respects search filter)
     * @return {void}
     */
    function updateEssayCount() {
        const ungradedCount = gradeAllTargets().length;
        $('#aigrader-essay-count').text(ungradedCount);

        // Disable Grade All button if no essays to grade
        if (ungradedCount === 0) {
            $('#aigrader-gradeall-btn').prop('disabled', true).addClass('aigrader-btn-disabled');
        } else {
            $('#aigrader-gradeall-btn').prop('disabled', false).removeClass('aigrader-btn-disabled');
        }
    }

    /**
     * The answers Grade all will ask about.
     *
     * Every answer in this view still without a suggestion, on every page. While the search
     * box on the page is narrowing the rows, only the rows it leaves showing.
     *
     * @return {Array} Entries of {id, qubaid, slot, $btn}; $btn is empty for an answer on another page.
     */
    function gradeAllTargets() {
        const searching = ($('#aigrader-search').val() || '').trim() !== '';
        const out = [];
        if (searching) {
            $('.aigrader-card:not(.aigrader-search-hidden) .aigrader-grade-btn:not(:disabled)').each(function() {
                const $btn = $(this);
                out.push({id: `${$btn.data('qubaid')}-${$btn.data('slot')}`,
                    qubaid: $btn.data('qubaid'), slot: $btn.data('slot'), $btn: $btn});
            });
            return out;
        }
        needSuggestion.forEach((entry, id) => {
            const $btn = $(`.aigrader-card[data-rowid="${id}"] .aigrader-grade-btn:not(:disabled)`);
            // On this page but with no button (an attachment-only answer, or one in flight): skip.
            if (!$btn.length && $(`.aigrader-card[data-rowid="${id}"]`).length) {
                return;
            }
            out.push({id: id, qubaid: entry.q, slot: entry.s, $btn: $btn});
        });
        return out;
    }

    /**
     * Ask for a suggestion for an answer that is not on this page.
     *
     * The server keeps it, so the answer shows it when its page is opened.
     *
     * @param {Object} entry The answer: id, qubaid and slot.
     * @param {Function} callback Called with the reply.
     * @return {void}
     */
    function suggestOffPage(entry, callback) {
        $.post(config.ajaxurl, {
            action: 'suggest',
            sesskey: config.sesskey,
            cmid: config.cmid,
            qubaid: entry.qubaid,
            slot: entry.slot,
            language: $('#aigrader-feedback-language').val() || config.language || ''
        }, null, 'json')
        .done(resp => {
            if (resp && resp.ok) {
                needSuggestion.delete(entry.id);
                offPageDone++;
                if (resp.credits !== undefined) {
                    updateCredits(resp.credits);
                }
            }
            callback(resp || {ok: false});
        })
        .fail(() => callback({ok: false, 'error_code': 'CONNECTION', message: strings.error_connection}));
    }

    /**
     * Grade every response the current search leaves visible.
     *
     * Two requests run at a time: enough to be quick on a large queue without putting a
     * burst of grading requests on the server for one assessor pressing one button.
     *
     * @return {void}
     */
    function gradeAll() {
        // Every answer in this view without a suggestion, this page first, then the rest.
        const targets = gradeAllTargets().sort((a, b) => (b.$btn.length ? 1 : 0) - (a.$btn.length ? 1 : 0));

        if (!targets.length) {
            showAlert('warning', strings.no_essays, strings.no_essays_message);
            return;
        }

        const total = targets.length;
        offPageDone = 0;
        const parallellimit = 2;
        const delaybetween = 100;
        let completed = 0;
        let currentindex = 0;
        let activerequests = 0;
        // Every response still in flight schedules gradeNext() when it finishes, so the
        // last few all arrive at the finished branch. Announcing completion there once per
        // arrival showed the assessor the same success alert two or three times.
        let announced = false;
        let succeeded = 0;
        let failed = 0;
        // Set when a reply shows every remaining request would fail the same way (key refused,
        // no credits, suggestions paused, service down): the queue stops and says why.
        let stopped = null;
        const STOPCODES = ['SERVICE_AUTH', 'INSUFFICIENT_CREDITS', 'AI_PAUSED', 'SERVICE_UNAVAILABLE', 'CONNECTION'];

        showLoading(true, `${strings.grading} 0/${total}`);

        /**
         * Start as many requests as the parallel limit allows, and announce the end once.
         *
         * @return {void}
         */
        function gradeNext() {
            if (completed >= total || (stopped && activerequests === 0)) {
                if (announced) {
                    return;
                }
                announced = true;
                showLoading(false);
                if (stopped) {
                    showAlert('error', strings.error_grading, stopped.message || strings.error_connection);
                } else if (failed) {
                    showAlert('warning', strings.grading_complete, strings.grading_partial_message
                        .replace('{$a->done}', succeeded).replace('{$a->failed}', failed));
                } else {
                    showAlert(
                        'success',
                        strings.grading_complete,
                        strings.grading_complete_message.replace('{$a}', succeeded)
                            + (offPageDone ? ' ' + strings.grading_otherpages.replace('{$a}', offPageDone) : '')
                    );
                }
                updateEssayCount();
                return;
            }

            while (!stopped && activerequests < parallellimit && currentindex < total) {
                const target = targets[currentindex];
                currentindex++;
                activerequests++;
                if (target.$btn.length) {
                    gradeOneAsync(target.qubaid, target.slot, target.$btn, oneFinished);
                } else {
                    suggestOffPage(target, oneFinished);
                }
            }
        }

        /**
         * One response has come back: count it, free its slot, and look for the next.
         *
         * Declared outside the loop so every request shares the one set of counters, which
         * is what the progress figure is read from.
         *
         * @param {Object} resp The reply for this response: ok, and on failure error_code and message.
         * @return {void}
         */
        function oneFinished(resp) {
            if (resp && resp.ok) {
                succeeded++;
            } else {
                failed++;
                if (resp && STOPCODES.indexOf(resp.error_code) !== -1) {
                    stopped = stopped || resp;
                }
            }
            completed++;
            activerequests--;
            showLoading(true, `${strings.grading} ${completed}/${total}`);
            setTimeout(gradeNext, delaybetween);
        }

        gradeNext();
    }

    /* ---------------------------------------------------------
     * gradeOneAsync - grade with callback for batch processing
     * --------------------------------------------------------- */

    /**
     * Load and render the list of reference documents for this quiz.
     *
     * Reference documents - list
     * @return {void}
     */
    function loadDocuments() {
        const $list = $('#aigrader-documents-list');
        $list.html('<div class="aigrader-documents-loading">' + strings.loading + '</div>');

        $.post(config.ajaxurl, {
            action: 'listdocs',
            cmid: config.cmid,
            sesskey: config.sesskey
        }, null, 'json')
        .done(resp => {
            log('Documents response:', resp);

            if (!resp.ok || !resp.documents || resp.documents.length === 0) {
                // With uploads turned off and nothing attached, the panel has nothing to
                // show and nothing to offer, so it goes.
                if (String($('#aigrader-documents').data('uploads')) === '0') {
                    $('#aigrader-documents').prop('hidden', true);
                    return;
                }
                $list.html('<div class="aigrader-no-documents">' + strings.no_documents + '</div>');
                return;
            }
            $('#aigrader-documents').prop('hidden', false);

            let html = '';
            resp.documents.forEach(doc => {
                const docVariants = {
                    ready: 'mds-badge--success',
                    processing: 'mds-badge--info',
                    failed: 'mds-badge--danger'
                };
                const statusClass = 'mds-badge mds-badge--pill '
                    + (docVariants[doc.status] || 'mds-badge--subtle mds-badge--secondary')
                    + ' aigrader-doc-status-' + doc.status;
                const statusText = strings['document_' + doc.status] || doc.status;
                const sizeKB = Math.round((parseInt(doc.sizeBytes, 10) || 0) / 1024);

                html += `<div class="aigrader-doc-item" data-docid="${escapeHtml(doc.id)}">
                    <div class="aigrader-doc-icon">
                        <i class="fa-regular fa-file-lines" aria-hidden="true"></i>
                    </div>
                    <div class="aigrader-doc-info">
                        <div class="aigrader-doc-name">${escapeHtml(doc.filename)}</div>
                        <div class="aigrader-doc-meta">${sizeKB} KB</div>
                    </div>
                    <span class="aigrader-doc-status ${statusClass}">${escapeHtml(statusText)}</span>
                    <button type="button" data-docid="${escapeHtml(doc.id)}"
                            class="mds-btn btn btn-ghost mds-btn--size-sm aigrader-doc-delete"
                            aria-label="${escapeHtml(strings.document_delete)}"
                            title="${escapeHtml(strings.document_delete)}">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                             fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <polyline points="3 6 5 6 21 6"/>
                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6
                                     m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
                        </svg>
                    </button>
                </div>`;
            });

            $list.html(html);
        })
        .fail(() => {
            $list.html('<div class="aigrader-no-documents">' + strings.error_connection + '</div>');
        });
    }

    /**
     * Upload one reference document and refresh the list.
     *
     * Reference documents - upload
     *
     * @param {File} file The file the assessor chose.
     * @return {void}
     */
    function uploadDocument(file) {
        log('Uploading document:', file.name);

        const formData = new FormData();
        formData.append('file', file);
        formData.append('action', 'uploaddoc');
        formData.append('cmid', config.cmid);
        formData.append('sesskey', config.sesskey);

        showLoading(true, strings.extracting_text);

        $.ajax({
            url: config.ajaxurl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json'
        })
        .done(resp => {
            showLoading(false);
            log('Upload response:', resp);

            if (resp.ok) {
                showAlert('success', strings.success, strings.document_uploaded);
                loadDocuments();
            } else {
                showAlert('error', strings.error, resp.message || strings.document_upload_error);
            }
        })
        .fail(() => {
            showLoading(false);
            showAlert('error', strings.error, strings.error_connection);
        });
    }

    /**
     * Delete one reference document, after the assessor confirms.
     *
     * Reference documents - delete
     *
     * @param {Number} docId The document to delete.
     * @return {void}
     */
    function deleteDocument(docId) {
        // Moodle's own confirmation dialogue rather than the browser's confirm(): it is styled,
        // translated and accessible. deleteCancelPromise is newer than saveCancelPromise, so the
        // older one is the fallback on sites that do not have it yet.
        const ask = Notification.deleteCancelPromise || Notification.saveCancelPromise;
        ask(strings.document_delete, strings.document_delete_confirm, strings.document_delete)
            .then(() => {
                sendDelete(docId);
                return true;
            })
            .catch(() => {
                // Cancelled: nothing to do.
            });
    }

    /**
     * Ask the server to delete one reference document, once the assessor has confirmed.
     *
     * @param {String} docId The document to delete.
     * @return {void}
     */
    function sendDelete(docId) {
        $.post(config.ajaxurl, {
            action: 'deletedoc',
            cmid: config.cmid,
            sesskey: config.sesskey,
            docid: docId
        }, null, 'json')
        .done(resp => {
            log('Delete response:', resp);

            if (resp.ok) {
                showAlert('success', strings.success, strings.document_deleted);
                loadDocuments();
            } else {
                showAlert('error', strings.error, resp.message || strings.error);
            }
        })
        .fail(() => {
            showAlert('error', strings.error, strings.error_connection);
        });
    }

    /**
     * Load this quiz's extra instructions and feedback language.
     *
     * Extra Instructions - load settings
     * @return {void}
     */
    function loadSettings() {
        log('Loading quiz settings...');

        $.post(config.ajaxurl, {
            action: 'getsettings',
            cmid: config.cmid,
            sesskey: config.sesskey
        }, null, 'json')
        .done(resp => {
            log('Settings response:', resp);

            if (resp.ok && resp.settings) {
                $('#aigrader-extra-instructions').val(resp.settings.extraInstructions || '');
                // An empty language means the quiz has none of its own: the server then uses
                // the site default, or each learner's language where the site says so.
                let savedLanguage = resp.settings.feedbackLanguage || '';
                const langSelect = document.getElementById('aigrader-feedback-language');
                if (langSelect) {
                    langSelect.value = savedLanguage;
                    if (langSelect.value !== savedLanguage) {
                        // Not offered here (e.g. saved as "follow the learner" before the site
                        // default changed): show and use the site's starting value instead.
                        savedLanguage = config.defaultLanguage || '';
                        langSelect.value = savedLanguage;
                    }
                }
                // Grading sends this, so it must match what the dropdown shows.
                config.language = savedLanguage;
                log('Language set from saved settings:', config.language);
            }
        })
        .fail(() => {
            log('Failed to load settings');
        });
    }

    /**
     * Save this quiz's extra instructions and feedback language.
     *
     * Extra Instructions - save settings
     * @return {void}
     */
    function saveSettings() {
        const instructions = $('#aigrader-extra-instructions').val();
        // Use native JavaScript to get dropdown value (more reliable than jQuery for selects)
        const langSelect = document.getElementById('aigrader-feedback-language');
        const feedbackLanguage = langSelect ? langSelect.value : (config.language || '');
        const $btn = $('#aigrader-save-instructions');
        const $status = $('#aigrader-instructions-status');

        log('Saving settings - language select value:', feedbackLanguage);

        $btn.prop('disabled', true);
        $status.html(`<span class="aigrader-spinner"></span>`);

        // CRITICAL: Update config.language immediately so grading uses the new language
        config.language = feedbackLanguage;
        log('Language updated on save:', config.language);

        $.post(config.ajaxurl, {
            action: 'savesettings',
            cmid: config.cmid,
            sesskey: config.sesskey,
            extraInstructions: instructions,
            feedbackLanguage: feedbackLanguage
        }, null, 'json')
        .done(resp => {
            log('Save settings response:', resp);
            $btn.prop('disabled', false);

            if (resp.ok) {
                $status.html(
                    '<i class="fa-solid fa-check aigrader-saved-icon" aria-hidden="true"></i> '
                    + escapeHtml(strings.instructions_saved)
                );
                setTimeout(() => $status.html(''), 3000);
            } else {
                $status.html(`<span class="aigrader-error-text">${escapeHtml(resp.message || strings.error)}</span>`);
            }
        })
        .fail(() => {
            $btn.prop('disabled', false);
            $status.html(`<span class="aigrader-error-text">${strings.error_connection}</span>`);
        });
    }

    // Every language string this module renders, in one list. The request below and the
    // assignment that follows it are both built from this list, so the two cannot drift
    // apart. Keeping a second, positional list in step by hand is how a string ends up
    // displayed under the wrong name.
    const STRING_KEYS = [
        'grading_otherpages',
        'comments_insert',
        'comments_none',
        'comments_save',
        'comments_saved',
        'comments_remove',
        'comments_remove_hint',
        'finished_title',
        'finished_text',
        'finished_back',
        'processing',
        'grading',
        'success',
        'error',
        'error_connection',
        'error_fetching_credits',
        'error_fetching_credits_title',
        'setup_needed',
        'setup_open',
        'error_grading',
        'no_essays',
        'no_essays_message',
        'grading_complete',
        'feedback',
        'show_more',
        'show_less',
        'show_all_responses',
        'show_ungraded_only',
        'loading',
        'extracting_text',
        'no_documents',
        'document_ready',
        'document_processing',
        'document_failed',
        'document_delete',
        'document_delete_confirm',
        'document_uploaded',
        'document_upload_error',
        'document_deleted',
        'ai_grade',
        'pending_approval',
        'approve_save',
        'saving',
        'saved_to_gradebook',
        'grade_saved',
        'grade_label',
        'grade_0',
        'grade_1',
        'grade_2',
        'grade_3',
        'instructions_saved',
        'regrading',
        'regrading_complete',
        'no_graded_essays',
        'no_graded_essays_message',
        'confirm_regrade',
        'feedback_strengths',
        'feedback_improvements',
        'feedback_suggestions',
        'feedback_other',
        'feedback_none',
        'feedback_notrecorded',
        'notgraded',
        'previousattempt',
        'edit_feedback',
        'update_preview',
        'review_countdown',
        'no_grading_data',
        'attemptnumber',
        'attemptnumberofmax',
        'all_graded',
        'all_graded_message',
        'error_nomaxmark',
        'error_nomarkselected',
        'criteria_heading',
        'criteria_heading_inferred',
        'criteria_heading_extracted',
        'policy_withheld',
        'policy_not_applied',
        'suggested_grade',
        'feedback_to_learner',
        'edit',
        'save_changes',
        'cancel',
        'changes_saved',
        'savedtogradebook',
        'read_answer_first',
        'status_pending',
        'status_grading',
        'status_graded',
        'status_approved',
        'status_manual',
        'criteria_total',
        'grading_complete_message',
        'learner_preview',
        'byok_badge_label',
        'byok_badge_title',
        'byok_badge_value',
        'grading_partial_message',
        'decision_approve',
        'approve_all',
        'approve_all_title',
        'approve_all_confirm',
        'approve_all_done',
        'approve_all_doneall',
        'stickybar_approvenext',
        'stickybar_gradefirst',
        'stickybar_question',
        'stickybar_position',
        'ai_grade',
        'qchip_left',
        'qchip_allmarked',
    ];

    /**
     * Fetch every string this module renders.
     *
     * @return {Promise} Resolves once the strings are held.
     */
    function loadStrings() {
        const request = STRING_KEYS.map(key => ({key: key, component: 'quiz_aigrader'}));

        return Str.get_strings(request).then(result => {
            STRING_KEYS.forEach((key, index) => {
                strings[key] = result[index];
            });

            return true;
        });
    }

    /**
     * Attach every event handler the report needs.
     * @return {void}
     */
    function registerHandlers() {
        // Remember whether this assessor keeps the setup panel open. Browser storage can be
        // unavailable or full, so a failure simply keeps the default (folded).
        const setup = document.getElementById('aigrader-setup');
        if (setup) {
            try {
                setup.open = window.localStorage.getItem('quiz_aigrader_setup_open') === '1';
            } catch (e) {
                setup.open = false;
            }
            setup.addEventListener('toggle', () => {
                try {
                    window.localStorage.setItem('quiz_aigrader_setup_open', setup.open ? '1' : '0');
                } catch (e) {
                    // Nothing to do: the panel still opens and closes.
                }
            });
        }
        $(document).on('click', '#aigrader-refresh-btn', fetchCredits);
        $(document).on('click', '.aigrader-alert .mds-alert-dismiss-button', function() {
            $(this).closest('.aigrader-alert').remove();
        });

        document.addEventListener('keydown', handleShortcut);

        // Saved comments: insert one where the cursor is, save the selected text (or all of
        // it) as a new one, or remove the one chosen in the list.
        $(document).on('change', '.aigrader-comment-picker', function() {
            const id = $(this).data('id');
            const chosen = (savedComments || []).find(c => String(c.id) === $(this).val());
            if (!chosen) {
                return;
            }
            const ta = document.getElementById('feedback-edit-' + id);
            const start = ta.selectionStart ?? ta.value.length;
            const end = ta.selectionEnd ?? ta.value.length;
            const before = ta.value.slice(0, start);
            const gap = before && !/\s$/.test(before) ? ' ' : '';
            ta.value = before + gap + chosen.comment + ta.value.slice(end);
            ta.selectionStart = ta.selectionEnd = start + gap.length + chosen.comment.length;
            $(ta).trigger('input').trigger('focus');
            $(this).val('');
        });
        $(document).on('click', '.aigrader-comment-save', function() {
            const ta = document.getElementById('feedback-edit-' + $(this).data('id'));
            const picked = ta.value.slice(ta.selectionStart, ta.selectionEnd).trim();
            const text = picked || ta.value.trim();
            if (text) {
                commentsRequest({action: 'savecomment', comment: text});
                showAlert('success', strings.success, strings.comments_saved);
            }
        });
        $(document).on('click', '.aigrader-comment-remove', function() {
            const id = $(this).data('id');
            const chosen = $('#comment-picker-' + id).val();
            if (!chosen) {
                showAlert('info', strings.comments_remove, strings.comments_remove_hint);
                return;
            }
            commentsRequest({action: 'deletecomment', commentid: chosen});
        });
        $(document).on('click', '.aigrader-shortcuts-toggle', function(e) {
            e.preventDefault();
            $('#aigrader-shortcuts').prop('hidden', !$('#aigrader-shortcuts').prop('hidden'));
        });

        // Folding the Marking criteria check away is remembered, until what it reports changes.
        $('#aigrader-critcheck').on('toggle', function() {
            $.post(config.ajaxurl, {
                action: 'critcheckfold',
                sesskey: config.sesskey,
                cmid: config.cmid,
                fingerprint: this.open ? '' : ($(this).attr('data-fingerprint') || '')
            });
        });

        $(document).on('click', '.aigrader-expand-btn', function(e) {
            e.preventDefault();
            const id = $(this).data('rowid');
            setRowExpanded(id, $('#detail-' + id).prop('hidden'));
        });

        // Clicking anywhere on the summary row toggles it too, except on a link or button,
        // which have their own jobs.
        $(document).on('click', '.aigrader-qrow', function(e) {
            if ($(e.target).closest('a, button').length) {
                return;
            }
            const id = $(this).closest('.aigrader-card').data('rowid');
            if (id !== undefined) {
                setRowExpanded(id, $('#detail-' + id).prop('hidden'));
            }
        });

        // The assessor scores a criterion: clamp it, store it, and let the mark follow.
        $(document).on('input change', '.aigrader-crit-input', function() {
            const id = $(this).data('card');
            const i = parseInt($(this).data('index'), 10);
            const criteria = readCriteria(id);
            if (!criteria[i]) {
                return;
            }
            const max = criteria[i].max > 0 ? criteria[i].max : 1;
            let v = parseFloat($(this).val());
            if (!isFinite(v)) {
                v = 0;
            }
            v = Math.min(Math.max(roundMark(v), 0), max);
            criteria[i].awarded = v;
            $('#criteriadata-' + id).val(JSON.stringify(criteria));
            applyCriteriaScores(id);
        });

        // Put a cleaned value back in the box when the assessor leaves it, so a typed
        // 99 on a 10-mark criterion does not sit there looking accepted.
        $(document).on('blur', '.aigrader-crit-input', function() {
            const id = $(this).data('card');
            const i = parseInt($(this).data('index'), 10);
            const criteria = readCriteria(id);
            if (criteria[i]) {
                $(this).val(formatMark(criteria[i].awarded));
            }
        });

        // Re-derive the feedback whenever the assessor changes the mark, so the text in the
        // editor always matches the judgement being made.
        $(document).on('change', '.aigrader-grade-dropdown', function() {
            const id = $(this).attr('id').replace(/^grade-select-/, '');
            refreshFeedbackForCard(id);
        });

        $(document).on('click', '.aigrader-grade-btn', function() {
            gradeOne($(this).data('qubaid'), $(this).data('slot'), $(this));
        });

        $(document).on('click', '#aigrader-gradeall-btn', gradeAll);

        // The Decision column: grade this one answer without opening it, or approve its suggestion.
        $(document).on('click', '.aigrader-decision-grade', function() {
            const id = String($(this).data('id'));
            const $btn = $(`.aigrader-card[data-rowid="${id}"] .aigrader-grade-btn`);
            if ($btn.length) {
                gradeOneAsync($btn.data('qubaid'), $btn.data('slot'), $btn, () => true);
            }
        });
        $(document).on('click', '.aigrader-decision-approve', function() {
            const id = String($(this).data('id'));
            const $btn = $(`.aigrader-approve-btn[data-id="${id}"]`);
            // Still inside the minimum review time: open the answer, where the countdown is.
            if (!$btn.length || $btn.prop('disabled')) {
                setRowExpanded(id, true);
                return;
            }
            approveGrade($btn.data('qubaid'), $btn.data('slot'), id).then(resp => {
                // Needs a written reason: open the card, where the box for it now is.
                if (resp && !resp.ok && resp.needsacknowledgement) {
                    setRowExpanded(id, true);
                }
                return resp;
            }).catch(Notification.exception);
        });
        $(document).on('click', '#aigrader-approveall-btn', approveAllGraded);

        // Group by: reload the queue in the chosen order. The choice is remembered.
        $(document).on('change', '#aigrader-groupby', function() {
            const url = new URL($(this).data('url'), window.location.href);
            url.searchParams.set('groupby', $(this).val());
            window.location.href = url.toString();
        });

        // The bar at the foot of the screen.
        $(document).on('click', '.aigrader-stickybar-skip', goToNextAnswer);
        // The bar follows the scroll: it shows once the open answer's own buttons are off screen.
        let barFrame = null;
        // With every answer open, the bar follows the answer being read.
        followOpenAnswer();
        window.addEventListener('scroll', () => {
            if (barFrame === null) {
                barFrame = window.requestAnimationFrame(() => {
                    barFrame = null;
                    followOpenAnswer();
                    if (currentId) {
                        updateStickyBar();
                    }
                });
            }
        }, {passive: true, capture: true});
        $(document).on('click', '.aigrader-stickybar-edit', function() {
            if (!currentId) {
                return;
            }
            $(`.aigrader-toggle-edit-btn[data-id="${currentId}"]`).trigger('click');
            const $ta = $('#feedback-edit-' + currentId);
            if ($ta.length) {
                $ta[0].scrollIntoView({block: 'center', behavior: 'smooth'});
                $ta.trigger('focus');
            }
        });
        $(document).on('click', '.aigrader-stickybar-approve', function() {
            if (!currentId) {
                return;
            }
            const id = currentId;
            const $card = $(`.aigrader-card[data-rowid="${id}"]`);
            if (!$card.find('.aigrader-status-graded').length) {
                const $g = $card.find('.aigrader-grade-btn');
                if ($g.length && !$g.prop('disabled')) {
                    gradeOne($g.data('qubaid'), $g.data('slot'), $g);
                }
                return;
            }
            const $btn = $(`.aigrader-approve-btn[data-id="${id}"]`);
            if (!$btn.length || $btn.prop('disabled')) {
                if ($btn.length) {
                    $btn[0].scrollIntoView({block: 'center', behavior: 'smooth'});
                }
                return;
            }
            approveGrade($btn.data('qubaid'), $btn.data('slot'), id).then(resp => {
                if (resp && resp.ok) {
                    goToNextAnswer();
                }
                return resp;
            }).catch(Notification.exception);
        });


        $(document).on('click', '.aigrader-answer-toggle', function() {
            // Find either .aigrader-answer or .aigrader-question (both can be truncated)
            let $txt = $(this).siblings('.aigrader-answer');
            if ($txt.length === 0) {
                $txt = $(this).siblings('.aigrader-question');
            }

            if ($txt.hasClass('aigrader-answer-truncated')) {
                $txt.removeClass('aigrader-answer-truncated')
                    .text($txt.data('full'));
                $(this).text(strings.show_less);
            } else {
                $txt.addClass('aigrader-answer-truncated');
                $(this).text(strings.show_more);
            }
        });

        // A new page size applies at once, from the first page.
        $(document).on('change', '#aigrader-perpage select', function() {
            this.form.submit();
        });

        // Enter searches every page: the queue is paged, so the live filter below only sees
        // the responses on screen.
        $(document).on('keydown', '#aigrader-search', function(e) {
            if (e.key !== 'Enter') {
                return;
            }
            e.preventDefault();
            const url = new URL(window.location.href);
            const term = $(this).val().trim();
            if (term === '') {
                url.searchParams.delete('search');
            } else {
                url.searchParams.set('search', term);
            }
            url.searchParams.delete('page');
            window.location.href = url.toString();
        });

        // Search handler - works with new card-based layout
        // Searches student name, question text, and answer content
        $(document).on('input', '#aigrader-search', function() {
            const searchTerm = $(this).val().toLowerCase().trim();
            const $cards = $('.aigrader-card');

            $cards.each(function() {
                const $card = $(this);
                const studentName = $card.data('studentname') || '';
                const questionText = $card.data('questiontext') || '';
                const answerText = $card.data('answer') || '';

                // Match against student name, question, or answer
                const matches = searchTerm === '' ||
                    studentName.indexOf(searchTerm) !== -1 ||
                    questionText.indexOf(searchTerm) !== -1 ||
                    answerText.indexOf(searchTerm) !== -1;

                if (matches) {
                    $card.removeClass('aigrader-search-hidden');
                } else {
                    $card.addClass('aigrader-search-hidden');
                }
            });

            // A group heading goes when the search leaves none of its answers.
            $('.aigrader-group').each(function() {
                const $shown = $(this).nextUntil('.aigrader-group', '.aigrader-card').not('.aigrader-search-hidden');
                $(this).toggleClass('aigrader-search-hidden', $shown.length === 0);
            });

            // Update the count after search filter is applied
            updateEssayCount();
        });

        // Document section toggle
        $(document).on('click', '#aigrader-documents-header, #aigrader-documents-toggle', function(e) {
            e.stopPropagation();
            const collapsed = $('#aigrader-documents').toggleClass('is-collapsed')
                .hasClass('is-collapsed');
            // Keep the announced state true, or a screen reader says "expanded" on a
            // panel that is shut.
            $('#aigrader-documents-toggle').attr('aria-expanded', collapsed ? 'false' : 'true');
        });

        // Document upload handler
        $(document).on('change', '#aigrader-doc-input', function() {
            const file = this.files[0];
            if (file) {
                uploadDocument(file);
                this.value = ''; // Reset input
            }
        });

        // Document delete handler
        $(document).on('click', '.aigrader-doc-delete', function(e) {
            e.stopPropagation();
            const docId = $(this).data('docid');
            deleteDocument(docId);
        });

        // Auto-resize feedback textarea as user types
        $(document).on('input', '.aigrader-feedback-edit', function() {
            this.style.height = 'auto';
            this.style.height = (this.scrollHeight + 4) + 'px';
        });

        // Approve grade handler
        $(document).on('click', '.aigrader-approve-btn', function(e) {
            e.preventDefault();
            const qubaid = $(this).data('qubaid');
            const slot = $(this).data('slot');
            const id = $(this).data('id');
            approveGrade(qubaid, slot, id);
        });

        // Toggle edit section (for pending approval feedback)
        // Feedback editing.
        //
        // The textarea is always visible and starts read-only, as the reference screens show:
        // the assessor sees exactly what the learner will receive without having to open an
        // editor, and Edit turns it into a field with explicit Save changes / Cancel.
        /**
         * Switch a response's feedback between read-only and editable.
         *
         * @param {String} id The row identifier, qubaid-slot.
         * @param {Boolean} editing True to let the assessor type, false to lock it.
         * @return {void}
         */
        function setEditing(id, editing) {
            const $ta = $('#feedback-edit-' + id);
            $ta.prop('readonly', !editing).toggleClass('is-editing', editing);
            $(`.aigrader-toggle-edit-btn[data-id="${id}"]`).prop('hidden', editing);
            $('#edit-actions-' + id).prop('hidden', !editing);
            showCommentBar(id, editing);
            if (editing) {
                $ta.data('ag-before', $ta.val());
                $ta[0].style.height = 'auto';
                $ta[0].style.height = Math.max(140, $ta[0].scrollHeight + 8) + 'px';
                $ta.trigger('focus');
            }
        }

        $(document).on('click', '.aigrader-toggle-edit-btn', function(e) {
            e.preventDefault();
            const id = $(this).data('id');
            $('#saved-pill-' + id).prop('hidden', true);
            setEditing(id, true);
        });

        $(document).on('click', '.aigrader-save-edit-btn', function(e) {
            e.preventDefault();
            const id = $(this).data('id');
            setEditing(id, false);
            refreshPreviewFromTextarea(id);
            // Nothing has reached the gradebook yet - this confirms the edit was kept, which
            // is why the wording is "Changes saved" and not "Saved".
            $('#saved-pill-' + id).prop('hidden', false);
        });

        $(document).on('click', '.aigrader-cancel-edit-btn', function(e) {
            e.preventDefault();
            const id = $(this).data('id');
            const $ta = $('#feedback-edit-' + id);
            const before = $ta.data('ag-before');
            if (before !== undefined) {
                $ta.val(before);
            }
            setEditing(id, false);
            refreshPreviewFromTextarea(id);
        });

        // Keep the preview in step with the textarea as the assessor types.
        //
        // The preview only updated when the button was pressed, so an assessor could edit
        // the feedback, not press it, and approve: the right text was saved, but the card
        // they were looking at showed the old version. What they visually approved was not
        // what the learner received. Debounced so a long edit does not re-render per key.
        let previewTimers = {};
        /**
         * Re-render the learner-facing preview from what the assessor has typed.
         *
         * @param {String} id The row identifier, qubaid-slot.
         * @return {void}
         */
        function refreshPreviewFromTextarea(id) {
            const rawText = $('#feedback-edit-' + id).val();
            $('#feedback-preview-' + id).html(
                ($('#criteria-' + id).val() || '') + formatFeedbackHtml(rawText)
            );
        }

        $(document).on('input', '.aigrader-feedback-edit', function() {
            const id = $(this).attr('id').replace(/^feedback-edit-/, '');
            clearTimeout(previewTimers[id]);
            previewTimers[id] = setTimeout(() => refreshPreviewFromTextarea(id), 400);
        });

        $(document).on('blur', '.aigrader-feedback-edit', function() {
            const id = $(this).attr('id').replace(/^feedback-edit-/, '');
            clearTimeout(previewTimers[id]);
            refreshPreviewFromTextarea(id);
        });

        // The button stays for assessors who expect it, and now does the same thing.
        $(document).on('click', '.aigrader-update-preview-btn', function(e) {
            e.preventDefault();
            refreshPreviewFromTextarea($(this).data('id'));
        });

        // Instructions section toggle
        $(document).on('click', '#aigrader-instructions-toggle', function(e) {
            e.stopPropagation();
            $('.aigrader-instructions-section').toggleClass('is-collapsed');
        });

        // Previous attempt toggle (collapsible section for multi-attempt context)
        $(document).on('click', '.aigrader-previous-toggle', function(e) {
            e.preventDefault();
            e.stopPropagation();
            const $toggle = $(this);
            const $content = $toggle.siblings('.aigrader-previous-content');
            const $chevron = $toggle.find('.aigrader-chevron');
            const isExpanded = $toggle.attr('data-expanded') === 'true';

            if (isExpanded) {
                $content.slideUp(200);
                $chevron.css('transform', 'rotate(0deg)');
                $toggle.attr('data-expanded', 'false');
            } else {
                $content.slideDown(200);
                $chevron.css('transform', 'rotate(90deg)');
                $toggle.attr('data-expanded', 'true');
            }
        });

        // Save instructions handler
        $(document).on('click', '#aigrader-save-instructions', function(e) {
            e.preventDefault();
            saveSettings();
        });

        // Language dropdown change handler - update config.language immediately (using native JS)
        $(document).on('change', '#aigrader-feedback-language', function() {
            const langSelect = document.getElementById('aigrader-feedback-language');
            config.language = langSelect ? langSelect.value : '';
            log('Language changed to:', config.language);
        });

        // Grading stats toggle
        $(document).on('click', '#aigrader-stats-toggle', function() {
            const $toggle = $(this);
            $('#aigrader-stats-content').slideToggle(200, function() {
                $toggle.attr('aria-expanded', $(this).is(':visible') ? 'true' : 'false');
            });
            $toggle.find('svg').toggleClass('aigrader-chevron-rotated');
        });
        // Enter and Space open and close it from the keyboard, as on a button.
        $(document).on('keydown', '#aigrader-stats-toggle', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                $(this).trigger('click');
            }
        });

        // Grading stats apply filters
        $(document).on('click', '#aigrader-stats-apply', function() {
            loadGradingStats();
        });
    }

    /**
     * Load the grading statistics shown in the report header.
     *
     * Load grading stats for the stats box
     * @return {void}
     */
    function loadGradingStats() {
        var courseid = $('#aigrader-filter-course').val() || 0;
        var graderid = $('#aigrader-filter-grader').val() || 0;
        var datefrom = $('#aigrader-filter-datefrom').val();
        var dateto = $('#aigrader-filter-dateto').val();

        $.post(config.ajaxurl, {
            action: 'gradingstats',
            cmid: config.cmid,
            sesskey: config.sesskey,
            courseid: courseid,
            graderid: graderid,
            datefrom: datefrom ? Math.floor(new Date(datefrom).getTime() / 1000) : 0,
            dateto: dateto ? Math.floor(new Date(dateto + 'T23:59:59').getTime() / 1000) : 0
        }, null, 'json')
        .done(function(resp) {
            if (!resp.ok) {
                // Previously this branch did nothing at all, so a server-side failure left
                // every figure on its placeholder with no indication that anything was wrong.
                log('Grading stats request returned an error:', resp.message || resp.error_code || resp);
                return;
            }
            if (resp.ok) {
                // Each figure falls back rather than being concatenated as it arrives. The
                // average was `resp.avgSecondsPerEssay + 's'`, which printed "undefineds"
                // in the statistics box on any ok response that carried no figures - the
                // line below it already guarded against exactly that.
                $('#aigrader-stat-essays').text(resp.totalEssays !== undefined ? resp.totalEssays : 0);
                $('#aigrader-stat-time').text(resp.totalTimeFormatted || '0:00:00');
                $('#aigrader-stat-avg').text(
                    resp.avgSecondsPerEssay !== undefined ? resp.avgSecondsPerEssay + 's' : '0s'
                );
                $('#aigrader-stat-student-time').text(resp.totalStudentTimeFormatted || '0:00:00');

                // Populate the filter dropdowns, once.
                //
                // Built through the DOM rather than by concatenating HTML. A course
                // shortname or a grader's own name can contain the characters that end an
                // attribute or open a tag, and this panel shows one assessor's name to
                // every other assessor, so concatenation here was a stored-XSS route.
                // .text() and .val() escape for the position they write into; escapeHtml()
                // would not have, because it leaves quotes alone.
                if ($('#aigrader-filter-course option').length <= 1 && resp.filterOptions) {
                    resp.filterOptions.courses.forEach(function(c) {
                        $('#aigrader-filter-course').append(
                            $('<option>').val(c.id).text(c.shortname)
                        );
                    });
                    resp.filterOptions.graders.forEach(function(g) {
                        $('#aigrader-filter-grader').append(
                            $('<option>').val(g.id).text(g.name)
                        );
                    });
                }

                // Populate the graders table.
                var tbody = $('#aigrader-stats-tbody');
                tbody.empty();
                if (!resp.graders || resp.graders.length === 0) {
                    tbody.append(
                        $('<tr>').append(
                            $('<td>')
                                .attr('colspan', 4)
                                .addClass('aigrader-stats-empty')
                                .text(strings.no_grading_data)
                        )
                    );
                } else {
                    resp.graders.forEach(function(g) {
                        tbody.append(
                            $('<tr>')
                                .append($('<td>').text(g.name))
                                .append($('<td>').text(g.essays))
                                .append($('<td>').text(g.timeFormatted))
                                .append($('<td>').text(g.avgSecondsPerEssay + 's'))
                        );
                    });
                }
            }
        })
        .fail(function() {
            log('Failed to load grading stats');
        });
    }

    return {
        init: function(cfg) {
            config = cfg || {};

            log('Raw config received:', JSON.stringify(config));

            // If config is not an object (AMD passing issue), try to recover
            if (typeof config !== 'object' || config === null) {
                config = {};
            }

            // Try to get ajaxurl from multiple sources
            if (!config.ajaxurl) {
                var container = document.getElementById('aigrader-root');
                if (container && container.dataset.ajaxurl) {
                    // Source 1: a data attribute on the container.
                    config.ajaxurl = container.dataset.ajaxurl;
                    log('Got ajaxurl from data attribute:', config.ajaxurl);
                } else if (typeof M !== 'undefined' && M.cfg && M.cfg.wwwroot) {
                    // Source 2: M.cfg.wwwroot, which is right for a Moodle in a subdirectory too.
                    config.ajaxurl = M.cfg.wwwroot + '/mod/quiz/report/aigrader/ajax.php';
                    log('Built ajaxurl from M.cfg.wwwroot:', config.ajaxurl);
                } else {
                    // Source 3: the current page's origin, the last resort.
                    config.ajaxurl = window.location.origin + '/mod/quiz/report/aigrader/ajax.php';
                    log('Built ajaxurl from origin:', config.ajaxurl);
                }
            }

            // Get other config from data attributes if missing
            if (!config.cmid) {
                var cmidMatch = window.location.search.match(/id=(\d+)/);
                if (cmidMatch) {
                    config.cmid = cmidMatch[1];
                }
            }
            if (!config.sesskey && typeof M !== 'undefined' && M.cfg) {
                config.sesskey = M.cfg.sesskey;
            }

            log('Final config:', JSON.stringify(config));

            loadStrings()
                .then(() => {
                    fetchCredits();
                    loadGradingStats();
                    loadDocuments();
                    loadSettings();
                    registerHandlers();
                    restoreSuggestions();
                    updateEssayCount();
                    updateApproveAllCount();

                    return true;
                })
                .catch(Notification.exception);
        }
    };
});
