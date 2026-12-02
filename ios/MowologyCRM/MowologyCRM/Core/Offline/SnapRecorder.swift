//
//  SnapRecorder.swift
//  MowologyCRM
//
//  The snap recorder, numbers layer (Tim, 2026-12-02). Shadow only: it watches how the receipt camera behaved and how the
//  reader's answer was treated, and sends numbers (no picture, no text, no values) to /api/snaps/submit.php so every
//  business's snaps can be compared. It never sits on the shutter's path, never blocks a snap or a filing, and every
//  failure is swallowed. Records wait in a small queue on the phone (cap 200), carry the time they happened, go up in
//  batches of 50 with idempotent ids, and are wiped on sign-out.
//  Rules and field list: SnapRecorderLogic.swift.
//

import Foundation

@MainActor
final class SnapRecorder {
    static let shared = SnapRecorder()

    private struct Ack: Decodable { let success: Bool? }

    private var queue = SnapQueue()
    private var client: APIClient?
    private var flushing = false
    private var loaded = false
    private var observing = false
    private var flushScheduled = false
    /// Snap ids of the photos the camera just handed over, in order (nil = a shot still being judged, no id yet).
    private var stagedCameraIds: [String?] = []
    /// Receipt queue id -> snap id, for the outcome and reader records. In memory only: after a relaunch the link is lost, which only means no outcome.
    private var byQueueId: [String: String] = [:]
    private let io = DispatchQueue(label: "ca.mowology.snap-recorder-io", qos: .utility)
    private let directory = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
        .appendingPathComponent("SnapRecorder", isDirectory: true)
    private var fileURL: URL { directory.appendingPathComponent("queue.json") }

    var pendingCount: Int { queue.count }

    func configure(apiClient: APIClient) {
        client = apiClient
        loadIfNeeded()
        guard !observing else { return }
        observing = true
        NotificationCenter.default.addObserver(forName: .mwPingQueueOnline, object: nil, queue: .main) { _ in
            Task { @MainActor in await SnapRecorder.shared.flush() }
        }
        // Battery saver switched off: send what waited.
        NotificationCenter.default.addObserver(forName: .NSProcessInfoPowerStateDidChange, object: nil, queue: .main) { _ in
            Task { @MainActor in await SnapRecorder.shared.flush() }
        }
    }

    // MARK: - Recording (all cheap; none can throw into the caller)

    func record(_ record: SnapRecord) {
        loadIfNeeded()
        guard queue.add(record) else { return }
        persist()
        scheduleFlush()
    }

    /// The camera closes with these photos, in order. The receipts screen binds them to queue ids a moment later.
    func stageCameraIds(_ ids: [String?]) { stagedCameraIds = ids }

    func takeStagedCameraIds() -> [String?] {
        defer { stagedCameraIds = [] }
        return stagedCameraIds
    }

    func bind(queueId: String, snapId: String) { byQueueId[queueId] = snapId }

    func snapId(forQueueId queueId: String?) -> String? {
        guard let queueId else { return nil }
        return byQueueId[queueId]
    }

    func recordOutcome(snapId: String, _ outcome: String, at: Date = Date()) {
        record(SnapRecordBuilder.outcome(snapId: snapId, at: at, outcome))
    }

    /// The person threw this one away (no more than once per snap).
    func recordDeleted(queueId: String?) {
        guard let queueId, let snap = byQueueId.removeValue(forKey: queueId) else { return }
        recordOutcome(snapId: snap, "deleted")
    }

    /// Filed: outcome, then what became of each field the reader gave.
    func recordFiled(queueId: String?, engine: String?, version: String?, fields: [String: String]) {
        guard let queueId, let snap = byQueueId.removeValue(forKey: queueId) else { return }
        let now = Date()
        recordOutcome(snapId: snap, "filed", at: now)
        record(SnapRecordBuilder.reader(snapId: snap, at: now, engine: engine, version: version, fields: fields))
    }

    // MARK: - Sign-out

    func wipe() {
        queue.wipe()
        loaded = true   // the file is being deleted: never reload the signed-out person's records from it
        stagedCameraIds = []
        byQueueId = [:]
        let url = fileURL
        io.async { try? FileManager.default.removeItem(at: url) }
    }

    // MARK: - Send

    private func scheduleFlush() {
        guard !flushScheduled else { return }
        flushScheduled = true
        DispatchQueue.main.asyncAfter(deadline: .now() + 5) { [weak self] in
            Task { @MainActor in
                self?.flushScheduled = false
                await self?.flush()
            }
        }
    }

    func flush() async {
        loadIfNeeded()
        // Battery saver: recording is a few bytes, sending can wait.
        guard !ProcessInfo.processInfo.isLowPowerModeEnabled else { return }
        guard !flushing, let client, client.isSignedIn else { return }
        let batch = queue.nextBatch(now: Date())
        guard !batch.isEmpty else { return }
        flushing = true
        defer { flushing = false }
        let ids = batch.map(\.id)
        do {
            // A 401 here must not sign the person out: this is a background measurement, not the session.
            let ack: Ack = try await client.request(.snapsSubmit,
                                                  body: ["device": Self.device(), "records": batch.map(\.wire)],
                                                  faultsAreTransient: true, signsOutOn401: false)
            if ack.success == false { queue.refused(ids, now: Date()) } else { queue.sent(ids) }
        } catch APIError.serverError {
            queue.refused(ids, now: Date())
        } catch {
            queue.failed(now: Date())
        }
        persist()
    }

    private func loadIfNeeded() {
        guard !loaded else { return }
        loaded = true
        if let data = try? Data(contentsOf: fileURL), let saved = try? JSONDecoder().decode(SnapQueue.self, from: data) {
            for r in saved.records { queue.add(r) }
        }
    }

    private func persist() {
        let snapshot = queue
        let url = fileURL, dir = directory
        io.async {
            try? FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
            if let data = try? JSONEncoder().encode(snapshot) { try? data.write(to: url, options: .atomic) }
        }
    }

    /// Phone class, not the phone: the model id, the OS major version and the app build. No install id, no name.
    private static func device() -> [String: Any] {
        var info = utsname()
        uname(&info)
        let model = withUnsafePointer(to: &info.machine) { $0.withMemoryRebound(to: CChar.self, capacity: 1) { String(cString: $0) } }
        return ["platform": "ios", "model_class": model,
                "os_major": ProcessInfo.processInfo.operatingSystemVersion.majorVersion,
                "app_version": Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "unknown",
                "build": Bundle.main.object(forInfoDictionaryKey: "CFBundleVersion") as? String ?? "unknown"]
    }
}
