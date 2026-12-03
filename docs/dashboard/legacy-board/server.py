#!/usr/bin/env python3
"""Live readiness board server (local only, 127.0.0.1).

Everything on the page is read from its real source on every request, so the board cannot go stale:
  - gate checks      <- the "Pre-claim gate" table in docs/plans/ittai-android-test-plan.md
  - build queue      <- docs/plans/build-queue-2026-11-30.md (the lane comes from the State cell)
  - open findings    <- the "Findings" list in docs/reviews/rehearsal-walk-2026-11-30.md
  - waiting on Tim / done  <- docs/dashboard/tim.md and docs/dashboard/done.md (one bullet per line)
  - live strip       <- git (latest commits on the working branches), running builds, the emulator and the tablet
Update the markdown after a round and the board changes within seconds. Nothing here writes anywhere.
"""
import json, os, re, subprocess, sys, time, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
HERE = os.path.dirname(os.path.abspath(__file__))
ADB = os.path.expanduser("~/Library/Android/sdk/platform-tools/adb")
ANDROID_REPO = os.path.expanduser("~/Projects/mowology-android")
REVIEW_TREE = os.environ.get("REVIEW_TREE", "")  # the integration build folder, if any


def read(rel):
    try:
        return open(os.path.join(ROOT, rel), encoding="utf-8").read()
    except OSError:
        return ""


def sh(args, cwd=None, timeout=6):
    try:
        return subprocess.run(args, cwd=cwd, capture_output=True, text=True, timeout=timeout).stdout.strip()
    except Exception:
        return ""


def state_of(cell):
    c = cell.strip()
    if "✗" in c and "✓" not in c and "◐" not in c:
        return "fail"
    if "✗" in c:
        return "partial" if "✓" in c else "fail"
    if "◐" in c:
        return "partial"
    if "✓" in c:
        return "pass"
    return "todo"


def gate():
    text = read("docs/plans/ittai-android-test-plan.md")
    m = re.search(r"## Pre-claim gate.*?(?=\n## )", text, re.S)
    rows = []
    for line in (m.group(0) if m else "").splitlines():
        if not line.startswith("|") or set(line.replace("|", "").strip()) <= set("-: "):
            continue
        cells = [c.strip() for c in line.strip().strip("|").split("|")]
        if len(cells) < 3 or cells[0].lower().startswith("gate step"):
            continue
        rest = re.sub(r"^[✓✗◐–\s]+", "", cells[2]).strip()
        note = rest or cells[1]
        if len(note) > 160: note = note[:157].rstrip() + "..."   # the full walk history stays in the test plan; the board shows one line
        rows.append({"area": cells[0], "state": state_of(cells[2]), "note": note})
    left = {}
    for ln in read("docs/dashboard/gate-left.md").splitlines():
        if "|" in ln:
            a, t = ln.split("|", 1); left[a.strip()] = t.strip()
    for r in rows:
        if r["state"] != "pass" and r["area"] in left: r["note"] = left[r["area"]]
    return rows


LANES = ["Plan written", "Building", "Built, being checked", "Waiting on Tim", "Live"]


def lane_of(state):
    s = state.lower()
    if "live" in s and "not live" not in s:
        return 4
    if "waiting" in s or "tim" in s and "yes" in s:
        return 3
    if "built" in s or "not pushed" in s or "not deployed" in s:
        return 2
    if "building" in s or "in progress" in s:
        return 1
    return 0


def queue():
    text = read("docs/plans/build-queue-2026-11-30.md")
    out = []
    for line in text.splitlines():
        if not line.startswith("|"):
            continue
        cells = [c.strip() for c in line.strip().strip("|").split("|")]
        if len(cells) < 5 or not cells[0].isdigit():
            continue
        out.append({"n": int(cells[0]), "title": cells[1], "lane": lane_of(cells[2]), "state": cells[2],
                    "who": cells[3], "note": cells[4]})
    return out


