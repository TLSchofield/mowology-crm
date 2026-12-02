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

    private var queue = SnapQueue()
    private var client: APIClient?
    private var flushing = false
    private var loaded = false
    private var observing = false
    private var flushScheduled = false
    /// Snap ids of the photos the camera just handed over, in order (nil = a shot still being judged, no id yet).
    private var stagedCameraIds: [String?] = []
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

    /// A new shot: kept for now, open until its outcome is known.
    func begin(_ record: SnapRecord) {
        loadIfNeeded()
        guard queue.begin(record) else { return }
        persist()
    }

    /// The person re-shot within 10 s: the earlier snap was probably bad.
    func markRetaken(recordId: String) { change(recordId, outcome: "retaken_10s", close: false) }

    /// The camera closes with these photos, in order. The receipts screen binds them to queue ids a moment later.
    func stageCameraIds(_ ids: [String?]) { stagedCameraIds = ids }

    func takeStagedCameraIds() -> [String?] {
        defer { stagedCameraIds = [] }
        return stagedCameraIds
    }

    func bind(queueId: String, recordId: String) {
        loadIfNeeded()
        queue.link(queueId: queueId, recordId: recordId)
        persist()
    }

    /// Thrown away in the camera session (never reached the receipts screen).
    func recordDeleted(recordId: String) { change(recordId, outcome: "deleted", close: true) }

    /// The person threw this one away on the receipts screen.
    func recordDeleted(queueId: String?) {
        loadIfNeeded()
        guard let queueId, let id = queue.takeLink(queueId: queueId) else { return }
        change(id, outcome: "deleted", close: true)
    }

    /// Filed: outcome and what became of each field the reader gave, in the one record, complete.
    func recordFiled(queueId: String?, engine: String?, version: String?, fields: [String: String]) {
        loadIfNeeded()
        guard let queueId, let id = queue.takeLink(queueId: queueId) else { return }
        queue.update(id) { r in
            r.outcome = "filed"
            SnapRecordBuilder.setReader(&r, engine: engine, version: version, fields: fields)
        }
        queue.close(id)
        persist()
        scheduleFlush()
    }

    private func change(_ id: String, outcome: String, close: Bool) {
        loadIfNeeded()
        queue.update(id) { $0.outcome = outcome }
        if close { queue.close(id); scheduleFlush() }
        persist()
    }

    // MARK: - Sign-out

    func wipe() {
        queue.wipe()
        loaded = true   // the file is being deleted: never reload the signed-out person's records from it
        stagedCameraIds = []
        let url = fileURL
        io.async { try? FileManager.default.removeItem(at: url) }
    }

    // MARK: - Send

    private func scheduleFlush(after delay: TimeInterval = 5) {
        guard !flushScheduled else { return }
        flushScheduled = true
        DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in
            Task { @MainActor in
                self?.flushScheduled = false
                await self?.flush()
            }
        }
    }

    private struct Answer: Decodable {
        struct Result: Decodable { let recordId: String?; let status: String
            enum CodingKeys: String, CodingKey { case recordId = "record_id", status } }
        let success: Bool?
        let results: [Result]?
    }

    func flush() async {
        loadIfNeeded()
        queue.closeStale(now: Date())
        // Battery saver: recording is a few bytes, sending can wait.
        guard !ProcessInfo.processInfo.isLowPowerModeEnabled else { return }
        guard !flushing, let client, client.isSignedIn else { return }
        let batch = queue.nextBatch(now: Date())
        guard !batch.isEmpty else { return }
        flushing = true
        defer {
            flushing = false
            // More waiting (a batch is 50), or backing off: come back by ourselves.
            if queue.readyCount > 0 { scheduleFlush(after: max(5, (queue.retryAfter?.timeIntervalSinceNow ?? 0) + 1)) }
        }
        let ids = batch.map(\.recordId)
        do {
            // A 401 here must not sign the person out: this is a background measurement, not the session.
            let answer: Answer = try await client.request(.snapsSubmit, body: ["records": batch.map(\.wire)],
                                                          faultsAreTransient: true, signsOutOn401: false)
            guard answer.success == true, let results = answer.results else {
                queue.refused(ids, now: Date()); persist(); return
            }
            queue.sent(results.filter { $0.status == "stored" || $0.status == "duplicate" }.compactMap(\.recordId))
            queue.rejected(results.filter { $0.status == "rejected" }.compactMap(\.recordId))
            // rate_limited, or an id the answer left out: kept, sent again later.
            if results.contains(where: { $0.status == "rate_limited" }) { queue.failed(now: Date()) }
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
            for r in saved.open + saved.ready { queue.begin(r) }
            for r in saved.ready { queue.close(r.recordId) }
            for (queueId, id) in saved.links { queue.link(queueId: queueId, recordId: id) }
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

    /// The app build, the only identifying label sent (no install id, no model id, no OS version).
    static var build: String? { Bundle.main.object(forInfoDictionaryKey: "CFBundleVersion") as? String }
}
