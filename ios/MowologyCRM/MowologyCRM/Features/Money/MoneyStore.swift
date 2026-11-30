//
//  MoneyStore.swift
//  MowologyCRM
//
//  One per signed-in session (owned by MainTabView). Shows the saved copy at once, asks the server in the
//  background, saves each good answer, and learns from a 403 that this person does not get the tab.
//

import Foundation
import SwiftUI

@MainActor
final class MoneyStore: ObservableObject {
    @Published private(set) var overview: MoneyOverview?
    @Published private(set) var savedAt: Date?
    @Published private(set) var loading = false
    @Published private(set) var failed = false
    /// The server said this person is not allowed: the tab goes away, nothing is drawn about it.
    @Published private(set) var denied = false

    private let authSession: AuthSession
    private let api: APIClient
    private var task: Task<Void, Never>?
    private var reconnectObserver: NSObjectProtocol?
    private var online: Bool { ConnectivityMonitor.shared.isOnline }

    init(authSession: AuthSession) {
        self.authSession = authSession
        self.api = APIClient(authSession: authSession)
        loadSaved()
        #if DEBUG
        applyDemoIfAsked()
        #endif
        // Signal came back: ask again (the notification is posted by ConnectivityMonitor on the main actor).
        reconnectObserver = NotificationCenter.default.addObserver(forName: .mwPingQueueOnline, object: nil, queue: .main) { [weak self] _ in
            guard let store = self else { return }
            Task { @MainActor in await store.refresh() }
        }
    }

    deinit { if let reconnectObserver { NotificationCenter.default.removeObserver(reconnectObserver) } }

    var userId: Int { authSession.user?.id ?? 0 }
    var hasData: Bool { overview != nil }

    private func loadSaved() {
        denied = MoneyCache.shared.isDenied(userId: userId)
        if let copy = MoneyCache.shared.read(userId: userId) { overview = copy.overview; savedAt = copy.savedAt }
    }

    /// A different person signed in: forget the last one's figures (the cache files are keyed by person already).
    func reload() {
        overview = nil; savedAt = nil; failed = false; denied = false
        loadSaved()
    }

    func refresh() async {
        #if DEBUG
        if Self.demoKind != nil { return }
        #endif
        if let task { await task.value; return }
        guard online, userId > 0 else { return }
        let t = Task { @MainActor in
            loading = true; failed = false
            let uid = userId
            let r = await api.moneyOverviewResponse()
            if uid == userId {
                switch r.status {
                case 200..<300:
                    if let data = r.data, let o = try? JSONDecoder().decode(MoneyOverview.self, from: data), looksLikeAnswer(data) {
                        let now = Date()
                        overview = o; savedAt = now; denied = false
                        MoneyCache.shared.setDenied(false, userId: uid)
                        MoneyCache.shared.write(MoneySavedCopy(overview: o, savedAt: now), userId: uid)
                    } else {
                        failed = true
                        AppDiagnostics.shared.record(category: "money.overview", message: "GET /api/money/overview: 2xx but not a success body (\(r.data?.count ?? 0) bytes)")
                    }
                case 403:
                    denied = true; overview = nil; savedAt = nil
                    MoneyCache.shared.setDenied(true, userId: uid)
                case 401:
                    break   // APIClient has signed out
                default:
                    failed = true
                }
            }
            loading = false
        }
        task = t
        await t.value
        task = nil
    }

    /// A PHP fatal can truncate a 200: only `{"success":true,…}` counts.
    private func looksLikeAnswer(_ data: Data) -> Bool {
        ((try? JSONSerialization.jsonObject(with: data)) as? [String: Any])?["success"] as? Bool == true
    }

    // MARK: Demo (DEBUG only)

    #if DEBUG
    static var demoKind: String? {
        let a = ProcessInfo.processInfo.arguments
        guard let i = a.firstIndex(of: "-mwMoneyDemo"), i + 1 < a.count else { return nil }
        return a[i + 1]
    }
    /// The DEBUG flag's connection state, so the screenshots can show "no signal" without turning the simulator's network off.
    static var demoOffline: Bool { ["offline", "offlineEmpty"].contains(demoKind ?? "") }
    private func applyDemoIfAsked() {
        guard let kind = Self.demoKind else { return }
        let o = MoneyDemo.overview(kind)
        overview = kind == "offlineEmpty" || kind == "error" || kind == "loading" ? nil : o
        savedAt = overview == nil ? nil : Date().addingTimeInterval(kind == "offline" ? -26 * 3600 : -120)
        failed = kind == "error"; loading = kind == "loading"; denied = false
    }
    #endif
}
