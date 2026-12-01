//
//  TimeClockView.swift
//  MowologyCRM
//

import SwiftUI

struct TimeClockView: View {
    @Environment(\.itAppStyle) private var appStyle
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize

    @EnvironmentObject private var authSession: AuthSession
    @StateObject private var viewModel: TimeClockViewModel
    @StateObject private var driver: DriverTripViewModel
    /// Start break / End break (people only — the server hides it from the truck login).
    @ObservedObject private var breaks = BreakController.shared

    /// True while the post-trip sheet was opened BY the clock-out button, so closing
    /// the trip carries straight on to clocking out.
    @State private var clockOutAfterPostTrip = false

    // MARK: - Init

    init(authSession: AuthSession) {
        _viewModel = StateObject(wrappedValue: TimeClockViewModel(authSession: authSession))
        _driver    = StateObject(wrappedValue: DriverTripViewModel(authSession: authSession))
    }

    // MARK: - Body

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(spacing: 24) {

                    if let error = viewModel.errorMessage {
                        errorBanner(error)
                            .padding(.horizontal, 16)
                    }

                    if let notice = viewModel.serverStopNotice {
                        HStack(alignment: .top, spacing: 8) {
                            Image(systemName: "info.circle.fill").foregroundStyle(appStyle.attention)
                            Text(notice).font(appStyle.font(.footnote))
                            Spacer(minLength: 0)
                            Button { viewModel.serverStopNotice = nil } label: {
                                Image(systemName: "xmark").font(appStyle.font(.caption)).foregroundStyle(appStyle.meta)
                                    .frame(minWidth: appStyle.isEnabled ? 48 : nil, minHeight: appStyle.isEnabled ? 48 : nil)
                            }
                        }
                        .padding(12)
                        .background(appStyle.attention.opacity(0.08))
                        .clipShape(RoundedRectangle(cornerRadius: appStyle.cornerRadius(10)))
                        .padding(.horizontal, 16)
                    }

                    clockCard
                        .padding(.horizontal, 16)

                    if viewModel.clockedIn && (breaks.allowed || breaks.isOnBreak) {
                        breakCard
                            .padding(.horizontal, 16)
                    }

                    if viewModel.clockedIn {
                        TrackingStatusCard()
                            .padding(.horizontal, 16)
                        StopSharingRow(viewModel: viewModel)
                            .padding(.horizontal, 16)
                        DriverCard(viewModel: driver)
                            .padding(.horizontal, 16)
                    }

                    if let job = viewModel.activeJob {
                        activeJobCard(job)
                            .padding(.horizontal, 16)
                    }

                    NavigationLink {
                        TimesheetView(authSession: authSession)
                    } label: {
                        HStack {
                            Label("My Timesheet", systemImage: "calendar.badge.clock")
                                .font(appStyle.font(.subheadline, weight: .semibold))
                            Spacer()
                            Image(systemName: "chevron.right")
                                .font(appStyle.font(.footnote, weight: .semibold))
                                .foregroundStyle(appStyle.meta)
                        }
                        .padding(16)
                        .background(appStyle.surface)
                        .clipShape(RoundedRectangle(cornerRadius: appStyle.cornerRadius(12)))
                    }
                    .tint(appStyle.text)
                    .padding(.horizontal, 16)

                    Spacer(minLength: 32)
                }
                .padding(.top, 24)
            }
            .background(appStyle.page)
            .itAppScreen()
            .navigationTitle("Time Clock")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar(.hidden, for: .navigationBar)
            .safeAreaInset(edge: .top, spacing: 0) {
                ScreenHeader(slug: "otto", onRefresh: {
                    Task {
                        await viewModel.loadStatus()
                        await driver.refresh()
                    }
                }) {
                    Text(Self.headerTitle)
                        .font(appStyle.font(.headline, weight: .semibold))
                        .foregroundStyle(appStyle.text)
                } secondaryActions: {
                    EmptyView()
                }
            }
            .task { await viewModel.loadStatus() }
            .refreshable { await viewModel.loadStatus(); await driver.refresh() }
            // Clocked in (just now, or already when the app opened): if this shift hasn't
            // said whether they're driving yet, ask. Only the driver owes a vehicle log.
            .onChange(of: viewModel.clockedIn, initial: true) { _, clockedIn in
                if clockedIn { Task { await driver.askIfNeeded() } }
            }
            // Coming back to this tab already clocked in (e.g. MainTabView opened it after an
            // automatic clock-in): clockedIn doesn't change, so ask here too.
            .onAppear {
                if viewModel.clockedIn, driver.stillToAnswerToday { Task { await driver.askIfNeeded() } }
            }
            .sheet(isPresented: $driver.showDeclaration) { DriverDeclarationSheet(viewModel: driver) }
            .sheet(isPresented: $driver.showPreTrip) { PreTripView(viewModel: driver) }
            .sheet(isPresented: $driver.showPostTrip, onDismiss: { clockOutAfterPostTrip = false }) {
                PostTripView(viewModel: driver) {
                    if clockOutAfterPostTrip { Task { await viewModel.clockOut() } }
                }
            }
            .sheet(isPresented: Binding(
                get: { viewModel.pendingDisclosure != nil },
                set: { if !$0 { viewModel.pendingDisclosure = nil } }
            )) {
                if let disclosure = viewModel.pendingDisclosure {
                    TrackingDisclosureSheet(
                        disclosure: disclosure,
                        required:   viewModel.consentRequired,
                        onAgree:    { await viewModel.agreeToDisclosure() },
                        onDecline:  { await viewModel.declineDisclosure() }
                    )
                }
            }
        }
    }

    private static var headerTitle: String {
        #if DEBUG
        if ProcessInfo.processInfo.arguments.contains("-mwScreenHeaderDemo") {
            return "Time Clock — Extra Long Header Demo"
        }
        #endif
        return "Time Clock"
    }

    // MARK: - Clock Card

    private var clockCard: some View {
        VStack(spacing: 20) {

            // Status icon
            ZStack {
                Circle()
                    .fill(viewModel.clockedIn ? appStyle.tenant.opacity(0.12) : (appStyle.isEnabled ? appStyle.sunk : Color(.systemGray5)))
                    .frame(width: 100, height: 100)

                Image(systemName: viewModel.clockedIn ? "clock.fill" : "clock")
                    .font(appStyle.font(size: 44))
                    .foregroundStyle(viewModel.clockedIn ? appStyle.tenant : (appStyle.isEnabled ? appStyle.meta : Color(.systemGray2)))
            }

            // Status label
            Text(viewModel.clockedIn ? "Clocked In" : "Clocked Out")
                .font(appStyle.font(.title2, weight: .bold))
                .foregroundStyle(viewModel.clockedIn ? appStyle.tenant : appStyle.text)

            // Pending sync indicator (action was accepted locally, waiting for signal)
            if viewModel.isPendingSync {
                HStack(spacing: 6) {
                    Image(systemName: "arrow.triangle.2.circlepath")
                        .font(appStyle.font(.caption))
                    Text("Saved — will sync when signal returns")
                        .font(appStyle.font(.caption))
                }
                .foregroundStyle(appStyle.isEnabled ? appStyle.saved : appStyle.tenant)
                .padding(.horizontal, 12)
                .padding(.vertical, 6)
                .background((appStyle.isEnabled ? appStyle.saved : appStyle.tenant).opacity(0.10))
                .clipShape(RoundedRectangle(cornerRadius: appStyle.isEnabled ? appStyle.cornerRadius(12) : 999))
            }

            // A punch the server refused — kept on the phone, never counted as sent (2026-10-12).
            if let refused = viewModel.rejectedPunch {
                VStack(alignment: .leading, spacing: 6) {
                    Label("A punch could not be filed: \(refused)", systemImage: "exclamationmark.triangle.fill")
                        .font(appStyle.font(.caption))
                        .foregroundStyle(appStyle.attention)
                        .fixedSize(horizontal: false, vertical: true)
                    Text("It is still saved on this phone. Tell the office so your time can be corrected.")
                        .font(appStyle.font(.caption2)).foregroundStyle(appStyle.meta)
                    Button("I've dealt with it — remove") { viewModel.discardRejectedPunches() }
                        .font(appStyle.font(.caption, weight: .semibold))
                        .tint(appStyle.attention)
                }
                .padding(.horizontal, 12)
            }

            // Elapsed time (only when clocked in)
            if viewModel.clockedIn {
                Text(viewModel.elapsedFormatted)
                    .font(appStyle.font(size: 44, weight: .semibold, design: .monospaced))
                    .foregroundStyle(appStyle.tenant)

                if let clockIn = viewModel.clockInTime {
                    Text("Since \(formattedClockIn(clockIn))")
                        .font(appStyle.font(.caption))
                        .foregroundStyle(appStyle.meta)
                }
            }

            // Clock In / Out button
            Button {
                Task {
                    if viewModel.clockedIn {
                        // A driver with an open trip closes it first — the log needs an end
                        // odometer and hours of service. Everyone else just clocks out.
                        await driver.refresh()
                        if driver.hasOpenTrip {
                            clockOutAfterPostTrip = true
                            driver.showPostTrip   = true
                        } else {
                            await viewModel.clockOut()
                        }
                    } else {
                        await viewModel.clockInWithConsentCheck()
                    }
                }
            } label: {
                HStack(spacing: 8) {
                    if viewModel.isLoading {
                        ProgressView()
                            .tint(appStyle.onTenant)
                            .scaleEffect(0.8)
                    } else {
                        Image(systemName: viewModel.clockedIn ? "stop.fill" : "play.fill")
                    }
                    Text(viewModel.clockedIn ? "Clock Out" : "Clock In")
                        .font(appStyle.font(.headline))
                }
                .frame(maxWidth: .infinity)
                .padding(.vertical, 14)
                .background(viewModel.clockedIn ? appStyle.blocked : appStyle.tenant)
                .foregroundStyle(appStyle.onTenant)
                .clipShape(RoundedRectangle(cornerRadius: appStyle.cornerRadius(12)))
            }
            .disabled(viewModel.isLoading)
        }
        .padding(24)
        .background(appStyle.surface)
        .clipShape(RoundedRectangle(cornerRadius: appStyle.cornerRadius(16)))
        .shadow(color: appStyle.shadow(0.05), radius: 8, x: 0, y: 2)
    }

    // MARK: - Break Card

    private var breakCard: some View {
        VStack(spacing: 12) {
            if breaks.isOnBreak {
                HStack(spacing: 8) {
                    Image(systemName: "cup.and.saucer.fill")
                    Text("On break since \(breaks.sinceLabel)")
                        .font(appStyle.font(.headline))
                }
                .foregroundStyle(appStyle.attention)

                Text(breaks.savedLocally
                     ? "Location sharing is paused. Saved on this phone — it will file when signal returns."
                     : "Location sharing is paused until you end your break.")
                    .font(appStyle.font(.caption))
                    .foregroundStyle(appStyle.meta)
                    .multilineTextAlignment(.center)
            }

            Button {
                Task {
                    if breaks.isOnBreak { await breaks.endBreak(authSession: authSession) }
                    else { await breaks.startBreak(authSession: authSession) }
                }
            } label: {
                HStack(spacing: 8) {
                    if breaks.isBusy {
                        ProgressView().tint(appStyle.onTenant).scaleEffect(0.8)
                    } else {
                        Image(systemName: breaks.isOnBreak ? "play.fill" : "cup.and.saucer.fill")
                    }
                    Text(breaks.isOnBreak ? "End break" : "Start break")
                        .font(appStyle.font(.headline))
                }
                .frame(maxWidth: .infinity)
                .padding(.vertical, 12)
                .background(breaks.isOnBreak ? appStyle.attention : appStyle.tenant)
                .foregroundStyle(appStyle.onTenant)
                .clipShape(RoundedRectangle(cornerRadius: appStyle.cornerRadius(12)))
            }
            .disabled(breaks.isBusy)

            if let msg = breaks.message {
                Text(msg)
                    .font(appStyle.font(.caption))
                    .foregroundStyle(appStyle.attention)
                    .multilineTextAlignment(.center)
            }

            Text(breaks.isOnBreak
                 ? (breaks.paid ? "Breaks are paid." : "Breaks are unpaid — this time comes off your paid hours.")
                 : "Location sharing pauses during your break. " + (breaks.paid ? "Breaks are paid." : "Breaks are unpaid."))
                .font(appStyle.font(.caption2))
                .foregroundStyle(appStyle.meta)
                .multilineTextAlignment(.center)
        }
        .padding(16)
        .frame(maxWidth: .infinity)
        .background(appStyle.surface)
        .clipShape(RoundedRectangle(cornerRadius: appStyle.cornerRadius(12)))
    }

    // MARK: - Active Job Card

    private func activeJobCard(_ job: ActiveJobTimer) -> some View {
        VStack(alignment: .leading, spacing: 12) {
            Label("Active Job", systemImage: "briefcase.fill")
                .font(appStyle.font(.footnote, weight: .semibold))
                .foregroundStyle(appStyle.meta)
                .textCase(.uppercase)

            AnyLayout(appStyle.isEnabled && dynamicTypeSize.isAccessibilitySize ? AnyLayout(VStackLayout(alignment: .leading, spacing: 12)) : AnyLayout(HStackLayout())) {
                VStack(alignment: .leading, spacing: 4) {
                    Text(job.jobTitle ?? "Job in Progress")
                        .font(appStyle.font(.subheadline, weight: .bold))

                    if let address = job.propertyAddress {
                        Text(address)
                            .font(appStyle.font(.caption))
                            .foregroundStyle(appStyle.meta)
                    }
                }

                Spacer()

                VStack(alignment: .trailing, spacing: 2) {
                    Text(formattedElapsed(job.elapsedSeconds))
                        .font(appStyle.font(.subheadline, weight: .bold).monospacedDigit())
                        .foregroundStyle(appStyle.tenant)
                    Text("elapsed")
                        .font(appStyle.font(.caption2))
                        .foregroundStyle(appStyle.meta)
                }
            }
        }
        .padding(16)
        .background(appStyle.tenant.opacity(0.06))
        .clipShape(RoundedRectangle(cornerRadius: appStyle.cornerRadius(12)))
        .overlay(RoundedRectangle(cornerRadius: appStyle.cornerRadius(12)).stroke(appStyle.tenant.opacity(0.2), lineWidth: 1))
    }

    // MARK: - Error Banner

    private func errorBanner(_ message: String) -> some View {
        HStack(spacing: 10) {
            Image(systemName: "exclamationmark.triangle.fill")
                .foregroundStyle(appStyle.attention)
            Text(message)
                .font(appStyle.font(.subheadline))
                .foregroundStyle(appStyle.attention)
            Spacer()
            Button { viewModel.errorMessage = nil } label: {
                Image(systemName: "xmark")
                    .font(appStyle.font(.caption, weight: .bold))
                    .foregroundStyle(appStyle.attention)
                    .frame(minWidth: appStyle.isEnabled ? 48 : nil, minHeight: appStyle.isEnabled ? 48 : nil)
            }
        }
        .padding(12)
        .background(appStyle.attention.opacity(0.08))
        .clipShape(RoundedRectangle(cornerRadius: appStyle.cornerRadius(10)))
        .overlay(RoundedRectangle(cornerRadius: appStyle.cornerRadius(10)).stroke(appStyle.attention.opacity(0.25), lineWidth: 1))
    }

    // MARK: - Helpers

    private func formattedClockIn(_ raw: String) -> String {
        let iso = ISO8601DateFormatter()
        iso.formatOptions = [.withFullDate, .withTime, .withDashSeparatorInDate, .withColonSeparatorInTime]
        let fallback = DateFormatter()
        fallback.dateFormat = "yyyy-MM-dd HH:mm:ss"

        let date = iso.date(from: raw) ?? fallback.date(from: raw)
        guard let date else { return raw }

        let display = DateFormatter()
        display.dateFormat = "h:mm a"
        display.locale     = Locale(identifier: "en_CA")
        return display.string(from: date)
    }

    private func formattedElapsed(_ seconds: Int) -> String {
        let h = seconds / 3600
        let m = (seconds % 3600) / 60
        let s = seconds % 60
        if h > 0 { return String(format: "%d:%02d:%02d", h, m, s) }
        return String(format: "%02d:%02d", m, s)
    }
}

#Preview {
    TimeClockView(authSession: AuthSession())
        .environmentObject(AuthSession())
        .environmentObject(ReadyBriefStore())
}
