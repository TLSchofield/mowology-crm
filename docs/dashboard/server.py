#!/usr/bin/env python3
"""Ittai management dashboard, version 1. LOCAL ONLY: binds 127.0.0.1, standard library only,
no outside network calls, no production calls, no logins, nothing is written anywhere.

Every request re-reads its sources, so the page cannot go stale. See docs/dashboard/README.md.

  1 Needs Tim       <- docs/dashboard/tim.md
  2 Clients         <- public/crm/downloads/app-version*.json + docs/dashboard/tenants.json (static notes)
  3 Test bench      <- docs/dashboard/bench.json
  4 Walk status     <- docs/plans/android-walk-order.md + docs/reviews/*2026-12-0*.md
  5 Screens         <- docs/dashboard/screens.json + docs/dashboard/screens/<area>/<screen>-{ios,android}.png
  6 Findings        <- docs/reviews/*2026-12-0*.md ("Failed or open" / "Findings" lists)

    python3 docs/dashboard/server.py            # serve on 127.0.0.1:8765
    python3 docs/dashboard/server.py --selftest # smoke check, exit 0 when fine
    python3 docs/dashboard/server.py --missing  # list gallery slots with no picture on disk
"""
import urllib.error, glob, hashlib, json, os, re, sys, threading, time, urllib.parse, urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, "..", ".."))
HOST = "127.0.0.1"
REVIEW_GLOB = "docs/reviews/*2026-12-0*.md"
SHOT_RE = re.compile(r"^[a-z0-9][a-z0-9-]*$")


ACTIONS = os.environ.get("DASHBOARD_ACTIONS") or os.path.join(HERE, "actions.jsonl")
VERBS = {"approve", "hold", "not-now", "answer", "next"}
_LOCK = threading.Lock()


def item_id(*parts):
    return hashlib.sha1("|".join(parts).encode("utf-8")).hexdigest()[:10]


def action_states():
    """Latest state per card from the append-only actions file.
    Tim's lines: {id, ts, verb, text, title}. The steward's lines: {ref, ts, status: routed|done|question, note}."""
    states = {}
    try:
        lines = open(ACTIONS, encoding="utf-8").read().splitlines()
    except OSError:
        return states
    for ln in lines:
        try:
            a = json.loads(ln)
        except ValueError:
            continue
        if "ref" in a:  # steward update
            st = states.setdefault(a["ref"], {})
            st.update(status=a.get("status", "routed"), note=a.get("note", ""), updated=a.get("ts", ""))
        elif "id" in a:
            st = states.setdefault(a["id"], {})
            st.update(verb=a.get("verb", ""), text=a.get("text", ""), asked=a.get("ts", ""), status="open", note="")
    return states


def record_action(item, verb, text, title):
    if verb not in VERBS or not re.fullmatch(r"[0-9a-f]{10}", item or ""):
        raise ValueError("bad action")
    line = {"id": item, "ts": time.strftime("%Y-%m-%d %H:%M:%S"), "verb": verb, "text": (text or "")[:1000], "title": (title or "")[:160]}
    with _LOCK:
        with open(ACTIONS, "a", encoding="utf-8") as f:
            f.write(json.dumps(line) + "\n")
    return line


def read(rel):
    try:
        with open(os.path.join(ROOT, rel), encoding="utf-8") as f:
            return f.read()
    except OSError:
        return ""


def read_json(rel):
    try:
        return json.loads(read(rel) or "{}")
    except ValueError:
        return {}


def clip(s, n):
    s = re.sub(r"\s+", " ", s).strip()
    return s if len(s) <= n else s[: n - 1].rstrip() + "…"


def plain(s):
    """Markdown to plain text: no backticks, no bold marks."""
    return re.sub(r"[`*]", "", s)


