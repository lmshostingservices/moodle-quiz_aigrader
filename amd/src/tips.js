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
 * Show the Moodle Design System tooltip beside each marking criteria state.
 *
 * MDS positions its tooltip bubble with Floating UI from React. The plugin is server
 * rendered, so the same markup and the same classes are used and only the positioning is
 * supplied here: the bubble is placed above its trigger, flipped below when there is no
 * room, and revealed by the data-positioned attribute the component's own CSS waits for.
 *
 * The bubble never carries anything that is not also written in the row's notes. A phone
 * has no hover, so a tooltip that held the only copy of an explanation would simply hide
 * it from whoever is marking on a train.
 *
 * @module     quiz_aigrader/tips
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([], function() {
    const GAP = 8;
    let open = null;

    /**
     * Put the bubble above its trigger, or below when the top of the window is in the way.
     *
     * @param {HTMLElement} trigger
     * @param {HTMLElement} bubble
     */
    function place(trigger, bubble) {
        bubble.style.position = 'fixed';
        bubble.style.left = '0px';
        bubble.style.top = '0px';
        bubble.setAttribute('data-positioned', '');

        const t = trigger.getBoundingClientRect();
        const b = bubble.getBoundingClientRect();
        let left = t.left + (t.width / 2) - (b.width / 2);
        left = Math.max(GAP, Math.min(left, window.innerWidth - b.width - GAP));

        let top = t.top - b.height - GAP;
        if (top < GAP) {
            top = t.bottom + GAP;
        }
        bubble.style.left = Math.round(left) + 'px';
        bubble.style.top = Math.round(top) + 'px';
    }

    /**
     * Hide whichever bubble is showing.
     */
    function hide() {
        if (!open) {
            return;
        }
        open.removeAttribute('data-positioned');
        open.style.position = '';
        open.style.left = '';
        open.style.top = '';
        open = null;
    }

    /**
     * Show the bubble belonging to one trigger.
     *
     * @param {HTMLElement} trigger
     */
    function show(trigger) {
        const bubble = document.getElementById(trigger.getAttribute('aria-describedby'));
        if (!bubble) {
            return;
        }
        if (open && open !== bubble) {
            hide();
        }
        open = bubble;
        place(trigger, bubble);
    }

    return {
        init: function() {
            const trigger = e => e.target.closest('[data-aigtip]');

            document.addEventListener('mouseover', e => {
                const t = trigger(e);
                if (t) {
                    show(t);
                }
            });
            document.addEventListener('mouseout', e => {
                const t = trigger(e);
                if (t && !t.matches(':focus')) {
                    hide();
                }
            });
            document.addEventListener('focusin', e => {
                const t = trigger(e);
                if (t) {
                    show(t);
                } else {
                    hide();
                }
            });
            document.addEventListener('click', e => {
                // A touch screen has no hover, so a tap opens it and a second tap closes it.
                const t = trigger(e);
                if (t) {
                    e.preventDefault();
                    const bubble = document.getElementById(t.getAttribute('aria-describedby'));
                    if (open === bubble) {
                        hide();
                    } else {
                        show(t);
                    }
                }
            });
            document.addEventListener('keydown', e => {
                if (e.key === 'Escape') {
                    hide();
                }
            });
            window.addEventListener('scroll', hide, true);
            window.addEventListener('resize', hide);
        }
    };
});
