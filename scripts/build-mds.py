#!/usr/bin/env python3
"""Build the plugin's MDS layer from the real @moodlehq/design-system package.

Tokens are rescoped from :root to the plugin's own containers and every component
rule is prefixed with the plugin container, so nothing here can reach Moodle's own
chrome. Nested at-rules (@media, @supports) are walked, not split on braces.
Regenerate by re-running this against a newer package.
"""
import json, re, sys, pathlib

PKG = pathlib.Path('/home/claude/mds/package')
SCOPES = '.aigrader-container,\n.aigrader-root,\n.aigrader-report-container'
PREFIX = '.aigrader-container '

def split_blocks(css: str):
    """Yield (prelude, body_or_None) honouring nesting and strings."""
    i, n, depth, start = 0, len(css), 0, 0
    while i < n:
        c = css[i]
        if c in '"\'':
            q = c; i += 1
            while i < n and css[i] != q:
                i += 2 if css[i] == '\\' else 1
        elif c == '/' and css[i:i+2] == '/*':
            j = css.find('*/', i)
            i = (j + 1) if j != -1 else n
        elif c == '{':
            if depth == 0:
                prelude = css[start:i]
                j, d = i, 0
                while j < n:
                    if css[j] == '{':
                        d += 1
                    elif css[j] == '}':
                        d -= 1
                        if d == 0:
                            break
                    j += 1
                yield prelude, css[i+1:j]
                i, start = j + 1, j + 1
                continue
        i += 1
    tail = css[start:].strip()
    if tail:
        yield tail, None

def prefix_selectors(sel: str) -> str:
    """Prefix each selector, keeping any comments in the prelude ahead of the rule."""
    comments = re.findall(r'/\*.*?\*/', sel, re.S)
    sel = re.sub(r'/\*.*?\*/', ' ', sel, flags=re.S)
    parts = []
    for s in sel.split(','):
        s = ' '.join(s.split())
        if not s or s.startswith(PREFIX):
            parts.append(s)
        else:
            parts.append(PREFIX + s)
    lead = ('\n'.join(comments) + '\n') if comments else ''
    return lead + ',\n'.join(p for p in parts if p)

def transform(css: str) -> str:
    out = []
    for prelude, body in split_blocks(css):
        p = prelude.strip()
        if body is None:
            out.append(p)
            continue
        if p.startswith('@'):
            # Walk inside conditional at-rules; leave @keyframes/@font-face alone.
            if re.match(r'@(media|supports|layer|container)\b', p):
                out.append(p + ' {\n' + transform(body) + '\n}')
            else:
                out.append(p + ' {' + body + '}')
        else:
            out.append(prefix_selectors(p) + ' {' + body + '}')
    return '\n\n'.join(out)

def rescope_tokens(css: str) -> str:
    return css.replace(':root {', SCOPES + ' {', 1)

ver = json.load(open(PKG / 'package.json'))['version']
parts = [
    f"""/* ---------------------------------------------------------------
   Moodle Design System {ver}, as shipped by @moodlehq/design-system.

   Generated, not written by hand: scripts/build-mds.py rescopes the package's
   own token file from :root to this plugin's containers and prefixes every
   component rule with .aigrader-container, so none of it can reach Moodle's
   chrome. Moodle core does not load MDS yet; when it does, a site that loads
   the real stylesheet overrides these with identical values.

   Do not edit below by hand. Regenerate from a newer package instead.
   --------------------------------------------------------------- */
""",
    "/* Tokens */",
    rescope_tokens((PKG / 'dist/tokens/css/light.css').read_text()),
]
def rules_matching(css: str, needle: str) -> str:
    """Pull whole top-level rules whose selector mentions `needle`."""
    out = []
    for prelude, body in split_blocks(css):
        if body is None:
            continue
        p = prelude.strip()
        if p.startswith('@'):
            if re.match(r'@(media|supports|layer|container)\b', p):
                inner = rules_matching(body, needle)
                if inner.strip():
                    out.append(p + ' {\n' + inner + '\n}')
            continue
        if needle in p:
            out.append(prefix_selectors(p) + ' {' + body + '}')
    return '\n\n'.join(out)

for comp in ['alert', 'button', 'badge', 'input', 'textarea', 'select', 'link',
             'close-button', 'tooltip', 'avatar', 'progress-bar', 'checkbox', 'switch', 'radio']:
    css = PKG / 'dist/components' / comp / 'index.css'
    if css.exists():
        parts.append(f"/* Component: {comp} */")
        parts.append(transform(css.read_text()))

# The base Input is only in the full bundle, not in components/input/index.css,
# which carries the SearchInput composition hooks alone.
bundle = (PKG / 'dist/index.css').read_text()
parts.append("/* Component: input (base rules, from the full bundle) */")
parts.append(rules_matching(bundle, '.mds-input'))

out = '\n\n'.join(parts) + '\n'
pathlib.Path(sys.argv[1]).write_text(out)
print(f"  wrote {len(out)} bytes of MDS {ver}")
