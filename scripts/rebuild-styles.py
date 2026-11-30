#!/usr/bin/env python3
"""Rebuild quiz_aigrader styles.css from the pristine 5.0.6 sheet, reproducibly."""
import pathlib, subprocess, sys

SRC = pathlib.Path('/tmp/claude-0/-home-claude/10f08ebb-1fba-567a-98ac-fdd1b2a81a5a/scratchpad/v506/aigrader/styles.css')
DST = pathlib.Path(sys.argv[1])
s = SRC.read_text(encoding='utf-8')

# 1. Map the plugin's own token names onto MDS, and give the container a canvas.
old = """    --ag-ink: #202124;
    --ag-ink-2: #5f6368;
    --ag-ink-3: #80868b;
    --ag-line: #e3e8ef;
    --ag-line-strong: #d2d9e3;
    --ag-surface: #fff;
    --ag-surface-2: #f8f9fa;
    --ag-surface-3: #f1f3f5;

    --ag-blue: #1a73e8;
    --ag-blue-dark: #1765cc;
    --ag-blue-soft: #e8f0fe;
    --ag-blue-border: #c6dafc;

    --ag-green: #21a44a;
    --ag-green-dark: #1b8c3f;
    --ag-green-soft: #e8f7ee;
    --ag-green-border: #b7e3c7;
    --ag-green-ink: #1a7f3c;

    --ag-amber: #e8710a;
    --ag-amber-soft: #fdf3e7;
    --ag-amber-border: #f6d9b0;
    --ag-amber-ink: #8a4b06;

    --ag-red: #d93025;
    --ag-red-soft: #fdecea;
    --ag-red-border: #f5c2bd;
    --ag-red-ink: #a52318;

    --ag-purple: #6b4fd8;
    --ag-teal: #0f9b8e;

    --ag-radius: 8px;
    --ag-radius-lg: 12px;
    --ag-radius-pill: 999px;
    --ag-shadow: 0 1px 2px rgba(32, 33, 36, 0.06);

    color: var(--ag-ink);
    font-size: 15px;
    line-height: 1.6;
}"""
new = """    /* The plugin's own names, mapped onto the Moodle Design System tokens declared
       in the generated layer above. Every rule below uses these names, so the palette
       is decided here and nowhere else, and a site that loads MDS itself gets the same
       values from its own stylesheet. */
    --ag-ink: var(--mds-text-default);
    --ag-ink-2: var(--mds-text-subtle);
    --ag-ink-3: var(--mds-text-muted);
    --ag-line: var(--mds-border-default);
    --ag-line-strong: var(--mds-color-gray-400);
    --ag-surface: var(--mds-bg-surface-default);
    --ag-surface-2: var(--mds-bg-surface-subtle);
    --ag-surface-3: var(--mds-bg-surface-strong);

    --ag-blue: var(--mds-color-blue-500);
    --ag-blue-dark: var(--mds-color-blue-600);
    --ag-blue-soft: var(--mds-bg-feedback-primary-light);
    --ag-blue-border: var(--mds-border-feedback-primary);

    --ag-green: var(--mds-color-green-500);
    --ag-green-dark: var(--mds-color-green-600);
    --ag-green-soft: var(--mds-bg-feedback-success-light);
    --ag-green-border: var(--mds-border-feedback-success);
    --ag-green-ink: var(--mds-text-feedback-success);

    --ag-amber: var(--mds-color-yellow-600);
    --ag-amber-soft: var(--mds-bg-feedback-warning-light);
    --ag-amber-border: var(--mds-border-feedback-warning);
    --ag-amber-ink: var(--mds-text-feedback-warning);

    --ag-red: var(--mds-color-red-500);
    --ag-red-soft: var(--mds-bg-feedback-danger-light);
    --ag-red-border: var(--mds-border-feedback-danger);
    --ag-red-ink: var(--mds-text-feedback-danger);

    --ag-purple: var(--mds-color-purple-500);
    --ag-teal: var(--mds-color-cyan-500);

    --ag-radius: var(--mds-border-radius-md);
    --ag-radius-lg: var(--mds-border-radius-lg);
    --ag-radius-pill: var(--mds-border-radius-pill);
    --ag-shadow: 0 1px 2px rgba(29, 33, 37, 0.06);

    color: var(--ag-ink);
    font-family: var(--mds-font-family-base);
    font-size: 16px;
    line-height: 1.5;

    /* The plugin paints its own canvas rather than borrowing the theme's. Dark ink with
       no surface behind it left the title, subtitle, notices and footer as dark text over
       a dark Moodle theme, where they disappeared. */
    background: var(--ag-surface);
}"""
assert old in s, "token block not found in the pristine sheet"
s = s.replace(old, new, 1)

# 1b. Hand off the standard controls to the Moodle Design System.
#
# The plugin painted its own buttons: colour, border, radius, padding, hover, focus and
# disabled states. MDS has a Button, so the plugin must not have one of its own (MDS:
# never invent a component MDS already has). These rules are removed and the markup
# carries .mds-btn .btn .btn-{variant} .mds-btn--size-{sm|md} instead.
import re as _re
_handover = {
    'Button': r'\.(?:aigrader|ag)-btn',
    'Badge': r'\.(?:aigrader-critcheck-pill|aigrader-count-badge|ag-eg-badge)',
    'Input': r'\.(?:aigrader-search-input|aigrader-filter-control|aigrader-date-filter-input)',
    'Select': r'\.(?:aigrader-language-select|aigrader-filter-select|aigrader-group-select)',
    'Textarea': r'\.(?:aigrader-instructions-textarea|aigrader-feedback-edit)',
}
for _name, _pat in _handover.items():
    _rx = _re.compile(r'(?m)^\.aigrader-container[^{}]*' + _pat + r'[^{}]*\{[^}]*\}\n?')
    _n = len(_rx.findall(s))
    s = _rx.sub('', s)
    print(f"  handed {_n} rules to the MDS {_name}")

# 2. Generate and prepend the real MDS layer, once.
subprocess.run([sys.executable, '-I', '/home/claude/scripts/build-mds.py', '/tmp/mds-layer.css'], check=True)
layer = pathlib.Path('/tmp/mds-layer.css').read_text(encoding='utf-8')
anchor = '.aigrader-container,\n.aigrader-root,\n.aigrader-report-container {'
i = s.index(anchor)
s = s[:i] + layer + '\n\n' + s[i:]

# 3. The plugin's own additions for 5.0.7, all token-driven, no forced overrides.
s = s.rstrip() + '\n' + pathlib.Path('/home/claude/scripts/mds-premium.css').read_text(encoding='utf-8')
s = s.rstrip() + '\n' + pathlib.Path('/home/claude/scripts/aigrader-507.css').read_text(encoding='utf-8')
DST.write_text(s, encoding='utf-8')
print(f"  rebuilt {DST} ({len(s)} bytes), braces balanced: {s.count('{') == s.count('}')}")

# 4. Make it pass Moodle's own stylelint rules: the design system indents with two spaces
#    and inlines its icons as data URLs, and plugin CI rejects both. Without this step no
#    release ZIP is ever built, so it belongs in the build rather than in a tidy-up.
subprocess.run([sys.executable, '-I', str(pathlib.Path(__file__).with_name('cssfix.py')),
                str(DST.parent)], check=True)
