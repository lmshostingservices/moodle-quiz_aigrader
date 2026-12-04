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
 * Moodle Design System markup.
 *
 * The design system styles its form controls through the component's whole anatomy -
 * `.mds-select .mds-select-field-wrapper .mds-select-field`, not the field alone - so a
 * field given only its own class gets none of the styling. These helpers emit the
 * structure the component CSS expects, so the plugin uses the real components rather
 * than its own imitations of them.
 *
 * Markup follows @moodlehq/design-system 5.6.0. The component CSS is generated into
 * styles.css by scripts/build-mds.py; regenerate both together.
 *
 * @package    quiz_aigrader
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mds {
    /**
     * A select, with its label.
     *
     * @param string $id Field id, used by the label's "for".
     * @param string $label Visible label.
     * @param array $options value => visible text.
     * @param string $selected The value to pre-select.
     * @param array $attrs Extra attributes for the select element.
     * @param bool $hidelabel Keep the label for screen readers only.
     * @return string
     */
    public static function select(
        string $id,
        string $label,
        array $options,
        string $selected = '',
        array $attrs = [],
        bool $hidelabel = false
    ): string {
        $field = \html_writer::start_tag('select', array_merge($attrs, [
            'id' => $id,
            'class' => trim('mds-select-field ' . ($attrs['class'] ?? '')),
        ]));
        foreach ($options as $value => $text) {
            $opt = ['value' => $value];
            if ((string)$value === $selected) {
                $opt['selected'] = 'selected';
            }
            $field .= \html_writer::tag('option', $text, $opt);
        }
        $field .= \html_writer::end_tag('select');

        return \html_writer::div(
            \html_writer::div(
                \html_writer::tag('label', $label, [
                    'class' => 'mds-select-label' . ($hidelabel ? ' aigrader-sr-only' : ''),
                    'for' => $id,
                ]),
                'mds-select-label-row'
            )
            . \html_writer::div($field, 'mds-select-field-wrapper'),
            'mds-select'
        );
    }

    /**
     * A textarea, with its label.
     *
     * @param string $id Field id.
     * @param string $label Visible label.
     * @param array $attrs Extra attributes for the textarea element.
     * @param bool $hidelabel Keep the label for screen readers only.
     * @return string
     */
    public static function textarea(
        string $id,
        string $label,
        array $attrs = [],
        bool $hidelabel = false
    ): string {
        $field = \html_writer::tag('textarea', '', array_merge($attrs, [
            'id' => $id,
            'class' => trim('mds-textarea-field ' . ($attrs['class'] ?? '')),
        ]));

        return \html_writer::div(
            \html_writer::div(
                \html_writer::tag('label', $label, [
                    'class' => 'mds-textarea-label' . ($hidelabel ? ' aigrader-sr-only' : ''),
                    'for' => $id,
                ]),
                'mds-textarea-label-row'
            )
            . \html_writer::div($field, 'mds-textarea-field-wrapper'),
            'mds-textarea'
        );
    }

    /**
     * A text or date input, with its label.
     *
     * @param string $id Field id.
     * @param string $label Visible label.
     * @param array $attrs Extra attributes for the input element.
     * @param bool $hidelabel Keep the label for screen readers only.
     * @param bool $search Compose it as a search input.
     * @return string
     */
    public static function input(
        string $id,
        string $label,
        array $attrs = [],
        bool $hidelabel = false,
        bool $search = false
    ): string {
        $field = \html_writer::empty_tag('input', array_merge(['type' => 'text'], $attrs, [
            'id' => $id,
            'class' => trim('mds-input-field ' . ($attrs['class'] ?? '')),
        ]));

        return \html_writer::div(
            \html_writer::div(
                \html_writer::tag('label', $label, [
                    'class' => 'mds-input-label' . ($hidelabel ? ' aigrader-sr-only' : ''),
                    'for' => $id,
                ]),
                'mds-input-label-row'
            )
            . \html_writer::div($field, 'mds-input-field-wrapper'),
            'mds-input' . ($search ? ' mds-search-input' : '')
        );
    }

    /**
     * An alert.
     *
     * @param string $type info, success, warning or danger.
     * @param string $title Optional heading; empty for a message on its own.
     * @param string $message The message, already escaped or plain text.
     * @param array $action Optional ['url' => moodle_url|string, 'label' => string].
     * @return string
     */
    public static function alert(
        string $type,
        string $title,
        string $message,
        array $action = []
    ): string {
        $types = ['info', 'success', 'warning', 'danger'];
        $type = in_array($type, $types, true) ? $type : 'info';
        // Danger and warning interrupt; success and info are polite.
        $role = in_array($type, ['danger', 'warning'], true) ? 'alert' : 'status';

        $text = ($title !== '' ? \html_writer::tag('p', $title, ['class' => 'mds-alert-title']) : '')
            . \html_writer::tag('p', $message, ['class' => 'mds-alert-message']);

        $content = \html_writer::div($text, 'mds-alert-text');
        if ($action) {
            $content .= \html_writer::div(
                \html_writer::link($action['url'], $action['label'], ['class' => 'mds-link']),
                'mds-alert-actions'
            );
        }

        return \html_writer::div(
            \html_writer::div(
                \html_writer::span('', 'mds-alert-icon'),
                'mds-alert-icon-wrap'
            )
            . \html_writer::div($content, 'mds-alert-content'),
            'mds-alert mds-alert--' . $type . ($title === '' ? ' mds-alert--no-title' : ''),
            ['role' => $role]
        );
    }

    /**
     * A checkbox, with its visible label.
     *
     * @param string $id Field id.
     * @param string $name Form field name.
     * @param string $label Visible label; never starts with "Select" or "Choose".
     * @param bool $checked Whether it starts ticked.
     * @param array $attrs Extra attributes for the input element.
     * @return string
     */
    public static function checkbox(
        string $id,
        string $name,
        string $label,
        bool $checked = false,
        array $attrs = []
    ): string {
        $input = \html_writer::empty_tag('input', array_merge($attrs, [
            'type' => 'checkbox',
            'id' => $id,
            'name' => $name,
            'value' => $attrs['value'] ?? '1',
            'class' => trim('mds-checkbox-input form-check-input ' . ($attrs['class'] ?? '')),
        ] + ($checked ? ['checked' => 'checked'] : [])));

        return \html_writer::div(
            \html_writer::div($input, 'mds-checkbox-input-wrapper')
            . \html_writer::tag('label', $label, [
                'class' => 'mds-checkbox-label',
                'for' => $id,
            ]),
            'mds-checkbox form-check'
        );
    }

    /**
     * A badge.
     *
     * @param string $text The label; short, no punctuation.
     * @param string $variant primary, secondary, success, warning, danger or info.
     * @param bool $pill Fully rounded.
     * @param bool $subtle The quieter fill.
     * @param string $extra Extra classes the plugin hooks onto.
     * @return string
     */
    /**
     * A badge with an information control beside it, explained by an MDS Tooltip.
     *
     * The tooltip is a convenience, never the only place the explanation lives: it cannot
     * be hovered on a phone, so the full wording stays in the row's notes. The control is a
     * real button with its own name, so it is reachable from the keyboard and announced as
     * what it does rather than as "button".
     *
     * @param string $badge The badge markup, already built.
     * @param string $tip The one-sentence explanation.
     * @param string $label The control's accessible name.
     * @return string
     */
    public static function explained(string $badge, string $tip, string $label): string {
        $icon = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor"'
            . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/>'
            . '<line x1="12" y1="8" x2="12.01" y2="8"/></svg>';
        $id = 'aigtip-' . substr(sha1($tip . $badge), 0, 8);

        $trigger = \html_writer::tag('button', $icon, [
            'type' => 'button',
            'class' => 'mds-btn btn btn-ghost mds-btn--size-sm aigrader-tip-trigger',
            'aria-label' => $label,
            'aria-describedby' => $id,
            'data-aigtip' => '1',
        ]);
        $bubble = \html_writer::div(
            \html_writer::div(
                \html_writer::span($tip, 'mds-tooltip__text'),
                'mds-tooltip__content'
            ),
            'mds-tooltip__bubble mds-tooltip__bubble--light aigrader-tip-bubble',
            ['id' => $id, 'role' => 'tooltip']
        );

        return \html_writer::span($badge . $trigger . $bubble, 'mds-tooltip aigrader-tip');
    }

    /**
     * Map an Essay Guard level onto the MDS Badge variant that carries the same meaning.
     *
     * @param string $level The level reported by the Essay Guard plugin.
     * @return string The MDS Badge variant class.
     */
    public static function eg_variant(string $level): string {
        $map = [
            'high' => 'mds-badge--danger',
            'medium' => 'mds-badge--warning',
            'low' => 'mds-badge--success',
        ];
        return $map[$level] ?? 'mds-badge--secondary';
    }

    /**
     * A Moodle Design System badge.
     *
     * @param string $text The badge's text, escaped here.
     * @param string $variant success, warning, danger, info or secondary.
     * @param bool $pill Whether to draw it as a pill rather than a rectangle.
     * @param bool $subtle Whether to use the quieter fill.
     * @param string $extra Extra classes for the plugin's own styling.
     * @return string
     */
    public static function badge(
        string $text,
        string $variant = 'secondary',
        bool $pill = true,
        bool $subtle = false,
        string $extra = ''
    ): string {
        $classes = 'mds-badge mds-badge--' . $variant
            . ($pill ? ' mds-badge--pill' : '')
            . ($subtle ? ' mds-badge--subtle' : '')
            . ($extra !== '' ? ' ' . $extra : '');
        return \html_writer::span($text, $classes);
    }
}
