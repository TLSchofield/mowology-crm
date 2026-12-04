# Ittai dashboard (version 1, local only)

For Tim: where the product and its clients stand, on one page. Runs on this Mac only (127.0.0.1:8765), reads files,
writes nothing, calls nothing outside the machine (no production, no logins). Python standard library plus static HTML.

```bash
scripts/dashboard.sh start      # then open http://127.0.0.1:8765/   (stop | status | restart)
python3 docs/dashboard/server.py --selftest   # smoke check, exit 0 = fine
```

Every request re-reads its sources, so updating a file changes the page within 30 seconds.

| # | Section | Fed by | Who updates it |
|---|---|---|---|
| 1 | Needs Tim | `docs/dashboard/tim.md` (everything above "## Running now"); lines naming Sam, Claudia, Heritage or Fern Tree are flagged **client** and sorted first | whichever session needs something from Tim, at the end of its chat |
| 2 | Clients and releases | version/build/min_build from `public/crm/downloads/app-version.<key>.json` (Mowology: `app-version.json`; no file = `app-version.ittai.json`); sign-in and paying flags from `docs/dashboard/tenants.json` (static notes) | the release session edits the feed as always; tenants.json changes when a note says an account signed in |
| 3 | Test bench | `docs/dashboard/bench.json` | the session that installs a build or finds a device changes its entry and `checked` date |
| 4 | Walk status | stages from `docs/plans/android-walk-order.md`; result per stage from `docs/reviews/*walk*2026-12-0*.md` (title line names the stages; a "Failed or open" list with items = fail, a "Passed" section or PASS table = pass, newest review wins; no review = not run) | the walker, by writing the review in that shape |
| 5 | Screens | `docs/dashboard/screens.json` + `docs/dashboard/screens/<area>/<screen>-{ios,android}.png` (see `screens/README.md`) | the walks, saving screenshots |
| 6 | Findings | "Failed or open" and "Findings" numbered lists in `docs/reviews/*2026-12-0*.md`, newest first, linked to the file (`TRAPPED` items marked) | the reviews themselves |

Notes
- `legacy-board/` is the earlier readiness board (live git/adb/production probes). Not served by v1; kept for reference. `gate-left.md` and `done.md` belong to it.
- Findings stay "open" as long as they sit in a review's list; mark one fixed by editing that review.
- Review file names are matched by `*2026-12-0*`; when December passes, change `REVIEW_GLOB` in `server.py`.
- Never put secrets, passwords or client emails in any of these files.

## Buttons, the actions file and the steward (version 2)
Each Needs Tim item and each finding has Approve / Hold / Not now / Do next / Answer… buttons. A click appends one line to
`docs/dashboard/actions.jsonl` (append-only; the server writes nothing else, and refuses posts from any other origin). The steward chat
reads new lines, routes each to the owning chat using `docs/dashboard/owners.json` (SendMessage), and writes back its own lines
`{"ref": "<card id>", "status": "routed|done|question", "note": "..."}`, so the card shows asked, sent on, done. It also updates `tim.md`,
`bench.json` and the review files. Approve means "I want this", not a deploy: anything that publishes or deploys to Sam or Claudia
still needs Tim's typed yes in the owning chat. The steward never edits another chat's branch or app code.

## Mac app (Dock)
`docs/dashboard/mac-app/build.sh` builds `~/Applications/Ittai Dashboard.app`: a normal Mac app with a Dock icon, a window and a red
badge on the icon counting the client items waiting on Tim (polled every 15 s). Closing the window keeps it running; clicking the
Dock icon brings it back. It starts `server.py` itself if the server is not running, and serves the checkout it was built from
(remembered in `~/.ittai-dashboard-root`): re-run the build from the main checkout once this branch is merged.
Keep it in the Dock: right-click its icon > Options > Keep in Dock. Open at login: Options > Open at Login.
