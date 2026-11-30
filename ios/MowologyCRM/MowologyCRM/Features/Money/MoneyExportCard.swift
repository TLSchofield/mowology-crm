//
//  MoneyExportCard.swift
//  MowologyCRM
//
//  "For your accountant": prepare the spreadsheet on this phone and hand it to the share sheet. No browser.
//  The JWT endpoint GET /api/ledger/accountant-export does the work; the file is kept per person and business
//  (newest only) and is deleted at sign-out.
//

import SwiftUI
import UIKit

@MainActor
final class MoneyExportModel: ObservableObject {
    enum State: Equatable {
        case choose
        case preparing(fraction: Double?)
        case done(SavedExport)
        case failed(String)
    }
    struct SavedExport: Equatable { let url: URL; let name: String; let size: Int64; let madeAt: Date; let period: MoneyExportPeriod? }

    @Published var period: MoneyExportPeriod
    @Published private(set) var state: State = .choose
    @Published private(set) var last: SavedExport?
    @Published var sharing: URL?

    private let userId: Int
    private var task: Task<Void, Never>?
    private let api: APIClient

    init(userId: Int, serverPath: String?, authSession: AuthSession) {
        self.userId = userId
        self.api = APIClient(authSession: authSession)
        self.period = MoneyExportLogic.defaultPeriod(serverPath: serverPath)
        self.last = Self.newest(in: MoneyCache.shared.exportDirectory(userId: userId))
        #if DEBUG
        if let d = MoneyStore.demoKind, d == "exportDone", let dir = MoneyCache.shared.exportDirectory(userId: userId) {
            state = .done(SavedExport(url: dir.appendingPathComponent("demo.xlsx"), name: "mowology-for-accountant-2026-01-01-2026-11-29.xlsx", size: 41 * 1024, madeAt: Date(), period: .thisYear))
        } else if let d = MoneyStore.demoKind, d == "exportFailed" { state = .failed(MoneyExportLogic.failure(status: 500)) }
        else if let d = MoneyStore.demoKind, d == "exportPreparing" { state = .preparing(fraction: 0.4) }
        #endif
    }

    var isPreparing: Bool { if case .preparing = state { return true }; return false }

    private static func newest(in dir: URL?) -> SavedExport? {
        guard let dir, let items = try? FileManager.default.contentsOfDirectory(at: dir, includingPropertiesForKeys: [.creationDateKey, .fileSizeKey]) else { return nil }
        return items.filter { $0.pathExtension.lowercased() == "xlsx" }.compactMap { url -> SavedExport? in
            let v = try? url.resourceValues(forKeys: [.creationDateKey, .fileSizeKey])
            return SavedExport(url: url, name: url.lastPathComponent, size: Int64(v?.fileSize ?? 0), madeAt: v?.creationDate ?? .distantPast, period: nil)
        }.max { $0.madeAt < $1.madeAt }
    }

    func prepare() {
        guard !isPreparing, let dir = MoneyCache.shared.exportDirectory(userId: userId) else { return }
        let chosen = period
        state = .preparing(fraction: nil)
        task = Task { @MainActor in
            do {
                let file = try await api.download(.accountantExport(period: chosen.rawValue), into: dir,
                                                  expectedType: MoneyExportLogic.xlsxType, maxBytes: MoneyExportLogic.maxBytes) { [weak self] read, total in
                    guard let self, self.isPreparing else { return }
                    self.state = .preparing(fraction: MoneyExportLogic.fraction(read: read, total: total))
                }
                let name = MoneyExportLogic.safeName(MoneyExportLogic.nameFromDisposition(file.suggestedName), period: chosen)
                let final = dir.appendingPathComponent(name)
                try? FileManager.default.removeItem(at: final)
                try FileManager.default.moveItem(at: file.url, to: final)
                // Only the newest spreadsheet is kept.
                for url in (try? FileManager.default.contentsOfDirectory(at: dir, includingPropertiesForKeys: nil)) ?? [] where url != final {
                    try? FileManager.default.removeItem(at: url)
                }
                let saved = SavedExport(url: final, name: name, size: file.bytes, madeAt: Date(), period: chosen)
                last = saved
                state = .done(saved)
                sharing = final
            } catch is CancellationError {
                state = .choose
            } catch let f as MoneyDownloadFailure {
                state = .failed(MoneyExportLogic.failure(status: f.status == -415 ? 500 : f.status))
            } catch {
                AppDiagnostics.shared.record(category: "money.export", message: ErrorDetails.describe(error))
                state = .failed(MoneyExportLogic.failure(status: 500))
            }
        }
    }

