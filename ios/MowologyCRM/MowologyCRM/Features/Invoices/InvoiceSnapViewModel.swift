//
//  InvoiceSnapViewModel.swift
//  MowologyCRM
//
//  The state behind Add > Snap an invoice. Pages being gathered sit in memory until "Send": then they are written to
//  the phone's queue (InvoiceSnapStore) before the screen says they are saved, and InvoiceSnapSender sends them when
//  there is signal. Reading and review need signal; capture does not.
//

import SwiftUI
import UIKit

@MainActor
final class InvoiceSnapViewModel: ObservableObject {

    struct DraftPage: Identifiable {
        let id = UUID()
        let data: Data
        let ext: String
        var isPDF: Bool { ext == "pdf" }
    }

    @Published var draft: [DraftPage] = []
    @Published private(set) var waiting: [InvoiceSnapStore.Snap] = []
    @Published private(set) var batches: [InvoiceSnapLogic.Batch] = []
    @Published private(set) var loading = false
    @Published private(set) var loadFailed = false
    @Published var reviewing: InvoiceSnapLogic.Batch?
    @Published var edits: [InvoiceSnapLogic.Edit] = []
    @Published private(set) var busy = false
    /// Photos still being loaded from the library: Send and capture wait, so one pick is never split across invoices.
    @Published var importing = 0
    @Published var message: String?
    @Published private(set) var messageIsError = false

    private let authSession: AuthSession
    private let api: APIClient

    init(authSession: AuthSession) {
        self.authSession = authSession
        self.api = APIClient(authSession: authSession)
    }

    private var owner: Int { authSession.user?.id ?? 0 }

    var hasPending: Bool { waiting.contains { $0.state == InvoiceSnapLogic.statePending } }
    var readyBatches: [InvoiceSnapLogic.Batch] { batches.filter { $0.status == "ready" || $0.status == "nothing" } }
    var online: Bool { InvoiceSnapSender.shared.online }
    var canAddPage: Bool { draft.count < InvoiceSnapLogic.maxPages }

    private func say(_ text: String?, error: Bool = false) { message = text; messageIsError = error }

    // MARK: - Looking again

    func start() async {
        InvoiceSnapSender.shared.configure(authSession: authSession)
        await reload()
        if hasPending { await InvoiceSnapSender.shared.drain(); await reload() }
    }

    /// Re-reads the phone's queue and asks the server what is ready. Quiet: a failed look only shows the offline line.
    func reload() async {
        waiting = InvoiceSnapStore.list(owner: owner)
        loading = true
        let res = await api.invoiceLearnGet()
        loading = false
        loadFailed = !(200...299).contains(res.code)
        if !loadFailed { batches = InvoiceSnapLogic.parseOpen(res.json) }
    }

    /// While a snap is sending, look again every few seconds so it moves to "Ready for you" without leaving the screen.
    func keepFresh() async {
        var hadWaiting = !InvoiceSnapStore.list(owner: owner).isEmpty
        while !Task.isCancelled {
            try? await Task.sleep(nanoseconds: InvoiceSnapLogic.refreshSeconds * 1_000_000_000)
            if Task.isCancelled { return }
            let now = InvoiceSnapStore.list(owner: owner)
            let pending = now.contains { $0.state == InvoiceSnapLogic.statePending }
            // The last one just went: show what the server read.
            if reviewing == nil && !busy && (pending || (hadWaiting && now.isEmpty)) { await reload() }
            hadWaiting = !now.isEmpty
        }
    }

    // MARK: - Gathering pages

    func add(images: [UIImage]) {
        var skipped = false
        for image in images {
            guard canAddPage else { skipped = true; break }
            if let data = Self.jpeg(image) { draft.append(DraftPage(data: data, ext: "jpg")) }
        }
        if skipped { say(InvoiceSnapLogic.tooManyPages, error: true) }
    }

    func add(imageData: Data) {
        guard canAddPage else { say(InvoiceSnapLogic.tooManyPages, error: true); return }
        guard let image = UIImage(data: imageData), let data = Self.jpeg(image) else { say("Photos and PDFs only.", error: true); return }
        draft.append(DraftPage(data: data, ext: "jpg"))
    }