# ---------- 1 Needs Tim ----------
def needs_tim():
    text = read("docs/dashboard/tim.md")
    text = re.split(r"\n## Running now", text)[0]  # only what needs Tim; "Running now" is not his
    items = []
    for raw in text.splitlines():
        line = raw.strip()
        if not line or line.startswith(("#", "---")):
            continue
        line = re.sub(r"^[-*]\s+", "", line)
        m = re.match(r"\*\*(.+?)\*\*\s*(.*)", line)
        if m:
            title, why = m.group(1).strip().rstrip(":"), m.group(2).strip()
        else:
            parts = re.split(r"(?<=[.?!])\s+|:\s+", line, maxsplit=1)
            title, why = parts[0], parts[1] if len(parts) > 1 else ""
        full = (title + " " + why).lower()
        client = bool(re.search(r"\b(sam|claudia|heritage|ferntree|fern tree)\b", full))
        items.append({"id": item_id("tim", plain(title)), "title": clip(plain(title), 110), "why": clip(plain(why), 240), "client": client})
    items.sort(key=lambda i: not i["client"])  # clients always come first
    return items


# ---------- 2 Clients and releases ----------
def clients():
    meta = read_json("docs/dashboard/tenants.json")
    base = "public/crm/downloads/"
    default = read_json(base + meta.get("default_feed", "app-version.ittai.json")).get("android", {})
    rows = []
    for t in meta.get("tenants", []):
        path = base + t["feed"]
        exists = os.path.isfile(os.path.join(ROOT, path))
        a = (read_json(path) if exists else {}).get("android", {}) if exists else default
        rows.append({
            "key": t["key"], "name": t["name"], "who": t.get("who", ""), "paying": bool(t.get("paying")),
            "own": bool(t.get("own")), "feed": t["feed"] if exists else "(none: Ittai default)",
            "version": a.get("version", "?"), "build": a.get("build", "?"), "min_build": a.get("min_build", "?"),
            "force": bool(a.get("force_update")), "signed_in": t.get("signed_in", "unknown"), "note": t.get("note", ""),
            "waiting": bool(t.get("paying")) and t.get("signed_in") == "never",
        })
    d = {"version": default.get("version", "?"), "build": default.get("build", "?"), "min_build": default.get("min_build", "?")}
    return {"tenants": rows, "default": d}


# ---------- 3 Test bench ----------
def bench():
    return read_json("docs/dashboard/bench.json").get("devices", [])


# ---------- 4 Walk status ----------
def reviews():
    files = sorted(glob.glob(os.path.join(ROOT, REVIEW_GLOB)))
    out = []
    for f in files:
        rel = os.path.relpath(f, ROOT)
        d = re.search(r"(2026-12-\d\d)", rel)
        out.append((rel, d.group(1) if d else "", os.path.getmtime(f)))
    out.sort(key=lambda x: (x[1], x[2]), reverse=True)  # newest first
    return out


def stages_text():
    text = read("docs/plans/android-walk-order.md")
    return [(int(n), t.strip()) for n, t in re.findall(r"^###\s+(\d+)\.\s+(.+)$", text, re.M)]


def stage_numbers(s):
    """'stages 3 and 4' / 'stage 11' / 'stages 3 to 7' in a walk review's title line."""
    m = re.search(r"stages?\s+(\d+)(?:\s*(?:and|to|-|,)\s*(\d+))?", s, re.I)
    if not m:
        return []
    a, b = int(m.group(1)), m.group(2)
    if not b:
        return [a]
    b = int(b)
    return list(range(a, b + 1)) if re.search(r"to|-", s[m.start():m.end()]) else [a, b]


def walk():
    results = {}  # stage -> (state, file, date, note); newest review wins
    for rel, date, _ in reviews():
        text = read(rel)
        title = text.splitlines()[0] if text else ""
        if "walk" not in rel.lower():
            continue
        nums = stage_numbers(title)
        if not nums:
            continue
        failed = re.search(r"^##\s+Failed or open[^\n]*\n(.*?)(?=^##\s|\Z)", text, re.S | re.M)
        has_fail = bool(failed and re.search(r"^\d+\.", failed.group(1), re.M))
        table = re.findall(r"\|\s*(PASS|FAIL)[^|]*\|", text)
        if has_fail or "FAIL" in table:
            state, note = "fail", "open findings in the review"
        elif table or re.search(r"^##\s+Passed", text, re.M):
            state, note = "pass", ""
        else:
            continue
        open_polish = re.search(r"^##\s+Findings", text, re.M)
        if state == "pass" and open_polish:
            note = "passed; polish findings listed"
        nw = re.search(r"Not yet walked[:\s]*\n?(.*)", text)
        for n in nums:
            if n not in results:
                results[n] = (state, rel, date, note or (clip(plain(nw.group(1)), 90) if nw else ""))
    stages = []
    for n, title in stages_text():
        r = results.get(n)
        stages.append({"n": n, "title": re.sub(r"\s*\(.*$", "", title) if len(title) > 48 else title,
                       "state": r[0] if r else "notrun", "file": r[1] if r else "", "date": r[2] if r else "",
                       "note": r[3] if r else ""})
    return stages


