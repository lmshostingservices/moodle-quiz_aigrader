#!/usr/bin/env python3
"""
Make the built stylesheet pass Moodle's own stylelint rules.

The Moodle Design System ships its icons as data URLs inside the component CSS, and indents
with two spaces. Moodle's plugin CI rejects both: a stylesheet may not carry a data URL, and
it must indent with four. A plugin that fails that check never gets a release ZIP built, so
this runs as the last step of the stylesheet build rather than as a tidy-up afterwards.

Each data URL is written out as a real SVG in the plugin's pix folder and referenced with the
[[pix:...]] placeholder Moodle rewrites at serve time, which is how core does it. Nothing about
how the page looks changes.

    python3 cssfix.py <plugin dir>
"""

import os
import re
import sys
import hashlib
from urllib.parse import unquote

PLUGIN = sys.argv[1] if len(sys.argv) > 1 else '/tmp/merge'
COMPONENT = 'quiz_aigrader'
CSS = os.path.join(PLUGIN, 'styles.css')
PIX = os.path.join(PLUGIN, 'pix')

DATA_URL = re.compile(r"""url\(\s*(['"]?)data:image/svg\+xml,(.*?)\1\s*\)""", re.S)


def name_for(svg, seen):
    """A short, stable, readable name for one icon."""
    m = re.search(r'width="(\d+)"[^>]*height="(\d+)"', svg)
    size = f"{m.group(1)}x{m.group(2)}" if m else 'icon'
    h = hashlib.sha1(svg.encode()).hexdigest()[:6]
    base = f"mds-{size}-{h}"
    n = base
    i = 2
    while n in seen and seen[n] != svg:
        n = f"{base}-{i}"
        i += 1
    return n


def extract_icons(css):
    os.makedirs(PIX, exist_ok=True)
    seen = {}

    def repl(m):
        svg = unquote(m.group(2))
        if not svg.lstrip().startswith('<svg'):
            return m.group(0)
        name = name_for(svg, seen)
        seen[name] = svg
        with open(os.path.join(PIX, name + '.svg'), 'w') as f:
            f.write(svg if svg.endswith('\n') else svg + '\n')
        return f"url([[pix:{COMPONENT}|{name}]])"

    css = DATA_URL.sub(repl, css)
    return css, len(seen)


def reindent(css):
    """Two spaces per level to four, leaving comment bodies alone."""
    out = []
    incomment = False
    for line in css.split('\n'):
        stripped = line.lstrip(' ')
        lead = len(line) - len(stripped)
        if not incomment and not stripped.startswith('*'):
            line = (' ' * (lead * 2)) + stripped
        if '/*' in line and '*/' not in line.split('/*', 1)[1]:
            incomment = True
        if incomment and '*/' in line:
            incomment = False
        out.append(line.rstrip())
    return '\n'.join(out)


def main():
    css = open(CSS).read()
    before = css.count('data:')
    css, icons = extract_icons(css)
    css = reindent(css)
    # No run of blank lines longer than one, which is the rule Moodle sets.
    css = re.sub(r'\n{3,}', '\n\n', css)
    if not css.endswith('\n'):
        css += '\n'
    open(CSS, 'w').write(css)
    print(f"{before} data URLs -> {icons} files in pix/, indentation doubled, "
          f"{len(css.splitlines())} lines")


if __name__ == '__main__':
    main()