    func cancel() { task?.cancel(); state = .choose }
    func another() { state = .choose }
    func share(_ file: SavedExport) { sharing = file.url }
}

struct MoneyExportCard: View {
    let online: Bool
    @StateObject private var model: MoneyExportModel
    @Environment(\.it) private var it

    init(userId: Int, serverPath: String?, online: Bool) {
        self.online = online
        _model = StateObject(wrappedValue: MoneyExportModel(userId: userId, serverPath: serverPath, authSession: AuthSession.shared))
    }

    var body: some View {
        VStack(alignment: .leading, spacing: ItSpace.s2) {
            Text(MoneyExportLogic.section).itText(.heading18).foregroundStyle(it.text).accessibilityAddTraits(.isHeader)
            VStack(alignment: .leading, spacing: ItSpace.s2) { inner }
                .accessibilityElement(children: .contain)
        }
        .padding(ItSpace.s4)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(it.surface, in: RoundedRectangle(cornerRadius: ItRadius.lg))
        .overlay(RoundedRectangle(cornerRadius: ItRadius.lg).strokeBorder(it.line, lineWidth: ItStroke.hairline))
        .sheet(item: Binding(get: { model.sharing.map(ShareItem.init) }, set: { model.sharing = $0?.url })) { item in
            ShareSheet(url: item.url).presentationDetents([.medium, .large])
        }
    }

    @ViewBuilder private var inner: some View {
        switch model.state {
        case .preparing(let fraction):
            Text(MoneyExportLogic.preparing).itText(.body16).foregroundStyle(it.text)
            if let fraction { ProgressView(value: fraction).tint(it.color(.brand)) } else { ProgressView().tint(it.color(.brand)) }
            Button("Cancel") { model.cancel() }.buttonStyle(.it(.outline, fullWidth: true))
        case .done(let file):
            Text(MoneyExportLogic.done).itText(.body16, weight: 600).foregroundStyle(it.text)
            Text(file.name).itText(.meta13).foregroundStyle(it.meta).fixedSize(horizontal: false, vertical: true)
            Text(MoneyExportLogic.savedLine(period: file.period, name: file.name, size: file.size, madeAt: file.madeAt))
                .itText(.meta13).foregroundStyle(it.meta).fixedSize(horizontal: false, vertical: true)
            Button("Share again") { model.share(file) }.buttonStyle(.it(.primary, fullWidth: true))
            Button("Prepare another") { model.another() }.buttonStyle(.it(.outline, fullWidth: true))
        case .choose, .failed:
            if case .failed(let message) = model.state {
                Text(message).itText(.body16, weight: 600).foregroundStyle(it.text).fixedSize(horizontal: false, vertical: true)
            }
            Picker("Period", selection: $model.period) {
                ForEach(MoneyExportPeriod.allCases) { Text($0.label).tag($0) }
            }
            .pickerStyle(.menu).tint(it.color(.brand)).frame(minHeight: ItSize.targetPhone)
            Button(MoneyExportLogic.button) { model.prepare() }
                .buttonStyle(.it(.primary, fullWidth: true))
                .disabled(!MoneyExportLogic.canPrepare(preparing: model.isPreparing, online: online))
            Text(online ? MoneyExportLogic.note : MoneyExportLogic.offlineNote).itText(.meta13).foregroundStyle(it.meta)
            if let last = model.last {
                Text("Last spreadsheet").itText(.meta13, weight: 600).foregroundStyle(it.meta)
                Text(MoneyExportLogic.savedLine(period: last.period, name: last.name, size: last.size, madeAt: last.madeAt))
                    .itText(.meta13).foregroundStyle(it.meta).fixedSize(horizontal: false, vertical: true)
                Button("Share again") { model.share(last) }.buttonStyle(.it(.outline, fullWidth: true))
            }
        }
    }
}

private struct ShareItem: Identifiable { let url: URL; var id: URL { url } }

/// The system share sheet (Save to Files, Mail… are the person's pick).
struct ShareSheet: UIViewControllerRepresentable {
    let url: URL
    func makeUIViewController(context: Context) -> UIActivityViewController {
        let c = UIActivityViewController(activityItems: [url], applicationActivities: nil)
        c.setValue("For my accountant", forKey: "subject")
        return c
    }
    func updateUIViewController(_ vc: UIActivityViewController, context: Context) {}
}