    func add(fileAt url: URL) {
        guard canAddPage else { say(InvoiceSnapLogic.tooManyPages, error: true); return }
        let scoped = url.startAccessingSecurityScopedResource()
        defer { if scoped { url.stopAccessingSecurityScopedResource() } }
        guard let data = try? Data(contentsOf: url) else { say("I couldn't open that file. Try another.", error: true); return }
        if url.pathExtension.lowercased() == "pdf" {
            guard data.count <= InvoiceSnapLogic.maxBytes else { say("That PDF is over 10 MB. Try a smaller one.", error: true); return }
            draft.append(DraftPage(data: data, ext: "pdf"))
        } else {
            add(imageData: data)
        }
    }

    func remove(_ page: DraftPage) { draft.removeAll { $0.id == page.id } }

    /// A page for the server: long edge 2400 px, JPEG. Large enough to read small print, far under 10 MB.
    static func jpeg(_ image: UIImage) -> Data? {
        let longest = max(image.size.width, image.size.height)
        guard longest > 0 else { return nil }
        let scale = min(1, 2400 / longest)
        let size = CGSize(width: image.size.width * scale, height: image.size.height * scale)
        let format = UIGraphicsImageRendererFormat.default()
        format.scale = 1
        let flat = UIGraphicsImageRenderer(size: size, format: format).image { _ in image.draw(in: CGRect(origin: .zero, size: size)) }
        return flat.jpegData(compressionQuality: 0.8)
    }

    // MARK: - Sending

    func send() async {
        let uid = owner
        guard uid > 0, !draft.isEmpty else { return }
        let key = InvoiceSnapLogic.newKey(ownerId: uid, nowMs: Int64(Date().timeIntervalSince1970 * 1000), rand: UInt64.random(in: 0..<1_000_000_000))
        guard InvoiceSnapStore.queue(owner: uid, key: key, pages: draft.map { ($0.data, $0.ext) }) != nil else {
            say("I couldn't keep those pages. Try again.", error: true)
            return
        }
        draft.removeAll()
        say("Got it. It shows under Ready for you here as soon as it's read.")
        waiting = InvoiceSnapStore.list(owner: uid)
        Task { await InvoiceSnapSender.shared.drain(); await reload() }
    }

    func retry(_ snap: InvoiceSnapStore.Snap) async {
        InvoiceSnapStore.retry(snap)
        waiting = InvoiceSnapStore.list(owner: owner)
        await InvoiceSnapSender.shared.drain()
        await reload()
    }

    func discard(_ snap: InvoiceSnapStore.Snap) {
        InvoiceSnapStore.discard(snap)
        waiting = InvoiceSnapStore.list(owner: owner)
    }

    // MARK: - Review

    func review(_ batch: InvoiceSnapLogic.Batch) {
        reviewing = batch
        edits = InvoiceSnapLogic.editsFor(batch.rows)
        say(nil)
    }

    func closeReview() { reviewing = nil; say(nil) }

    func confirm() async {
        guard let batch = reviewing, !busy else { return }
        busy = true
        say(nil)
        let res = await api.invoiceLearnAction(InvoiceSnapLogic.confirmBody(batchId: batch.id, edits: edits))
        busy = false
        if (200...299).contains(res.code), (res.json?["success"] as? Bool) == true {
            let added = (res.json?["added"] as? NSNumber)?.intValue ?? 0
            let already = (res.json?["already"] as? NSNumber)?.intValue ?? 0
            reviewing = nil
            say(InvoiceSnapLogic.confirmedWords(added: added, already: already))
            await reload()
        } else if res.code == 0 {
            say("I couldn't reach the server. Check your signal and try again.", error: true)
        } else {
            let server = (res.json?["error"] as? String) ?? (res.json?["message"] as? String)
            say(InvoiceSnapLogic.isPlain(server) ? server : "I couldn't add them. Try again.", error: true)
        }
    }

    func discard(_ batch: InvoiceSnapLogic.Batch) async {
        _ = await api.invoiceLearnAction(["action": "discard", "id": batch.id])
        if reviewing?.id == batch.id { reviewing = nil }
        await reload()
    }
}