def findings():
    text = read("docs/reviews/rehearsal-walk-2026-11-30.md")
    m = re.search(r"## Findings.*?(?=\n## )", text, re.S)
    out = []
    for line in (m.group(0) if m else "").splitlines():
        mm = re.match(r"\d+\.\s+\*\*(.+?)\*\*[:\s]*(.*)", line)
        if mm and "FIXED" not in line:
            title = mm.group(1).rstrip(":")
            sev = "high" if re.search(r"clipped|consent|cut off", line, re.I) else "medium"
            out.append({"sev": sev, "text": (title + " " + mm.group(2)).strip()[:150], "state": "open"})
    return out


def bullets(rel):
    return [l.lstrip("-* ").strip() for l in read(rel).splitlines() if l.strip().startswith(("-", "*"))]


_CACHE = {"t": 0, "v": None}


def live():
    if _CACHE["v"] is not None and time.time() - _CACHE["t"] < 10:
        return _CACHE["v"]
    v = _live()
    _CACHE.update(t=time.time(), v=v)
    return v


def _live():
    branches = []
    for repo, names in ((ROOT, ["claude/laws-of-ux-skill-1f9262"]),
                        (ANDROID_REPO, ["claude/android-onboarding", "claude/android-push-3eb5b3"])):
        for b in names:
            line = sh(["git", "log", "-1", "--format=%h|%cr|%s", b], cwd=repo)
            if line:
                h, when_txt, subj = (line.split("|", 2) + ["", ""])[:3]
                branches.append({"branch": b.replace("claude/", ""), "commit": h, "when": when_txt, "subject": subj[:90]})
    building = bool(sh(["pgrep", "-f", "assembleIttaiDebug"]))
    devices = []
    for ln in sh([ADB, "devices"]).splitlines()[1:]:
        if "\tdevice" in ln:
            serial = ln.split("\t")[0]
            focus = sh([ADB, "-s", serial, "shell", "dumpsys", "window"], timeout=8)
            fg = re.search(r"mCurrentFocus=Window\{\S+ u0 ([^/ ]+)", focus)
            devices.append({"serial": serial, "foreground": fg.group(1) if fg else "unknown"})
    queue = []
    for serial, name in (("emulator-5554", "emulator"), ("R9PT10Q650H", "tablet")):
        d = os.path.expanduser("~/.mowology-devices/" + serial)
        holder, waiting = "free", []
        try:
            info = open(d + "/lock/info").read().strip().split("|")
            holder = "%s for %s" % (info[0], ago(time.time() - int(info[1])))
        except OSError:
            pass
        try:
            waiting = [t.split("-", 1)[1] for t in sorted(os.listdir(d + "/tickets"))]
        except OSError:
            pass
        queue.append({"device": name, "holder": holder, "waiting": waiting})
    return {"branches": branches, "build_running": building, "devices": devices, "queue": queue}


CRM_WT = os.path.expanduser("~/Projects/mowology-crm/.claude/worktrees/")
AND_WT = os.path.expanduser("~/Projects/mowology-android/.claude/worktrees/")
PROJ = os.path.expanduser("~/.claude/projects/")
# friendly name -> (repo folder, worktree folder). Add a line when a new session is started.
SESSIONS = {
    "android-onboarding / walker": ("crm", "laws-of-ux-skill-1f9262"),
    "review-timesheets": ("crm", "relaxed-kepler-7933bd"),
    "review-locations (consent build)": ("crm", "nice-bartik-231b86"),
    "time-clock-fully-native": ("crm", "brave-lederberg-e39aaa"),
    "snap-invoice": ("crm", "nice-antonelli-c3966a"),
    "service-form": ("crm", "amazing-hertz-04a5aa"),
    "new-invoice": ("crm", "focused-kare-981f47"),
    "money-actions-server": ("crm", "vigilant-herschel-8ab64a"),
    "ios-money-tab": ("crm", "heuristic-babbage-bed38e"),
    "review-desktop-gap": ("crm", "fervent-proskuriakova-c690eb"),
    "money-tab-server": ("crm", "infallible-lovelace-1681bc"),
    "android-push": ("android", "android-push-3eb5b3"),
    "account-native": ("android", "account-native-7f80d4"),
    "otto-native": ("android", "otto-native-81038e"),
    "sam-native": ("android", "sam-native-792afd"),
    "money-export-native": ("android", "money-export-native-6f4666"),
}


