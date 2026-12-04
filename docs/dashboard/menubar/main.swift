// Ittai Dashboard: a menu bar app. Starts docs/dashboard/server.py on 127.0.0.1:8765 if it is not running,
// shows the page in a popover, and puts the count of client items waiting on Tim next to the icon.
// Local only: it only talks to 127.0.0.1. Build: docs/dashboard/menubar/build.sh
import Cocoa
import WebKit

let port = 8765
let base = URL(string: "http://127.0.0.1:\(port)")!

final class App: NSObject, NSApplicationDelegate {
    let item = NSStatusBar.system.statusItem(withLength: NSStatusItem.variableLength)
    let popover = NSPopover()
    let web = WKWebView(frame: NSRect(x: 0, y: 0, width: 520, height: 760))
    var server: Process?
    var timer: Timer?
    let root: String = {
        if let p = try? String(contentsOfFile: NSHomeDirectory() + "/.ittai-dashboard-root", encoding: .utf8) {
            return p.trimmingCharacters(in: .whitespacesAndNewlines)
        }
        return Bundle.main.object(forInfoDictionaryKey: "IttaiRoot") as? String ?? ""
    }()

    func applicationDidFinishLaunching(_ n: Notification) {
        startServerIfNeeded()
        item.button?.image = NSImage(systemSymbolName: "gauge.medium", accessibilityDescription: "Ittai dashboard")
        item.button?.imagePosition = .imageLeft
        item.button?.title = ""
        item.button?.target = self
        item.button?.action = #selector(click(_:))
        item.button?.sendAction(on: [.leftMouseUp, .rightMouseUp])
        let vc = NSViewController(); vc.view = web
        popover.contentViewController = vc
        popover.behavior = .transient
        popover.contentSize = NSSize(width: 520, height: 760)
        web.load(URLRequest(url: base))
        timer = Timer.scheduledTimer(withTimeInterval: 15, repeats: true) { [weak self] _ in self?.poll() }
        DispatchQueue.main.asyncAfter(deadline: .now() + 1.5) { self.poll() }
        // Show the window once at launch so the icon is findable; if the icon is not on screen at all
        // (a full menu bar hides it), open the page in the browser instead so it is never silently lost.
        DispatchQueue.main.asyncAfter(deadline: .now() + 2.5) {
            if let b = self.item.button, let w = b.window, w.occlusionState.contains(.visible), w.frame.minX > 0 {
                self.popover.show(relativeTo: b.bounds, of: b, preferredEdge: .minY)
                NSApp.activate(ignoringOtherApps: true)
            } else { NSWorkspace.shared.open(base) }
        }
    }

    func serverUp() -> Bool {
        var ok = false
        let sem = DispatchSemaphore(value: 0)
        var req = URLRequest(url: base.appendingPathComponent("api/status")); req.timeoutInterval = 2
        URLSession.shared.dataTask(with: req) { d, _, _ in ok = d != nil; sem.signal() }.resume()
        _ = sem.wait(timeout: .now() + 3)
        return ok
    }

    func startServerIfNeeded() {
        if serverUp() { return }
        let p = Process()
        p.executableURL = URL(fileURLWithPath: "/usr/bin/env")
        p.arguments = ["python3", root + "/docs/dashboard/server.py"]
        p.environment = ["DASHBOARD_PORT": String(port), "PATH": "/usr/local/bin:/usr/bin:/bin"]
        try? p.run()
        server = p
    }

    // Count of client items waiting on Tim, from the same /api/status the page uses. Never leaves the machine.
    func poll() {
        URLSession.shared.dataTask(with: base.appendingPathComponent("api/status")) { d, _, _ in
            var title = " !"
            if let d = d, let j = try? JSONSerialization.jsonObject(with: d) as? [String: Any],
               let tim = j["tim"] as? [[String: Any]] {
                let n = tim.filter { ($0["client"] as? Bool) == true }.count
                title = n > 0 ? " \(n)" : ""
            }
            DispatchQueue.main.async { self.item.button?.title = title }
        }.resume()
    }

    @objc func click(_ s: NSStatusBarButton) {
        if NSApp.currentEvent?.type == .rightMouseUp {
            let m = NSMenu()
            m.addItem(withTitle: "Open in browser", action: #selector(openBrowser), keyEquivalent: "").target = self
            m.addItem(withTitle: "Reload", action: #selector(reload), keyEquivalent: "r").target = self
            m.addItem(.separator())
            m.addItem(withTitle: "Quit", action: #selector(quit), keyEquivalent: "q").target = self
            item.menu = m; item.button?.performClick(nil); item.menu = nil
            return
        }
        if popover.isShown { popover.performClose(nil) } else {
            web.reload()
            popover.show(relativeTo: s.bounds, of: s, preferredEdge: .minY)
            NSApp.activate(ignoringOtherApps: true)
        }
    }
    @objc func openBrowser() { NSWorkspace.shared.open(base) }
    @objc func reload() { startServerIfNeeded(); web.reload(); poll() }
    @objc func quit() { server?.terminate(); NSApp.terminate(nil) }
    func applicationWillTerminate(_ n: Notification) { server?.terminate() }
}

let app = NSApplication.shared
let delegate = App()
app.delegate = delegate
app.setActivationPolicy(.accessory)
app.run()
