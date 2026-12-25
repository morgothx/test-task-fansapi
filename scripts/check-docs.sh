#!/usr/bin/env bash
# Compares what the README says with the stored evidence and the repository, and prints one line per check:
#   ok          the figure or name was found where it should be
#   FAIL        it was not (the script then exits 1)
#   not checked the script cannot verify it (shown, never counted as ok)
# Run from the repository root: scripts/check-docs.sh
set -euo pipefail
cd "$(dirname "$0")/.."

commands=$(docker compose exec -T app php artisan list --raw 2>/dev/null | awk '{print $1}' || true)

python3 - "$commands" <<'PY'
import re, sys, os, glob

commands = set(sys.argv[1].split())
main = open('README.md', encoding='utf8').read()
# The README is short; what it moved to docs/ still has to match the evidence, so the checks read all of it.
readme = main + ''.join(open(f, encoding='utf8').read() for f in sorted(glob.glob('docs/*.md')))
setup = open('SETUP_INSTRUCTIONS.md', encoding='utf8').read() if os.path.exists('SETUP_INSTRUCTIONS.md') else ''
ev = 'docs/evidence/'
failures = 0

def check(name, ok, detail=''):
    global failures
    print(('ok          ' if ok else 'FAIL        ') + name + (f'  [{detail}]' if detail and not ok else ''))
    failures += 0 if ok else 1

def note(name):
    print('not checked ' + name)

# 1. test count -----------------------------------------------------------------------------------------------
tests = open(ev + 'tests-latest.txt').read()
m = re.findall(r'Tests:\s+(\d+) passed', tests)
check('tests-latest.txt has a passing run', bool(m))
if m:
    check(f'README states {m[-1]} passed tests', f'{m[-1]} passed' in readme, f'expected "{m[-1]} passed"')

# 1b. SETUP_INSTRUCTIONS.md: the test count, the commands and the files it names, balanced code fences -----------------------
check('SETUP_INSTRUCTIONS.md exists', bool(setup))
if m and setup:
    check(f'SETUP_INSTRUCTIONS.md states {m[-1]} passed tests', f'Tests: {m[-1]} passed' in setup, f'expected "Tests: {m[-1]} passed"')
check('SETUP_INSTRUCTIONS.md code fences are closed', setup.count('```') % 2 == 0, f'{setup.count(chr(96) * 3)} fences')
_mk = set(re.findall(r'^([A-Za-z0-9_-]+):', open('Makefile').read(), re.M))
for t in sorted(set(re.findall(r'^make ([a-z-]+)', setup, re.M))):
    check(f'SETUP_INSTRUCTIONS.md: make target {t} exists', t in _mk)
for cmd in sorted(set(re.findall(r'php artisan ([a-z]+:[a-z-]+)', setup))):
    check(f'SETUP_INSTRUCTIONS.md: artisan command {cmd} exists', cmd in commands if commands else False, 'command list not available (is the stack running?)' if not commands else '')
for sc in sorted(set(re.findall(r'scripts/([A-Za-z0-9_.-]+\.sh)', setup))):
    check(f'SETUP_INSTRUCTIONS.md: script scripts/{sc} exists', os.path.exists('scripts/' + sc))
for n in sorted(set(re.findall(r'`((?:docs/)?[A-Za-z0-9_/-]+\.(?:md|txt|json))`', setup))):
    check(f'SETUP_INSTRUCTIONS.md: file {n} exists', os.path.exists(n) or os.path.exists(ev + n))

# 2. workload table vs workload-comparison.md --------------------------------------------------------------
comp = open(ev + 'workload-comparison.md').read()
def table_rows(text, heading):
    block = text.split(heading, 1)[1]
    rows = {}
    for line in block.splitlines()[1:]:
        if line.startswith('## ') and rows:
            break
        if line.startswith('|') and not line.startswith('|---'):
            cells = [c.strip() for c in line.strip('|').split('|')]
            rows[cells[0]] = cells[1:]
    return rows
totals = table_rows(comp, '## Totals')
sec4 = main.split('## 3. Before and after', 1)[1].split('## 4.', 1)[0]
readme_rows = {}
for line in sec4.splitlines():
    if line.startswith('|') and not line.startswith('|---'):
        cells = [c.strip() for c in line.strip('|').split('|')]
        readme_rows[cells[0]] = cells[1:]
mapping = {
    'Upstream attempts': 'Upstream attempts',
    'Held attempts (no request made)': 'Held attempts (no request made)',
    'Recorded as a success by the handler': 'Recorded successes',
    'Successful refreshes': 'Expected-data refreshes',
    'Attempts per recorded success': 'Attempts per recorded success',
    'Oldest waiting job age (s)': 'Longest wait of an attempt (s)',
    'Stored data check (damaged profiles)': 'Damaged profiles',
    'Drain time (s)': 'Drain time (s)',
}
for r_label, c_label in mapping.items():
    got, want = readme_rows.get(r_label), totals.get(c_label)
    check(f'README section 3 "{r_label}" equals the comparison', got == want, f'README {got} vs evidence {want}')
