import XCTest

/// Autonomous walker for the installed Ittai iPhone app.
/// Steps arrive as JSON in the TEST_RUNNER_WALK_STEPS environment variable (see ../walk.sh).
/// Each step is one object: {"dump":true} | {"shot":"name"} | {"tap":"label"} | {"type":"text","into":"label"}
/// | {"wait":seconds} | {"swipe":"up|down"} | {"launch":true} | {"alert":"Allow"}.
/// Output lines start with "WALK|" so the shell script can pick them out of the xcodebuild log.
final class WalkTests: XCTestCase {
    let appID = "ca.mowology.crm-field"

    func testWalk() throws {
        continueAfterFailure = true
        let raw = ProcessInfo.processInfo.environment["WALK_STEPS"] ?? "[{\"launch\":true},{\"dump\":true}]"
        guard let data = raw.data(using: .utf8),
              let steps = try JSONSerialization.jsonObject(with: data) as? [[String: Any]] else {
            XCTFail("WALK_STEPS is not a JSON array of objects"); return
        }
        let app = XCUIApplication(bundleIdentifier: appID)
        let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")
        for (i, s) in steps.enumerated() {
            let tag = "step \(i + 1)"
            if s["launch"] != nil {
                app.launch(); say("\(tag) launched")
            } else if let secs = s["wait"] as? Double {
                Thread.sleep(forTimeInterval: secs); say("\(tag) waited \(secs)s")
            } else if s["dump"] != nil {
                let sm = summary(app); say("\(tag) screen:\n" + (sm.isEmpty ? String(app.debugDescription.prefix(6000)) : sm))
            } else if let name = s["shot"] as? String {
                let a = XCTAttachment(screenshot: app.screenshot()); a.name = name; a.lifetime = .keepAlways
                add(a); say("\(tag) screenshot \(name)")
            } else if let label = s["tap"] as? String {
                if let el = find(app, label) { el.tap(); say("\(tag) tapped '\(label)'") }
                else { XCTFail("\(tag) nothing found for '\(label)'"); say("\(tag) NOT FOUND '\(label)'\n" + summary(app)) }
            } else if let text = s["type"] as? String, let into = s["into"] as? String {
                if let el = find(app, into) { el.tap(); el.typeText(text); say("\(tag) typed into '\(into)'") }
                else { XCTFail("\(tag) no field '\(into)'"); say("\(tag) NO FIELD '\(into)'") }
            } else if let dir = s["swipe"] as? String {
                dir == "down" ? app.swipeDown() : app.swipeUp(); say("\(tag) swiped \(dir)")
            } else if let button = s["alert"] as? String {
                let b = springboard.alerts.buttons[button]
                if b.waitForExistence(timeout: 5) { b.tap(); say("\(tag) alert '\(button)' tapped") }
                else { say("\(tag) no alert button '\(button)'") }
            } else {
                say("\(tag) unknown step \(s)")
            }
        }
    }

    private func find(_ app: XCUIApplication, _ label: String) -> XCUIElement? {
        let candidates: [XCUIElement] = [
            app.buttons[label], app.staticTexts[label], app.textFields[label], app.secureTextFields[label],
            app.switches[label], app.links[label], app.tabBars.buttons[label], app.otherElements[label],
            app.buttons.containing(NSPredicate(format: "label CONTAINS[c] %@", label)).firstMatch,
            app.staticTexts.containing(NSPredicate(format: "label CONTAINS[c] %@", label)).firstMatch,
        ]
        let deadline = Date().addingTimeInterval(10)
        while Date() < deadline {
            for c in candidates where c.exists { return c }
            Thread.sleep(forTimeInterval: 0.5)
        }
        return nil
    }

    private func summary(_ app: XCUIApplication) -> String {
        var lines: [String] = []
        for type in [XCUIElement.ElementType.button, .textField, .secureTextField, .staticText, .switch, .tab, .link, .image] {
            let q = app.descendants(matching: type)
            let n = min(q.count, 60)
            for i in 0..<n {
                let e = q.element(boundBy: i)
                guard e.exists, e.isHittable || type == .staticText else { continue }
                let l = e.label.replacingOccurrences(of: "\n", with: " ")
                if l.isEmpty && e.identifier.isEmpty { continue }
                lines.append("  [\(type.rawValue)] '\(l)' id='\(e.identifier)' frame=\(Int(e.frame.minX)),\(Int(e.frame.minY)) \(Int(e.frame.width))x\(Int(e.frame.height))")
            }
        }
        return lines.joined(separator: "\n")
    }

    private func say(_ s: String) { print("WALK| " + s) }
}
