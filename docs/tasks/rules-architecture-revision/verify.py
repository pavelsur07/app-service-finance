#!/usr/bin/env python3
"""Prove the regroup lost nothing: compare content lines old vs new as multisets."""
import re, sys
from collections import Counter
old = open(sys.argv[1], encoding='utf-8').read().split('\n')
new = open(sys.argv[2], encoding='utf-8').read().split('\n')
chg = open(sys.argv[3], encoding='utf-8').read().split('\n')
header = open(sys.argv[4], encoding='utf-8').read().split('\n')

def norm(lines):
    out, code = [], False
    for l in lines:
        if l.lstrip().startswith('```'):
            code = not code
        if not code:
            if l.strip() in ('', '---'):
                continue
            m = re.match(r'^#{2,6} (.+)$', l)
            if m:
                out.append('H:' + m.group(1).strip()); continue
        out.append(l)
    return out

# old: cut the changelog section out
a = next(i for i, l in enumerate(old) if l == '## Changelog')
b = next(i for i in range(a + 1, len(old)) if old[i].startswith('## '))
old_changelog = [l for l in old[a + 1:b] if l.strip() not in ('', '---')]
old_rest = old[:a] + old[b:]
o = Counter(norm(old_rest))
n = Counter(norm(new))
only_old = o - n
only_new = n - o
print('lines only in OLD (%d):' % sum(only_old.values()))
for l, c in sorted(only_old.items()): print('  -', c, l[:150])
print('lines only in NEW (%d):' % sum(only_new.values()))
for l, c in sorted(only_new.items()): print('  +', c, l[:150])
new_changelog = [l for l in chg if l.strip() not in ('', '---')]
missing = Counter(old_changelog) - Counter(new_changelog)
print('changelog rows old/new: %d/%d, lost: %d' % (len(old_changelog), len(new_changelog), sum(missing.values())))
