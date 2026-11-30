//
//  InvoiceSnapStore.swift
//  MowologyCRM
//
//  The phone-side queue for photographed invoices: one folder per invoice under
//  Application Support/InvoiceSnaps/<user>/<key>/ holding the pages (p1.jpg, p2.pdf...) and state.json.
//  Application Support is not purgeable (see QueueStorage). One user never sees or sends another's, and
//  a sign-out wipes everything (wipeAll). A folder goes only after the server has the pages, or when the
//  owner throws it away. The folder name is the client_key: a retry is the same invoice on the server.
//

import Foundation

enum InvoiceSnapStore {

    struct Snap: Identifiable, Equatable {
        let key: String
        let dir: URL
        let state: String
        let detail: String?
        let pages: [URL]
        var id: String { key }
    }

    private static var base: URL {
        let appSupport = (try? FileManager.default.url(for: .applicationSupportDirectory, in: .userDomainMask,
                                                       appropriateFor: nil, create: true))
            ?? FileManager.default.temporaryDirectory
        return appSupport.appendingPathComponent("InvoiceSnaps", isDirectory: true)
    }

    private static func root(_ owner: Int) -> URL { base.appendingPathComponent("\(owner)", isDirectory: true) }

    /// Writes the pages and marks the folder pending. Nil when there are no pages, too many, or any write failed
    /// (nothing is left half-written, so the screen never says "Saved on your phone" for pages that are not).
    static func queue(owner: Int, key: String, pages: [(data: Data, ext: String)]) -> Snap? {
        guard owner > 0, !pages.isEmpty, pages.count <= InvoiceSnapLogic.maxPages else { return nil }
        let fm = FileManager.default
        let dir = root(owner).appendingPathComponent(key, isDirectory: true)
        do {
            try fm.createDirectory(at: dir, withIntermediateDirectories: true)
            for (i, p) in pages.enumerated() {
                let url = dir.appendingPathComponent(InvoiceSnapLogic.pageFileName(index: i, ext: p.ext))
                try p.data.write(to: url, options: [.atomic, .completeFileProtectionUntilFirstUserAuthentication])
            }
            guard write(dir: dir, state: InvoiceSnapLogic.statePending, detail: nil) else { throw CocoaError(.fileWriteUnknown) }
        } catch {
            try? fm.removeItem(at: dir)
            return nil
        }
        return read(dir)
    }

    @discardableResult
    static func write(dir: URL, state: String, detail: String?) -> Bool {
        let obj: [String: Any] = ["state": state, "detail": detail ?? NSNull()]
        guard let data = try? JSONSerialization.data(withJSONObject: obj) else { return false }
        do {
            try data.write(to: dir.appendingPathComponent("state.json"),
                           options: [.atomic, .completeFileProtectionUntilFirstUserAuthentication])
            return true
        } catch { return false }
    }

    private static func read(_ dir: URL) -> Snap? {
        guard let data = try? Data(contentsOf: dir.appendingPathComponent("state.json")),
              let st = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any],
              let state = st["state"] as? String else { return nil }
        let files = (try? FileManager.default.contentsOfDirectory(at: dir, includingPropertiesForKeys: nil)) ?? []
        let pages = files.filter { InvoiceSnapLogic.pageNumber(of: $0.lastPathComponent) != nil }
            .sorted { (InvoiceSnapLogic.pageNumber(of: $0.lastPathComponent) ?? 0) < (InvoiceSnapLogic.pageNumber(of: $1.lastPathComponent) ?? 0) }
        let detail = (st["detail"] as? String).flatMap { $0.isEmpty ? nil : $0 }
        return Snap(key: dir.lastPathComponent, dir: dir, state: state, detail: detail, pages: pages)
    }

    /// This person's folders still on the phone (pending, failed, refused), oldest first.
    static func list(owner: Int) -> [Snap] {
        let dirs = (try? FileManager.default.contentsOfDirectory(at: root(owner), includingPropertiesForKeys: [.isDirectoryKey])) ?? []
        return dirs.compactMap(read).sorted { $0.key < $1.key }
    }

    static func markSent(_ snap: Snap) { try? FileManager.default.removeItem(at: snap.dir) }
    static func discard(_ snap: Snap) { try? FileManager.default.removeItem(at: snap.dir) }
    static func retry(_ snap: Snap) { write(dir: snap.dir, state: InvoiceSnapLogic.statePending, detail: nil) }

    /// Sign-out: nothing queued stays on the phone for the next person.
    static func wipeAll() { try? FileManager.default.removeItem(at: base) }
}
