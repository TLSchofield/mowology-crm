//
//  InvoiceSnapView.swift
//  MowologyCRM
//
//  Add > Snap an invoice (office accounts). Penny reads an invoice the owner already has and proposes services; the
//  owner keeps or skips each and confirms once. Nothing is billed and nothing counts as income. Capture works with
//  no signal (the pages queue on the phone and send later); reading and review need signal, and the screen says so.
//  Same behaviour and words as Android's InvoiceSnapHost.
//

import PhotosUI
import SwiftUI
import UniformTypeIdentifiers

struct InvoiceSnapView: View {
    let authSession: AuthSession

    @StateObject private var vm: InvoiceSnapViewModel
    @ObservedObject private var sender = InvoiceSnapSender.shared
    @Environment(\.dismiss) private var dismiss
    @Environment(\.itAppStyle) private var appStyle

    @State private var showScanner = false
    @State private var showFiles = false
    @State private var photoItems: [PhotosPickerItem] = []

    init(authSession: AuthSession) {
        self.authSession = authSession
        _vm = StateObject(wrappedValue: InvoiceSnapViewModel(authSession: authSession))
    }

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 12) {
                    if vm.reviewing != nil { reviewBody } else { mainBody }
                    if let m = vm.message, !m.isEmpty {
                        Text(m)
                            .font(appStyle.font(.subheadline))
                            .foregroundStyle(vm.messageIsError ? appStyle.attention : appStyle.tenant)
                            .accessibilityAddTraits(.updatesFrequently)
                    }
                }
                .padding(16)
                .frame(maxWidth: .infinity, alignment: .leading)
            }
            .background(appStyle.page)
            .navigationTitle(vm.reviewing != nil ? "What I read" : "Snap an invoice")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    if vm.reviewing != nil { Button("Back") { vm.closeReview() } }
                    else { Button("Close") { dismiss() } }
                }
            }
        }
        .task { await vm.start() }
        .task { await vm.keepFresh() }
        .onChange(of: sender.changes) { _, _ in Task { await vm.reload() } }
        .fullScreenCover(isPresented: $showScanner) {
            InvoiceScannerView(limit: InvoiceSnapLogic.maxPages - vm.draft.count, onFinish: { images in showScanner = false; vm.add(images: images) },
                               onCancel: { showScanner = false })
                .ignoresSafeArea()
        }
        .fileImporter(isPresented: $showFiles, allowedContentTypes: [.pdf, .image], allowsMultipleSelection: true) { result in
            if case .success(let urls) = result {
                for url in urls.prefix(InvoiceSnapLogic.maxPages) { vm.add(fileAt: url) }
            }
        }
        .onChange(of: photoItems) { _, items in
            guard !items.isEmpty else { return }
            photoItems = []
            Task {
                vm.importing += 1
                defer { vm.importing -= 1 }
                for item in items {
                    if let data = try? await item.loadTransferable(type: Data.self) { vm.add(imageData: data) }
                }
            }
        }
    }

    // MARK: - Main

    @ViewBuilder private var mainBody: some View {
        Text(InvoiceSnapLogic.intro)
            .font(appStyle.font(.body))
            .foregroundStyle(appStyle.text)

        if !vm.draft.isEmpty {
            Text("This invoice: \(InvoiceSnapLogic.pageCountWords(vm.draft.count))")
                .font(appStyle.font(.subheadline, weight: .semibold))
                .foregroundStyle(appStyle.text)
            ForEach(Array(vm.draft.enumerated()), id: \.element.id) { i, page in
                HStack(spacing: 12) {
                    InvoicePageThumb(source: .data(page.data), isPDF: page.isPDF)
                    Text("Page \(i + 1)\(page.isPDF ? " (PDF)" : "")")
                        .font(appStyle.font(.subheadline))
                        .foregroundStyle(appStyle.text)
                    Spacer()
                    Button("Remove") { vm.remove(page) }
                        .buttonStyle(.borderless)
                        .tint(appStyle.meta)
                        .frame(minHeight: 44)
                }
            }
        }

        captureButtons

        if !vm.draft.isEmpty {
            Button {
                Task { await vm.send() }
            } label: {
                Text("Send \(InvoiceSnapLogic.pageCountWords(vm.draft.count))").frame(maxWidth: .infinity, minHeight: 36)
            }
            .buttonStyle(.borderedProminent)
            .tint(appStyle.tenant)
            .disabled(vm.importing > 0)
        }

        ForEach(vm.waiting) { snap in waitingRow(snap) }

        let ready = vm.readyBatches
        if !ready.isEmpty {
            Text("Ready for you")
                .font(appStyle.font(.headline))
                .foregroundStyle(appStyle.text)
                .padding(.top, 8)
        }
        ForEach(ready, id: \.id) { b in readyRow(b) }

        if vm.loading && vm.waiting.isEmpty && ready.isEmpty { ProgressView().padding(.top, 8) }
        if vm.loadFailed && !vm.loading {
            Text("You're offline. Reading and review need a signal; what you snap is saved on your phone and sent when you're back.")
                .font(appStyle.font(.footnote))
                .foregroundStyle(appStyle.meta)
        }
    }

    @ViewBuilder private var captureButtons: some View {
        let slots = max(1, InvoiceSnapLogic.maxPages - vm.draft.count)
        VStack(spacing: 10) {
            if InvoiceScannerView.isAvailable {
                Button { showScanner = true } label: {
                    Label(vm.draft.isEmpty ? "Take a photo" : "Add a page", systemImage: "camera")
                        .frame(maxWidth: .infinity, minHeight: 36)
                }
                .buttonStyle(.borderedProminent)
                .tint(appStyle.tenant)
                .disabled(!vm.canAddPage || vm.importing > 0)
            }
            HStack(spacing: 10) {
                PhotosPicker(selection: $photoItems, maxSelectionCount: slots, matching: .images) {
                    Label("Photo library", systemImage: "photo").frame(maxWidth: .infinity, minHeight: 36)
                }
                .buttonStyle(.bordered)
                .tint(appStyle.tenant)
                .disabled(!vm.canAddPage || vm.importing > 0)
                Button { showFiles = true } label: {
                    Label("PDF or file", systemImage: "doc").frame(maxWidth: .infinity, minHeight: 36)
                }
                .buttonStyle(.bordered)
                .tint(appStyle.tenant)
                .disabled(!vm.canAddPage || vm.importing > 0)
            }
        }
    }

    private func waitingRow(_ snap: InvoiceSnapStore.Snap) -> some View {
        VStack(alignment: .leading, spacing: 6) {
            ScrollView(.horizontal, showsIndicators: false) {
                HStack(spacing: 8) {
                    ForEach(snap.pages, id: \.self) { url in
                        InvoicePageThumb(source: .file(url), isPDF: url.pathExtension.lowercased() == "pdf", size: 48)
                    }
                }
            }
            Text(InvoiceSnapLogic.waitingWords(state: snap.state, detail: snap.detail, online: sender.online)
                 + " (\(InvoiceSnapLogic.pageCountWords(snap.pages.count)))")
                .font(appStyle.font(.subheadline))
                .foregroundStyle(appStyle.text)
            HStack {
                if snap.state != InvoiceSnapLogic.statePending {
                    Button("Try again") { Task { await vm.retry(snap) } }.buttonStyle(.bordered).tint(appStyle.tenant)
                }
                Button("Throw away") { vm.discard(snap) }.buttonStyle(.borderless).tint(appStyle.meta)
            }
            .frame(minHeight: 44)
        }
        .padding(.top, 8)
    }

    private func readyRow(_ b: InvoiceSnapLogic.Batch) -> some View {
        VStack(alignment: .leading, spacing: 6) {
            Text(InvoiceSnapLogic.foundWords(b))
                .font(appStyle.font(.subheadline))
                .foregroundStyle(appStyle.text)
            HStack {
                if b.status == "ready" {
                    Button("Review") { vm.review(b) }.buttonStyle(.borderedProminent).tint(appStyle.tenant)
                }
                Button("Throw away") { Task { await vm.discard(b) } }.buttonStyle(.borderless).tint(appStyle.meta)
            }
            .frame(minHeight: 44)
        }
        .padding(.top, 4)
    }

    // MARK: - Review

    @ViewBuilder private var reviewBody: some View {
        if let r = vm.reviewing {
            if !r.read.isEmpty {
                Text(r.read).font(appStyle.font(.subheadline, weight: .semibold)).foregroundStyle(appStyle.text)
            }
            Text(InvoiceSnapLogic.reviewNote)
                .font(appStyle.font(.footnote))
                .foregroundStyle(appStyle.meta)
            ForEach($vm.edits) { $e in
                VStack(alignment: .leading, spacing: 6) {
                    Toggle(isOn: $e.keep) {
                        Text(e.name.isEmpty ? "Service" : e.name)
                            .font(appStyle.font(.body))
                            .foregroundStyle(appStyle.text)
                    }
                    .tint(appStyle.tenant)
                    if e.keep {
                        HStack(spacing: 8) {
                            TextField("Name", text: $e.name).textFieldStyle(.roundedBorder)
                            if !e.variesByClient {
                                TextField("Price", text: $e.price).textFieldStyle(.roundedBorder)
                                    .keyboardType(.decimalPad)
                                    .frame(width: 110)
                            }
                        }
                        TextField("Unit (optional)", text: $e.unit).textFieldStyle(.roundedBorder)
                        Toggle("Price varies by client", isOn: $e.variesByClient)
                            .font(appStyle.font(.subheadline))
                            .foregroundStyle(appStyle.text)
                            .tint(appStyle.tenant)
                        if e.variesByClient {
                            Text(InvoiceSnapLogic.perClientWords(e)).font(appStyle.font(.caption)).foregroundStyle(appStyle.meta)
                        }
                    }
                    if let seen = InvoiceSnapLogic.seenWords(e) {
                        Text(seen).font(appStyle.font(.caption)).foregroundStyle(appStyle.meta)
                    }
                }
                .padding(.vertical, 6)
            }
            let n = InvoiceSnapLogic.keptCount(vm.edits)
            HStack {
                if vm.busy { ProgressView() }
                Button {
                    Task { await vm.confirm() }
                } label: {
                    Text(n == 0 ? "Nothing to add" : "Add \(n) to my services").frame(maxWidth: .infinity, minHeight: 36)
                }
                .buttonStyle(.borderedProminent)
                .tint(appStyle.tenant)
                .disabled(n == 0 || vm.busy)
            }
            Button("Throw away") { Task { await vm.discard(r) } }
                .buttonStyle(.borderless)
                .tint(appStyle.meta)
                .disabled(vm.busy)
                .frame(minHeight: 44)
        }
    }
}
