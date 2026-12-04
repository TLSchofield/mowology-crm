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

    /// Read the queue file off the shutter's path's critical moment: the camera calls this before building a record so the
    /// cost is measured (recorder_overhead_ms) rather than hidden.
    func warm() { loadIfNeeded() }

    /// A new shot: the row goes out at once, late facts follow as updates.
    func begin(_ record: SnapRecord) {
        loadIfNeeded()
        guard queue.addRow(record) else { return }
        persist()
        scheduleFlush()
    }

    private func add(_ u: SnapUpdate) {
        loadIfNeeded()
        guard queue.addUpdate(u) else { return }
        persist()
        scheduleFlush()
    }

    /// The person re-shot within 10 s: the earlier snap was probably bad.
    func markRetaken(recordId: String) { add(.make(recordId: recordId, at: Date(), outcome: "retaken_10s")) }

    /// The camera closes with these photos, in order. The receipts screen binds them to queue ids a moment later.
    func stageCameraIds(_ ids: [String?]) { stagedCameraIds = ids }

    func takeStagedCameraIds() -> [String?] {
        defer { stagedCameraIds = [] }
        return stagedCameraIds
    }

    func bind(queueId: String, recordId: String) {
        loadIfNeeded()
        queue.link(queueId: queueId, recordId: recordId, atMs: Int64(Date().timeIntervalSince1970 * 1000))
        persist()
    }

    /// Thrown away in the camera session (never reached the receipts screen). The iPhone has no Undo window to wait for.
    func recordDeleted(recordId: String) { add(.make(recordId: recordId, at: Date(), outcome: "deleted")) }

    /// The person threw this one away on the receipts screen.
    func recordDeleted(queueId: String?) {
        loadIfNeeded()
        guard let queueId, let id = queue.takeLink(queueId: queueId) else { return }
        add(.make(recordId: id, at: Date(), outcome: "deleted"))
    }

    /// Filed: outcome and what became of each field the reader gave.
    func recordFiled(queueId: String?, engine: String?, version: String?, fields: [String: String]) {
        loadIfNeeded()
        guard let queueId, let id = queue.takeLink(queueId: queueId) else { return }
        add(.make(recordId: id, at: Date(), outcome: "filed", engine: engine, version: version, fields: fields))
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
        struct Result: Decodable { let status: String; let error: String? }
        let success: Bool?
        let results: [Result]?
    }

    func flush() async {
        loadIfNeeded()
        queue.prune(now: Date())
        // Battery saver: recording is a few bytes, sending can wait.
        guard !ProcessInfo.processInfo.isLowPowerModeEnabled else { return }
        guard !flushing, let client, client.isSignedIn else { return }
        let batch = queue.nextBatch(now: Date())
        guard !batch.isEmpty else { return }
        flushing = true
        defer {
            flushing = false
            // More waiting (a batch is 50), or backing off, or an update waiting for its row: come back by ourselves.
            if let wait = queue.waitSeconds(now: Date()) { scheduleFlush(after: max(5, wait + 1)) }
        }
        do {
            // A 401 here must not sign the person out: this is a background measurement, not the session.
            let answer: Answer = try await client.request(.snapsSubmit, body: ["records": batch.map(\.wire)],
                                                          faultsAreTransient: true, signsOutOn401: false)
            guard answer.success == true, let results = answer.results else {
                queue.refused(batch, now: Date()); persist(); return
            }
            // Answers come back in the order sent. 429 (rate_limited) arrives as an error, so the batch is kept and resent:
            // rows then answer duplicate and updates fill nothing twice.
            queue.apply(results.map { SnapResult(status: $0.status, error: $0.error) }, to: batch, now: Date())
        } catch APIError.serverError {
            queue.refused(batch, now: Date())
        } catch {
            queue.failed(now: Date())
        }
        persist()
    }

    private func loadIfNeeded() {
        guard !loaded else { return }
        loaded = true
        if let data = try? Data(contentsOf: fileURL), let saved = try? JSONDecoder().decode(SnapQueue.self, from: data) {
            queue = saved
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

    /// The hardware label (iPhone15,2): a model, never a person's device name. Not an install id.
    static let deviceModel: String? = {
        var size = 0
        sysctlbyname("hw.machine", nil, &size, nil, 0)
        guard size > 0 else { return nil }
        var buf = [CChar](repeating: 0, count: size)
        sysctlbyname("hw.machine", &buf, &size, nil, 0)
        let m = String(cString: buf).replacingOccurrences(of: ",", with: ".")
        return m.range(of: "^[A-Za-z0-9._-]{1,24}$", options: .regularExpression) != nil ? m : nil
    }()

    /// The app build.
    static var build: String? { Bundle.main.object(forInfoDictionaryKey: "CFBundleVersion") as? String }
}