# attempts per successful refresh = upstream attempts / refreshes that left the expected data
want_aps = []
for att, ok in zip(totals['Upstream attempts'], totals['Expected-data refreshes']):
    want_aps.append(f'not computable (0 successful refreshes, {att} attempts)' if int(ok) == 0 else f'{int(att) / int(ok):.2f}'.rstrip('0').rstrip('.'))
got_aps = readme_rows.get('Attempts per successful refresh')
check('README section 3 "Attempts per successful refresh" is attempts / successful refreshes', got_aps == want_aps, f'README {got_aps} vs computed {want_aps}')
fin = readme_rows.get('Jobs finished / dispatched')
check('README jobs finished / dispatched', fin == [f'{a} / {b}' for a, b in zip(totals['Jobs finished'], totals['Jobs'])], f'{fin}')
burst = table_rows(comp, '## Account acct_burst')
rec = burst['Recovery after the burst cleared (s)'][2]
check(f'README recovery {rec} s of the throttled account', f'{rec} s' in readme or f'| {rec} |' in readme, 'recovery figure missing')

# summary table (rounded) -----------------------------------------------------------------------------------------
summary = main.split('## 1. The failure', 1)[0]
expected = totals['Expected-data refreshes']; jobs = totals['Jobs']
for e, j in zip(expected, jobs):
    check(f'summary shows {e} of {j} refreshed', f'{e} of {j}' in summary)
for i, w in enumerate(totals['Longest wait of an attempt (s)']):
    check(f'summary shows longest wait {float(w):.1f}', f'{float(w):.1f}' in summary)

# 3. budgets vs the queue check evidence ----------------------------------------------------------------------
qc = open(ev + 'queue-check.txt').read()
for v in ('660', '720'):
    check(f'queue-check.txt shows {v} and README says {v} s', v in qc and f'{v} s' in readme)

# 4. scaling figures vs scaling-numbers.txt ---------------------------------------------------------------------
sn = open(ev + 'scaling-numbers.txt').read()
for fig in ('578.7', '34,722', '1,736', '41,319', '6.9 times', '20.8 times', '8.3 times', '416,667', '0.083', '833 holds',
            '116', '289', '579', '1,157', '347', '868', '3,472', '59 MB'):
    need_in_sn = fig.replace(' times', 'x').replace(' holds', '')
    check(f'scaling figure {fig} is in scaling-numbers.txt and the README', (need_in_sn in sn or need_in_sn.rstrip('x') in sn) and fig in readme)

# 5. names the README uses must exist ----------------------------------------------------------------------------
for cmd in sorted(set(re.findall(r'php artisan ([a-z]+:[a-z-]+)', readme))):
    check(f'artisan command {cmd} exists', cmd in commands if commands else False, 'command list not available (is the stack running?)' if not commands else '')
make_targets = set(re.findall(r'^([A-Za-z0-9_-]+):', open('Makefile').read(), re.M))
for t in sorted(set(re.findall(r'`make ([a-z-]+)`', readme))):
    check(f'make target {t} exists', t in make_targets)
for s in sorted(set(re.findall(r'scripts/([A-Za-z0-9_.-]+\.sh)', readme))):
    check(f'script scripts/{s} exists', os.path.exists('scripts/' + s))
names = set(re.findall(r'`([A-Za-z0-9_-]+\.(?:md|txt|json))', readme))
for n in sorted(names):
    check(f'file {n} exists', os.path.exists(ev + n) or os.path.exists(n))
for d in sorted(set(re.findall(r'`(docs/[A-Za-z0-9_./-]+\.md)`', main + setup))):
    check(f'file {d} exists', os.path.exists(d))
for f in ('docker-compose.hub.yml', 'Dockerfile', 'AI.md', 'SETUP_INSTRUCTIONS.md'):
    check(f'{f} exists', os.path.exists(f))

# 6. things that must not be left in the README --------------------------------------------------------------------
if os.environ.get('DOCS_ALLOW_PLACEHOLDERS') == '1':
    note('placeholders (Docker Hub name, time table): REHEARSAL, not checked')
else:
    check('no Docker Hub placeholder left in the README', 'DOCKERHUB_USER' not in readme, 'replace DOCKERHUB_USER with the real account name')
    check('no "to fill in" left in the README', 'to fill in' not in readme, 'time table incomplete')
for marker in ('to confirm',):
    if marker in readme:
        note(f'time figures marked "{marker}" in the README are the engineer\'s to confirm')
note('GitHub Actions result (unknown until the engineer pushes)')
note('registry digest of the published image (exists only after the push)')

print(f'\n{failures} check(s) failed' if failures else '\nall checks ok')
sys.exit(1 if failures else 0)
PY
