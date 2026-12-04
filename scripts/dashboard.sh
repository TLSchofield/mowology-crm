#!/usr/bin/env bash
# Ittai management dashboard (local only, 127.0.0.1:8765).  scripts/dashboard.sh start|stop|status|restart
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${DASHBOARD_PORT:-8765}"
PIDFILE="${TMPDIR:-/tmp}/ittai-dashboard-$PORT.pid"
alive() { [ -f "$PIDFILE" ] && kill -0 "$(cat "$PIDFILE")" 2>/dev/null; }
case "${1:-status}" in
  start)
    if alive; then echo "already running (pid $(cat "$PIDFILE")): http://127.0.0.1:$PORT/"; exit 0; fi
    DASHBOARD_PORT="$PORT" nohup python3 "$ROOT/docs/dashboard/server.py" >"${TMPDIR:-/tmp}/ittai-dashboard-$PORT.log" 2>&1 &
    echo $! >"$PIDFILE"; sleep 1
    if alive; then echo "started: http://127.0.0.1:$PORT/"; else echo "failed to start; see ${TMPDIR:-/tmp}/ittai-dashboard-$PORT.log"; rm -f "$PIDFILE"; exit 1; fi ;;
  stop)
    if alive; then kill "$(cat "$PIDFILE")"; rm -f "$PIDFILE"; echo stopped; else echo "not running"; rm -f "$PIDFILE"; fi ;;
  restart) "$0" stop; "$0" start ;;
  status)
    if alive; then echo "running (pid $(cat "$PIDFILE")): http://127.0.0.1:$PORT/"; else echo "not running"; exit 1; fi ;;
  *) echo "usage: $0 start|stop|status|restart"; exit 2 ;;
esac
