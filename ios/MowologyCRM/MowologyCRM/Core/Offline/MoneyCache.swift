//
//  MoneyCache.swift
//  MowologyCRM
//
//  The last good Money answer, one file per person per business, kept on this phone so the tab opens at once and
//  works with no signal. Gone on sign-out and on a business switch. Also owns the "the server said not for you"
//  flag and the folder the accountant spreadsheet is kept in.
//

import Foundation

@MainActor
final class MoneyCache {
    static let shared = MoneyCache()

    private let fm = FileManager.default
    private var dir: URL {
        fm.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0].appendingPathComponent("mw-money", isDirectory: true)
    }
    private var exportRoot: URL {
        fm.urls(for: .cachesDirectory, in: .userDomainMask)[0].appendingPathComponent("mw-money-export", isDirectory: true)
    }
    private static let deniedPrefix = "mw.money.denied."

    static var currentHost: String { Server.base.host ?? "" }

    // MARK: Saved copy

    func read(userId: Int, host hostOverride: String? = nil) -> MoneySavedCopy? {
        let host = hostOverride ?? Self.currentHost
        guard let name = MoneyLogic.cacheFileName(host: host, userId: userId),
              let data = try? Data(contentsOf: dir.appendingPathComponent(name)) else { return nil }
        let d = JSONDecoder(); d.dateDecodingStrategy = .iso8601
        return try? d.decode(MoneySavedCopy.self, from: data)
    }

    func write(_ copy: MoneySavedCopy, userId: Int, host hostOverride: String? = nil) {
        let host = hostOverride ?? Self.currentHost
        guard let name = MoneyLogic.cacheFileName(host: host, userId: userId) else { return }
        let e = JSONEncoder(); e.dateEncodingStrategy = .iso8601
        guard let data = try? e.encode(copy) else { return }
        try? fm.createDirectory(at: dir, withIntermediateDirectories: true)
        var url = dir.appendingPathComponent(name)
        try? data.write(to: url, options: [.atomic, .completeFileProtection])
        var values = URLResourceValues(); values.isExcludedFromBackup = true
        try? url.setResourceValues(values)
    }

    // MARK: Not allowed (403)

    private func deniedKey(userId: Int, host: String) -> String { "\(Self.deniedPrefix)\(host).\(userId)" }
    func isDenied(userId: Int, host hostOverride: String? = nil) -> Bool {
        let host = hostOverride ?? Self.currentHost
        UserDefaults.standard.bool(forKey: deniedKey(userId: userId, host: host))
    }
    func setDenied(_ denied: Bool, userId: Int, host hostOverride: String? = nil) {
        let host = hostOverride ?? Self.currentHost
        let k = deniedKey(userId: userId, host: host)
        if denied { UserDefaults.standard.set(true, forKey: k) } else { UserDefaults.standard.removeObject(forKey: k) }
    }

    // MARK: Accountant spreadsheet folder

    func exportDirectory(userId: Int, host hostOverride: String? = nil) -> URL? {
        let host = hostOverride ?? Self.currentHost
        guard let name = MoneyLogic.cacheFileName(host: host, userId: userId) else { return nil }
        return exportRoot.appendingPathComponent(String(name.dropFirst("money-".count).dropLast(".json".count)), isDirectory: true)
    }

    // MARK: Wipe

    /// Sign-out and business switch: the saved figures, the flag and the spreadsheets all go.
    func clear() {
        try? fm.removeItem(at: dir)
        try? fm.removeItem(at: exportRoot)
        let d = UserDefaults.standard
        for key in d.dictionaryRepresentation().keys where key.hasPrefix(Self.deniedPrefix) { d.removeObject(forKey: key) }
    }
}
