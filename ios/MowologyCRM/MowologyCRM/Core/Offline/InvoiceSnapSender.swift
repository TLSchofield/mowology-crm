//
//  InvoiceSnapSender.swift
//  MowologyCRM
//
//  Sends the queued invoice photos (InvoiceSnapStore) when there is signal. The server reads them in the same
//  request and answers with the proposals; the screen fetches them again for review, so nothing here has to
//  remember the answer. A retry with the same client_key is the same invoice on the server, so a lost answer
//  never reads it twice. Only the signed-in person's folders are sent; a missing session keeps the pages.
//  Drains on reconnect, when the app comes forward and when the screen opens; backs off 30 s, 60 s, 90 s ... (cap 2 min).
//

import Foundation
import Network

@MainActor
final class InvoiceSnapSender: ObservableObject {

    static let shared = InvoiceSnapSender()

    /// Bumps whenever a send finishes, so an open screen looks again at once.
    @Published private(set) var changes = 0
    @Published private(set) var isSending = false
    @Published private(set) var online = true

    private var api: APIClient?
    private weak var boundSession: AuthSession?
    /// Asked to drain while one was running: it goes round again so a snap queued mid-send is never left waiting.
    private var drainAgain = false
    /// Folders whose state could not be saved this run: skipped, never re-sent behind the owner's back.
    private var halted: Set<String> = []
    private let monitor = NWPathMonitor()
    private var monitorStarted = false
    private var retryTask: Task<Void, Never>?
    private var failures = 0

    private init() {}

    /// Call once the session exists (safe to repeat). Starts watching the network.
    func configure(authSession: AuthSession) {
        if api == nil || boundSession !== authSession {
            api = APIClient(authSession: authSession)
            boundSession = authSession
            halted = []
        }
        guard !monitorStarted else { return }
        monitorStarted = true
        monitor.pathUpdateHandler = { [weak self] path in
            let up = path.status == .satisfied
            Task { @MainActor [weak self] in
                guard let self else { return }
                self.online = up
                if up { await self.drain() }
            }
        }
        monitor.start(queue: DispatchQueue(label: "mw.invoicesnap.monitor", qos: .utility))
    }

    /// Sends every waiting snap of the signed-in person, oldest first. One failing snap never blocks the next.
    func drain() async {
        if isSending { drainAgain = true; return }
        guard let api, api.isSignedIn, let owner = api.currentUserId else { return }
        isSending = true
        var again = false
        defer {
            isSending = false
            changes += 1
            if again { scheduleRetry() } else { failures = 0 }
        }
        repeat {
            drainAgain = false
            if await sendRound(api: api, owner: owner) { again = true }
        } while drainAgain && api.currentUserId == owner
    }

    /// One pass over the waiting snaps. True when something should be tried again later.
    private func sendRound(api: APIClient, owner: Int) async -> Bool {
        var again = false
        for snap in InvoiceSnapStore.list(owner: owner) where snap.state == InvoiceSnapLogic.statePending && !halted.contains(snap.key) {
            guard api.isSignedIn, api.currentUserId == owner else { return again }   // signed out or switched mid-drain
            let sizes = snap.pages.map { (try? $0.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? 0 }
            if InvoiceSnapLogic.tooBig(sizes) {
                setState(snap, InvoiceSnapLogic.stateRefused, InvoiceSnapLogic.tooBigWords)
                continue
            }
            let pages: [(data: Data, filename: String, mimeType: String)] = await Task.detached(priority: .utility) {
                snap.pages.compactMap { url in
                    guard let d = try? Data(contentsOf: url) else { return nil }
                    return (d, url.lastPathComponent, InvoiceSnapLogic.mimeType(forExtension: url.pathExtension))
                }
            }.value
            guard pages.count == snap.pages.count else {   // a page file is gone: nothing honest to send
                setState(snap, InvoiceSnapLogic.stateRefused, "A page is missing from this one. Throw it away and snap it again.")
                continue
            }
            let res = await api.invoiceLearnUpload(pages: pages, clientKey: snap.key)
            guard api.currentUserId == owner else { return again }   // the answer is for someone who has signed out
            switch InvoiceSnapLogic.outcome(code: res.code, json: res.json) {
            case .done:
                InvoiceSnapStore.markSent(snap)
            case .readFailed:
                let err = (res.json?["batch"] as? [String: Any])?["error"] as? String
                setState(snap, InvoiceSnapLogic.stateFailed, InvoiceSnapLogic.isPlain(err) ? err : nil)
            case .refused:
                let msg = (res.json?["error"] as? String) ?? (res.json?["message"] as? String)
                setState(snap, InvoiceSnapLogic.stateRefused, InvoiceSnapLogic.isPlain(msg) ? msg : nil)
            case .retry:
                again = true
            }
        }
        return again
    }

    /// Saves a terminal state. If the phone cannot write it, the snap is held back for this run instead of being sent again.
    private func setState(_ snap: InvoiceSnapStore.Snap, _ state: String, _ detail: String?) {
        if !InvoiceSnapStore.write(dir: snap.dir, state: state, detail: detail) { halted.insert(snap.key) }
    }

    private func scheduleRetry() {
        failures += 1
        let wait = UInt64(min(30 * failures, 120))
        retryTask?.cancel()
        retryTask = Task { [weak self] in
            try? await Task.sleep(nanoseconds: wait * 1_000_000_000)
            guard !Task.isCancelled else { return }
            await self?.drain()
        }
    }

    /// Sign-out: stop any waiting retry. (The folders themselves are wiped by InvoiceSnapStore.wipeAll.)
    func reset() {
        retryTask?.cancel()
        retryTask = nil
        failures = 0
        changes += 1
    }
}
