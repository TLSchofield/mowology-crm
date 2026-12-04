// Ittai Dashboard: a normal Mac app (Dock icon + window). Starts docs/dashboard/server.py on 127.0.0.1:8765 if it
// is not running, shows the page, and puts the count of client items waiting on Tim on the Dock icon as a badge.
// Local only: it only talks to 127.0.0.1. Build: docs/dashboard/mac-app/build.sh
import Cocoa
import WebKit

let port = 8765
let base = URL(string: "http://127.0.0.1:\(port)")!

final class App: NSObject, NSApplicationDelegate {
    var window: NSWindow!
    let web = WKWebView(frame: .zero)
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
        window = NSWindow(contentRect: NSRect(x: 0, y: 0, width: 1100, height: 860),
                          styleMask: [.titled, .closable, .miniaturizable, .resizable],
                          backing: .buffered, defer: false)
        window.title = "Ittai dashboard"
        window.contentView = web
        window.setFrameAutosaveName("IttaiDashboardWindow")
        window.center()
        window.makeKeyAndOrderFront(nil)
        web.load(URLRequest(url: base))
        buildMenu()
        NSApp.activate(ignoringOtherApps: true)
        timer = Timer.scheduledTimer(withTimeInterval: 15, repeats: true) { [weak self] _ in self?.poll() }
        DispatchQueue.main.asyncAfter(deadline: .now() + 1.5) { self.poll() }
    }

    func buildMenu() {
        let main = NSMenu(); let appItem = NSMenuItem(); main.addItem(appItem)
        let appMenu = NSMenu()
        appMenu.addItem(withTitle: "Reload", action: #selector(reload), keyEquivalent: "r").target = self
        appMenu.addItem(withTitle: "Open in browser", action: #selector(openBrowser), keyEquivalent: "").target = self
        appMenu.addItem(.separator())
        appMenu.addItem(withTitle: "Quit Ittai Dashboard", action: #selector(quit), keyEquivalent: "q").target = self
        appItem.submenu = appMenu
        NSApp.mainMenu = main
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

    // Client items waiting on Tim -> red badge on the Dock icon. Same /api/status the page uses; never leaves the machine.
    func poll() {
        URLSession.shared.dataTask(with: base.appendingPathComponent("api/status")) { d, _, _ in
            var badge = "!"
            if let d = d, let j = try? JSONSerialization.jsonObject(with: d) as? [String: Any],
               let tim = j["tim"] as? [[String: Any]] {
                let n = tim.filter { ($0["client"] as? Bool) == true }.count
                badge = n > 0 ? String(n) : ""
            }
            DispatchQueue.main.async { NSApp.dockTile.badgeLabel = badge }
        }.resume()
    }

    @objc func openBrowser() { NSWorkspace.shared.open(base) }
    @objc func reload() { startServerIfNeeded(); web.reload(); poll() }
    @objc func quit() { NSApp.terminate(nil) }
    func applicationShouldTerminateAfterLastWindowClosed(_ s: NSApplication) -> Bool { false }
    func applicationShouldHandleReopen(_ s: NSApplication, hasVisibleWindows f: Bool) -> Bool {
        if !f { window.makeKeyAndOrderFront(nil); web.reload() }
        return true
    }
    func applicationWillTerminate(_ n: Notification) { server?.terminate() }
}

let app = NSApplication.shared
let delegate = App()
app.delegate = delegate
app.setActivationPolicy(.regular)
app.run()
