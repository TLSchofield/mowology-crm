import Foundation

var failures = 0
func check(_ ok: Bool, _ what: String) { if !ok { failures += 1; print("FAIL: \(what)") } }
typealias L = LocationSharingLogic

check(L.state(current: true, withdrawn: false, stoppedHere: false) == .on, "agreed = on")
check(L.state(current: false, withdrawn: false, stoppedHere: false) == .off, "not agreed = off")
check(L.state(current: nil, withdrawn: false, stoppedHere: false) == .unknown, "no answer = unknown")
check(L.state(current: true, withdrawn: true, stoppedHere: false) == .off, "withdrawn = off")
check(L.state(current: true, withdrawn: false, stoppedHere: true) == .off, "stopped here beats stale agreed")
check(!L.mayClearFlag(acknowledged: false, current: true), "stale agreed must not clear before server knows")
check(!L.mayClearFlag(acknowledged: true, current: false), "no newer agreement yet")
check(L.mayClearFlag(acknowledged: true, current: true), "acked + newer agreement clears")

let d = UserDefaults(suiteName: "mw-loc-test-\(UUID().uuidString)")!
check(!LocationSharingStore.stoppedHere(7, defaults: d), "starts clear")
LocationSharingStore.markStopped(7, defaults: d)
check(LocationSharingStore.stoppedHere(7, defaults: d), "stopped")
check(LocationSharingStore.waitingToSend(7, defaults: d), "waiting to send until acked")
check(!LocationSharingStore.stoppedHere(8, defaults: d), "another person unaffected")
LocationSharingStore.clearIfAgreedAgain(7, current: true, defaults: d)
check(LocationSharingStore.stoppedHere(7, defaults: d), "stale agreed does not clear while waiting")
LocationSharingStore.markAcknowledged(7, defaults: d)
check(!LocationSharingStore.waitingToSend(7, defaults: d), "acked = sent")
LocationSharingStore.clearIfAgreedAgain(7, current: false, defaults: d)
check(LocationSharingStore.stoppedHere(7, defaults: d), "still stopped until newer agreement")
LocationSharingStore.clearIfAgreedAgain(7, current: true, defaults: d)
check(!LocationSharingStore.stoppedHere(7, defaults: d), "cleared after newer agreement")
check(!LocationSharingStore.stoppedHere(nil, defaults: d), "nil user safe")

if failures > 0 { print("\(failures) failed"); exit(1) }
print("LocationSharingTests ok")