# ---------- 5 Screens ----------
def screens():
    conf = read_json("docs/dashboard/screens.json")
    areas, have, total = [], 0, 0
    for a in conf.get("areas", []):
        rows = []
        for key, title in a["screens"]:
            row = {"key": key, "title": title}
            for plat in ("ios", "android"):
                rel = "screens/%s/%s-%s.png" % (a["key"], key, plat)
                p = os.path.join(HERE, rel)
                ok = os.path.isfile(p)
                row[plat] = "/" + rel + "?v=%d" % int(os.path.getmtime(p)) if ok else None
                have += ok
                total += 2
            rows.append(row)
        areas.append({"key": a["key"], "title": a["title"], "screens": rows})
    return {"areas": areas, "have": have, "total": total}


# ---------- 6 Findings ----------
def findings():
    out = []
    for rel, date, _ in reviews():
        text = read(rel)
        title = (text.splitlines() or [rel])[0].lstrip("# ").strip()
        for head in (r"Failed or open[^\n]*", r"Findings[^\n]*"):
            m = re.search(r"^##\s+%s\s*\n(.*?)(?=^##\s|\Z)" % head, text, re.S | re.M)
            if not m:
                continue
            for item in re.finditer(r"^\d+\.\s+(.*(?:\n(?!\d+\.\s|\n).*)*)", m.group(1), re.M):
                body = item.group(1)
                b = re.match(r"\*\*(.+?)\*\*[:.]?\s*(.*)", body, re.S)
                t = b.group(1) if b else re.split(r"(?<=[.:])\s", body, maxsplit=1)[0]
                out.append({"id": item_id("find", rel, plain(t)), "title": clip(plain(t).rstrip(":."), 150), "detail": clip(plain(b.group(2) if b else body), 200),
                            "file": rel, "doc": title, "date": date, "trapped": bool(re.search(r"TRAPPED", body))})
            break
    return out


def status():
    return {"updated": time.strftime("%Y-%m-%d %H:%M:%S"), "actions": action_states(), "tim": needs_tim(), "clients": clients(), "bench": bench(),
            "walk": walk(), "screens": screens(), "findings": findings()}


