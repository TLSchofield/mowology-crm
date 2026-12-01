//
//  StopSharingRow.swift
//  MowologyCRM
//
//  "Stop sharing my location": one tap, one confirmation line. Withdrawing is as easy as
//  agreeing was. Offline it stops on the phone now and tells the server when back in range.
//

import SwiftUI

struct StopSharingRow: View {
    @Environment(\.itAppStyle) private var appStyle
    @ObservedObject var viewModel: TimeClockViewModel
    @State private var confirming = false

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            if !viewModel.sharingStopped {
                Button { confirming = true } label: {
                    Text(LocationSharingLogic.stopButton)
                        .font(appStyle.font(.footnote, weight: .semibold))
                        .frame(maxWidth: .infinity, minHeight: 48, alignment: .leading)
                }
                .buttonStyle(.plain)
                .foregroundStyle(appStyle.meta)
            }
            if let line = viewModel.sharingNotice {
                Text(line)
                    .font(appStyle.font(.footnote))
                    .foregroundStyle(appStyle.meta)
                    .fixedSize(horizontal: false, vertical: true)
            }
        }
        .confirmationDialog(LocationSharingLogic.dialogTitle, isPresented: $confirming, titleVisibility: .visible) {
            Button(LocationSharingLogic.dialogConfirm, role: .destructive) {
                Task { await viewModel.stopSharing() }
            }
            Button(LocationSharingLogic.dialogKeep, role: .cancel) {}
        } message: {
            Text(LocationSharingLogic.dialogText)
        }
    }
}
