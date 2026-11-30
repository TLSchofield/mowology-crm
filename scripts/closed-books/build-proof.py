#!/usr/bin/env python3
"""Build and run a closed-books proof snippet through scripts/prod-run.sh (PREVIEW ONLY: this tool never passes --commit).

  scripts/closed-books/build-proof.py golden   # golden replay on Mowology: old constants vs the resolver, row by row
  scripts/closed-books/build-proof.py fresh    # fresh-tenant acceptance on mowology_samtest (rolled back)
  scripts/closed-books/build-proof.py <kind> --build-only   # write the snippet, print its path, run nothing

Production still runs the OLD code until Tim approves a deploy, so the NEW code is embedded in the snippet: copies of this
branch's classes with every closed-books class renamed (ExpenseGate -> ExpenseGateNew ...), so old and new run side by side
in one request. Differences from the real files: no `declare(strict_types=1)`, top-level require_once lines removed
(the body loads the old classes first).
"""
import os, re, subprocess, sys, tempfile

ROOT = subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], text=True).strip()
M = os.path.join(ROOT, 'app/Modules')
FILES = {
    'golden': ['Expenses/Services/ClosedBooks', 'Expenses/Services/ExpenseGate', 'Expenses/Services/ExpenseApprovalService',
               'Expenses/Services/ClosedYearReceiptTrace', 'Expenses/Services/PennyReceiptJobAdapter',
               'Expenses/Services/PennyMonthJobAdapter', 'Accounting/Services/LedgerService',
               'Accounting/Services/MonthCloseService', 'Accounting/Services/StatementCoverageService'],
    'fresh': ['Expenses/Services/ClosedBooks', 'Expenses/Services/ExpenseGate', 'Expenses/Services/ExpenseApprovalService',
              'Accounting/Services/LedgerService', 'Accounting/Services/LedgerSyncService'],
}
NAMES = ['ClosedBooks', 'ClosedPeriodException', 'ExpenseGate', 'ExpenseApprovalService', 'ClosedYearReceiptTrace',
         'PennyReceiptJobAdapter', 'PennyMonthJobAdapter', 'LedgerService', 'LedgerSyncService', 'MonthCloseService',
         'StatementCoverageService']
BODY = {'golden': 'golden-replay.body.php', 'fresh': 'fresh-tenant.body.php'}


def embed(rel):
    src = open(os.path.join(M, rel + '.php'), encoding='utf-8').read()
    src = re.sub(r'^<\?php\s*', '', src, count=1)
    src = re.sub(r'^declare\(strict_types=1\);\s*$', '', src, flags=re.M)
    src = re.sub(r'^require_once [^\n]*$', '', src, flags=re.M)
    # the copy runs from the snippet's own folder: point __DIR__ at where the real file lives on the server
    src = src.replace('__DIR__', "(APP_ROOT . '/Modules/%s')" % os.path.dirname(rel))
    for n in NAMES:
        src = re.sub(r'\b' + n + r'\b(?!\.php)', n + 'New', src)
    return '// ---- embedded copy of %s.php (renamed) ----\n%s\n' % (rel, src)


def main():
    args = sys.argv[1:]
    if not args or args[0] not in FILES or any(a not in ('--build-only',) for a in args[1:]):
        sys.exit(__doc__)
    kind = args[0]
    body = open(os.path.join(ROOT, 'scripts/closed-books', BODY[kind]), encoding='utf-8').read()
    code = ''.join(embed(f) for f in FILES[kind])
    if '//__EMBED__' not in body:
        sys.exit('body has no //__EMBED__ marker')
    snippet = body.replace('//__EMBED__', code)
    if snippet.lstrip().startswith('<?php'):
        sys.exit('snippet must not start with <?php')
    d = tempfile.mkdtemp(prefix='closed-books-')
    path = os.path.join(d, kind + '.snippet.php')
    open(path, 'w', encoding='utf-8').write(snippet)
    if '--build-only' in args:
        print(path); return
    # lint the whole thing as PHP (the snippet is wrapped by prod-run.sh; here we only need syntax)
    lint = subprocess.run(['php', '-l', '/dev/stdin'], input='<?php\n' + snippet, text=True, capture_output=True)
    if lint.returncode != 0:
        sys.exit('snippet does not parse:\n' + lint.stdout + lint.stderr)
    r = subprocess.run([os.path.join(ROOT, 'scripts/prod-run.sh'), path], text=True, capture_output=True)  # NO --commit, ever
    sys.stderr.write(r.stderr)
    print(r.stdout)
    sys.exit(r.returncode)


main()