# ---------- server ----------
class H(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def _send(self, code, body, ctype, cache="no-store"):
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Cache-Control", cache)
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        # Local only, and only from this page: refuse a request that did not come from our own origin (no cross-site posts).
        host = self.headers.get("Host", "")
        origin = self.headers.get("Origin", "")
        if urllib.parse.urlparse(self.path).path != "/api/action" or not host.startswith(HOST + ":") \
                or origin != "http://" + host:
            return self._send(403, b'{"error":"forbidden"}', "application/json")
        try:
            n = min(int(self.headers.get("Content-Length", "0")), 4000)
            d = json.loads(self.rfile.read(n) or b"{}")
            line = record_action(d.get("id"), d.get("verb"), d.get("text"), d.get("title"))
        except (ValueError, TypeError):
            return self._send(400, b'{"error":"bad request"}', "application/json")
        self._send(200, json.dumps({"ok": True, "action": line}).encode(), "application/json")

    def do_GET(self):
        path = urllib.parse.unquote(self.path.split("?")[0])
        if path == "/api/status":
            return self._send(200, json.dumps(status()).encode(), "application/json")
        if path in ("/", "/index.html"):
            return self._send(200, open(os.path.join(HERE, "page.html"), "rb").read(), "text/html; charset=utf-8")
        m = re.match(r"^/screens/([a-z0-9-]+)/([a-z0-9-]+-(?:ios|android))\.png$", path)
        if m:
            p = os.path.join(HERE, "screens", m.group(1), m.group(2) + ".png")
            if os.path.isfile(p):
                return self._send(200, open(p, "rb").read(), "image/png", "no-cache")
        if path.startswith("/doc/"):  # read-only: one .md/.txt under docs/, so a finding links to its review
            full = os.path.realpath(os.path.join(ROOT, path[5:]))
            if full.startswith(os.path.join(ROOT, "docs") + os.sep) and full.endswith((".md", ".txt")) and os.path.isfile(full):
                return self._send(200, open(full, "rb").read(), "text/plain; charset=utf-8")
        self.send_error(404)


def selftest():
    problems = []
    s = status()
    if not s["tim"]:
        problems.append("needs-tim empty (docs/dashboard/tim.md)")
    names = {t["key"] for t in s["clients"]["tenants"]}
    for k in ("heritage", "ferntree", "qatest", "rehearsal", "rehearsal2", "samtest", "testcompany", "sparrow", "mowology"):
        if k not in names:
            problems.append("tenant missing: " + k)
    for t in s["clients"]["tenants"]:
        if t["key"] in ("heritage", "ferntree") and not (t["paying"] and t["waiting"]):
            problems.append(t["key"] + " not marked paying and waiting")
        if t["key"] != "sparrow" and t["version"] == "?":
            problems.append("no feed values for " + t["key"])
    if len(s["bench"]) < 4:
        problems.append("bench has fewer than four devices")
    if [w["n"] for w in s["walk"]] != list(range(13)):
        problems.append("walk stages are not 0..12: %s" % [w["n"] for w in s["walk"]])
    if not any(w["state"] != "notrun" for w in s["walk"]):
        problems.append("no walk result found in docs/reviews")
    if len(s["screens"]["areas"]) != 9:
        problems.append("gallery does not have nine areas")
    if not s["findings"]:
        problems.append("no findings parsed")
    # HTTP round trip on a free port, loopback only
    srv = ThreadingHTTPServer((HOST, 0), H)
    port = srv.server_address[1]
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    try:
        for p, want in (("/", b"Ittai"), ("/api/status", b'"findings"')):
            body = urllib.request.urlopen("http://%s:%d%s" % (HOST, port, p), timeout=5).read()
            if want not in body:
                problems.append("GET %s missing %r" % (p, want))
        try:
            urllib.request.urlopen("http://%s:%d/screens/../server.py" % (HOST, port), timeout=5)
            problems.append("path traversal was served")
        except Exception:
            pass
        # POST an action into a temp file; a foreign Origin must be refused
        global ACTIONS
        keep = ACTIONS
        import tempfile
        ACTIONS = os.path.join(tempfile.mkdtemp(), "actions.jsonl")
        try:
            def post(origin):
                rq = urllib.request.Request("http://%s:%d/api/action" % (HOST, port), method="POST",
                    data=json.dumps({"id": s["tim"][0]["id"], "verb": "hold", "text": "t", "title": "x"}).encode(),
                    headers={"Content-Type": "application/json", "Origin": origin})
                return urllib.request.urlopen(rq, timeout=5).status
            if post("http://%s:%d" % (HOST, port)) != 200:
                problems.append("own-origin action refused")
            if s["tim"][0]["id"] not in action_states():
                problems.append("action not recorded")
            try:
                post("http://evil.example")
                problems.append("foreign origin accepted")
            except urllib.error.HTTPError as e:
                if e.code != 403:
                    problems.append("foreign origin gave %s" % e.code)
        finally:
            ACTIONS = keep
    finally:
        srv.shutdown()
    for p in problems:
        print("FAIL:", p)
    print("selftest:", "FAILED" if problems else "ok",
          "(%d needs-Tim, %d tenants, %d walk stages with a result, %d/%d screenshots, %d findings)" % (
              len(s["tim"]), len(s["clients"]["tenants"]), sum(w["state"] != "notrun" for w in s["walk"]),
              s["screens"]["have"], s["screens"]["total"], len(s["findings"])))
    return 1 if problems else 0


if __name__ == "__main__":
    if "--missing" in sys.argv:
        for a in screens()["areas"]:
            for r in a["screens"]:
                for plat in ("ios", "android"):
                    if not r[plat]:
                        print("%s/%s-%s.png" % (a["key"], r["key"], plat))
        sys.exit(0)
    if "--selftest" in sys.argv:
        sys.exit(selftest())
    port = int(os.environ.get("DASHBOARD_PORT", "8765"))
    ThreadingHTTPServer((HOST, port), H).serve_forever()
