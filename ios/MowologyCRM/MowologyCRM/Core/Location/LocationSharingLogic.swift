//
//  LocationSharingLogic.swift
//  MowologyCRM
//
//  Stopping location sharing from the phone. One tap, one confirmation line, and the phone
//  stops at once, even with no signal. The server is told now, or as soon as the phone is
//  back in range (offline: "queues and sends later", and the person is told).
//
//  Pure rules plus a small per-person flag store. Same rules as the Android app
//  (LocationSharing.kt) so the two phones behave alike.
//

import Foundation

enum LocationSharingLogic {

    enum State: Equatable { case on, off, unknown }

    // Copy. Plain words, no urgency; stopping is as easy as agreeing was.
    static let stopButton    = "Stop sharing my location"
    static let dialogTitle   = "Stop sharing your location?"
    static let dialogText    = "Your phone stops sharing now. You can turn it back on any time."
    static let dialogConfirm = "Stop sharing"
    static let dialogKeep    = "Keep sharing"
    static let doneSent      = "Sharing is off."
    static let doneQueued    = "Sharing is off on this phone. It will be recorded when you're back online."

    /// What to show. A stop made on this phone wins over any older "agreed" answer.
    static func state(current: Bool?, withdrawn: Bool, stoppedHere: Bool) -> State {
        if stoppedHere { return .off }
        if withdrawn { return .off }
        guard let current else { return .unknown }
        return current ? .on : .off
    }

    /// The device stop flag clears only once the server has confirmed the withdrawal
    /// AND now reports a newer agreement. A stale "agreed" answer read before the
    /// withdrawal arrived must not restart sharing.
    static func mayClearFlag(acknowledged: Bool, current: Bool?) -> Bool {
        acknowledged && current == true
    }
}

/// Per-person flags in UserDefaults. Keyed by user id so a shared phone never carries
/// one person's choice over to the next.
enum LocationSharingStore {
    private static func stoppedKey(_ id: Int) -> String { "mw_location_sharing_stopped_\(id)" }
    private static func ackKey(_ id: Int) -> String { "mw_location_sharing_stop_acked_\(id)" }

    static func stoppedHere(_ id: Int?, defaults: UserDefaults = .standard) -> Bool {
        guard let id else { return false }
        return defaults.bool(forKey: stoppedKey(id))
    }
    static func acknowledged(_ id: Int?, defaults: UserDefaults = .standard) -> Bool {
        guard let id else { return false }
        return defaults.bool(forKey: ackKey(id))
    }
    /// True while the server has not yet been told.
    static func waitingToSend(_ id: Int?, defaults: UserDefaults = .standard) -> Bool {
        stoppedHere(id, defaults: defaults) && !acknowledged(id, defaults: defaults)
    }
    static func markStopped(_ id: Int, defaults: UserDefaults = .standard) {
        defaults.set(true, forKey: stoppedKey(id))
        defaults.set(false, forKey: ackKey(id))
    }
    static func markAcknowledged(_ id: Int, defaults: UserDefaults = .standard) {
        defaults.set(true, forKey: ackKey(id))
    }
    /// The person agreed again on this phone (a newer agreement), or the server shows one.
    static func clear(_ id: Int, defaults: UserDefaults = .standard) {
        defaults.removeObject(forKey: stoppedKey(id))
        defaults.removeObject(forKey: ackKey(id))
    }
    static func clearIfAgreedAgain(_ id: Int?, current: Bool?, defaults: UserDefaults = .standard) {
        guard let id, LocationSharingLogic.mayClearFlag(acknowledged: acknowledged(id, defaults: defaults), current: current) else { return }
        clear(id, defaults: defaults)
    }
}
