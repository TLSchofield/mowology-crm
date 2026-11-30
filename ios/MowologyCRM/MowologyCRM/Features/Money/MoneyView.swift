//
//  MoneyView.swift
//  MowologyCRM
//
//  The Money tab (owners and managers). Prime figures only, drawn from the server's /money/overview:
//  numbers, never advice; a status is the server's word. Saved copy with "as of" when there is no signal.
//

import SwiftUI

struct MoneyView: View {
    @ObservedObject var store: MoneyStore
    /// "2 receipts are waiting": take me to them. Set by MainTabView.
    var onOpenReceipts: () -> Void = {}
    var onPhotographReceipt: () -> Void = {}

    @Environment(\.it) private var it
    @Environment(\.itBarClearance) private var barClearance
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize
    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    @ObservedObject private var connectivity = ConnectivityMonitor.shared

    private var online: Bool {
        #if DEBUG
        if MoneyStore.demoKind != nil { return !MoneyStore.demoOffline }
        #endif
        return connectivity.isOnline
    }

    private var state: MoneyLogic.ViewState {
        MoneyLogic.viewState(loading: store.loading, hasData: store.hasData, online: online, failed: store.failed)
    }

    private var status: String? {
        MoneyLogic.statusLine(MoneyLogic.status(loading: store.loading, hasData: store.hasData, online: online,
                                                failed: store.failed, savedAt: store.savedAt), now: Date())
    }

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: ItSpace.s3) {
                    if let status {
                        Text(status).itText(.body14).foregroundStyle(it.meta)
                            .fixedSize(horizontal: false, vertical: true)
                            .accessibilityAddTraits(.updatesFrequently)
                    }
                    switch state {
                    case .skeleton:
                        ForEach(0..<4, id: \.self) { _ in
                            RoundedRectangle(cornerRadius: ItRadius.lg).fill(it.sunk).frame(height: 88)
                        }
                        .accessibilityHidden(true)
                    case .offlineEmpty:
                        message(MoneyLogic.offlineEmpty)
                    case .error:
                        message(MoneyLogic.errorLine)
                        Button("Try again") { Task { await store.refresh() } }
                            .buttonStyle(.it(.outline, fullWidth: true))
                    case .content:
                        if let o = store.overview { content(o) }
                    }
                }
                .padding(ItSpace.s4)
                .frame(maxWidth: .infinity, alignment: .leading)
            }
            .refreshable { await store.refresh() }
            .itAppScreen()
            .toolbar(.hidden, for: .navigationBar)
            .safeAreaInset(edge: .top, spacing: 0) {
                ScreenHeader(slug: "penny", isRefreshing: store.loading, onRefresh: { Task { await store.refresh() } }) {
                    Text(MoneyLogic.title).itText(.heading18, weight: 600).foregroundStyle(it.text)
                }
            }
        }
        .task { await store.refresh() }
        .onAppear { Task { await store.refresh() } }
    }

    private func message(_ text: String) -> some View {
        Text(text).itText(.body16).foregroundStyle(it.meta)
            .fixedSize(horizontal: false, vertical: true)
    }

    // MARK: Content

    @ViewBuilder
    private func content(_ o: MoneyOverview) -> some View {
        let waiting = MoneyLogic.receiptsWaiting(o)
        if MoneyLogic.nothingYet(o) {
            message(MoneyLogic.emptyMessage(o))
            switch MoneyLogic.emptyAction(o) {
            case .reviewReceipts:
                Button("Review receipts", action: onOpenReceipts).buttonStyle(.it(.primary, fullWidth: true))
            case .photographReceipt:
                Button("Photograph a receipt", action: onPhotographReceipt).buttonStyle(.it(.primary, fullWidth: true))
            }
        } else if waiting > 0 {
            Button(action: onOpenReceipts) {
                HStack(spacing: ItSpace.s2) {
                    Text(MoneyLogic.receiptsWaitingLine(waiting)).itText(.body14).foregroundStyle(it.text)
                        .multilineTextAlignment(.leading)
                    Spacer(minLength: ItSpace.s2)
                    Image(systemName: "chevron.right").foregroundStyle(it.meta).accessibilityHidden(true)
                }
                .padding(ItSpace.s3)
                .frame(maxWidth: .infinity, minHeight: ItSize.targetPhone, alignment: .leading)
                .background(it.tenantSoft, in: RoundedRectangle(cornerRadius: ItRadius.md))
            }
            .buttonStyle(.plain)
            .accessibilityHint("Opens Receipts")
        }

        if MoneyLogic.hasFigures(.sales, o), let s = o.sales {
            card("Sales") {
                line("This month", MoneyLogic.money(s.thisMonth?.sales ?? 0), strong: true)
                line("Year to date", MoneyLogic.money(s.yearToDate?.sales ?? 0))
                if let basis = s.basis, !basis.isEmpty { meta(MoneyLogic.statusText(basis)) }
                if let cut = MoneyLogic.closedBooksLine(s.yearToDate) ?? MoneyLogic.closedBooksLine(s.thisMonth) { meta(cut) }
            }
        }
        if MoneyLogic.hasFigures(.owed, o), let w = o.owed {
            card("Money owed") {
                line("Owed to you", MoneyLogic.money(w.unpaidTotal ?? 0), strong: true)
                line("Overdue", MoneyLogic.money(w.overdueTotal ?? 0))
                let rows = MoneyLogic.oldestOverdue(w.oldestOverdue ?? [])
                if !rows.isEmpty {
                    divider
                    ForEach(rows) { r in
                        invoiceRow(client: MoneyLogic.clientName(r.clientName), sub: MoneyLogic.lateLine(r), amount: r.amountOwing ?? 0)
                    }
                }
            }
        }
        if MoneyLogic.hasFigures(.invoices, o) {
            card("Last invoices") {
                ForEach(MoneyLogic.lastInvoices(o.invoices?.invoices ?? [])) { r in
                    invoiceRow(client: MoneyLogic.clientName(r.clientName), sub: MoneyLogic.invoiceSubline(r), amount: r.total ?? 0)
                }
            }
        }
        if MoneyLogic.hasFigures(.expenses, o) {
            card("Expenses by category, this month") {
                ForEach(MoneyLogic.categoriesToShow(o.expenses?.thisMonth)) { c in
                    line(c.category ?? "", MoneyLogic.money(c.amount ?? 0))
                }
                if let basis = o.expenses?.basis, !basis.isEmpty { meta(MoneyLogic.statusText(basis)) }
            }
        }
        if MoneyLogic.hasFigures(.gst, o), let g = o.gst?.quarterToDate {
            card(MoneyLogic.gstTitle(g)) {
                line("GST collected", MoneyLogic.money(g.gstCollected ?? 0))
                line("GST paid on expenses", MoneyLogic.money(g.gstPaidOnExpenses ?? 0))
                line("Difference", MoneyLogic.money(MoneyLogic.gstDifference(g)), strong: true)
                if let note = MoneyLogic.gstNoteToShow(g.note) { meta(note) }
                meta(MoneyLogic.gstFootnote)
            }
        }
        if MoneyLogic.hasFigures(.export, o) {
            MoneyExportCard(userId: store.userId, serverPath: o.export?.path, online: online)
        }
    }

    // MARK: Pieces

    private func card<C: View>(_ title: String, @ViewBuilder _ content: () -> C) -> some View {
        VStack(alignment: .leading, spacing: ItSpace.s2) {
            Text(title).itText(.heading18).foregroundStyle(it.text).accessibilityAddTraits(.isHeader)
            content()
        }
        .padding(ItSpace.s4)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(it.surface, in: RoundedRectangle(cornerRadius: ItRadius.lg))
        .overlay(RoundedRectangle(cornerRadius: ItRadius.lg).strokeBorder(it.line, lineWidth: ItStroke.hairline))
    }

    private func line(_ label: String, _ value: String, strong: Bool = false) -> some View {
        ViewThatFits(in: .horizontal) {
            HStack(alignment: .firstTextBaseline) {
                Text(label).itText(.body16).foregroundStyle(it.text)
                Spacer(minLength: ItSpace.s2)
                Text(value).itText(.body16, weight: strong ? 600 : 400).foregroundStyle(it.text).monospacedDigit()
            }
            VStack(alignment: .leading, spacing: ItSpace.s1) {
                Text(label).itText(.body16).foregroundStyle(it.text)
                Text(value).itText(.body16, weight: strong ? 600 : 400).foregroundStyle(it.text).monospacedDigit()
            }
        }
        .accessibilityElement(children: .combine)
    }

    private func invoiceRow(client: String, sub: String, amount: Double) -> some View {
        HStack(alignment: .firstTextBaseline, spacing: ItSpace.s3) {
            VStack(alignment: .leading, spacing: 2) {
                Text(client).itText(.body16).foregroundStyle(it.text)
                if !sub.isEmpty { Text(sub).itText(.meta13).foregroundStyle(it.meta) }
            }
            Spacer(minLength: ItSpace.s2)
            Text(MoneyLogic.money(amount)).itText(.body16).foregroundStyle(it.text).monospacedDigit()
        }
        .padding(.vertical, ItSpace.s1)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel("\(client), \(sub), \(MoneyLogic.money(amount))")
    }

    private func meta(_ text: String) -> some View {
        Text(text).itText(.meta13).foregroundStyle(it.meta).fixedSize(horizontal: false, vertical: true)
    }

    private var divider: some View { Rectangle().fill(it.line).frame(height: ItStroke.hairline) }
}