def ago(secs):
    secs = int(secs)
    return "%ds" % secs if secs < 90 else ("%dm" % (secs // 60) if secs < 5400 else "%dh" % (secs // 3600))


def sessions():
    out = []
    now = time.time()
    for name, (repo, wt) in SESSIONS.items():
        base = (CRM_WT if repo == "crm" else AND_WT) + wt
        key = base.replace("/", "-").replace(".", "-")
        folder = os.path.join(PROJ, key)
        newest = 0
        try:
            for f in os.listdir(folder):
                if f.endswith(".jsonl"):
                    newest = max(newest, os.path.getmtime(os.path.join(folder, f)))
        except OSError:
            pass
        commit = sh(["git", "log", "-1", "--format=%h %cr: %s"], cwd=base) if os.path.isdir(base) else ""
        age = now - newest if newest else None
        out.append({"name": name, "state": "working" if age is not None and age < 90 else "idle",
                    "last": ago(age) if age is not None else "?", "commit": commit[:110]})
    out.sort(key=lambda x: (x["state"] != "working", x["name"]))
    return out


_PROD = {"t": 0, "v": None}


def prod():
    if _PROD["v"] is not None and time.time() - _PROD["t"] < 30:
        return _PROD["v"]
    checks = [("mowology.ca", "https://mowology.ca/"), ("rehearsal.ittai.ca", "https://rehearsal.ittai.ca/"),
              ("ittai.ca", "https://ittai.ca/"), ("logout endpoint (expects 401)", "https://rehearsal.ittai.ca/api/auth/logout.php"),
              ("snap endpoint (expects 401)", "https://rehearsal.ittai.ca/api/expenses/invoice-learn")]
    res = []
    for label, url in checks:
        t0 = time.time()
        code = sh(["curl", "-s", "-o", "/dev/null", "-m", "6", "-X", "POST" if "expects" in label else "GET",
                   "-w", "%{http_code}", url], timeout=9)
        ms = int((time.time() - t0) * 1000)
        want = ("401",) if "expects 401" in label else ("200", "301", "302")
        res.append({"label": label, "code": code or "---", "ms": ms, "ok": code in want})
    _PROD.update(t=time.time(), v=res)
    return res


def status():
    rows = gate()
    return {"updated": time.strftime("%Y-%m-%d %H:%M:%S"), "lanes": LANES, "gate": rows, "queue": queue(),
            "findings": findings(), "tim": bullets("docs/dashboard/tim.md"), "done": bullets("docs/dashboard/done.md"),
            "live": live(), "sessions": sessions(), "prod": prod()}


class H(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def do_GET(self):
        path = self.path.split("?")[0]
        if path == "/api/status":
            body, ctype = json.dumps(status()).encode(), "application/json"
        elif path.startswith("/doc/"):
            # Read-only: any .md/.txt file under docs/ (so a to-do line can link to the plan or review it is about).
            rel = urllib.parse.unquote(path[len("/doc/"):])
            full = os.path.realpath(os.path.join(ROOT, rel))
            if not (full.startswith(os.path.join(ROOT, "docs") + os.sep) and full.endswith((".md", ".txt")) and os.path.isfile(full)):
                self.send_error(404)
                return
            body, ctype = open(full, "rb").read(), "text/plain; charset=utf-8"
        elif path in ("/", "/index.html"):
            body, ctype = open(os.path.join(HERE, "index.html"), "rb").read(), "text/html; charset=utf-8"
        else:
            self.send_error(404)
            return
        self.send_response(200)
        self.send_header("Content-Type", ctype)
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)


if __name__ == "__main__":
    port = int(os.environ.get("DASHBOARD_PORT", "8770"))
    ThreadingHTTPServer(("127.0.0.1", port), H).serve_forever()
