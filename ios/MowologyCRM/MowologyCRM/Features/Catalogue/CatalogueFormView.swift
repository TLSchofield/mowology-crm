//
//  CatalogueFormView.swift
//  MowologyCRM
//
//  Add → Service and Add → Product (2026-11-29). Same look as Add a task: Cancel left, title, Save right, plain
//  fields. The reason Save is off sits under the first field that needs attention.
//

import SwiftUI

struct ServiceFormView: View {
    let authSession: AuthSession
    var body: some View { CatalogueFormView(authSession: authSession, kind: .service) }
}

struct ProductFormView: View {
    let authSession: AuthSession
    var body: some View { CatalogueFormView(authSession: authSession, kind: .product) }
}

private struct CatalogueFormView: View {
    let authSession: AuthSession
    let kind: CatalogueKind

    @StateObject private var model: CatalogueFormViewModel
    @Environment(\.dismiss) private var dismiss
    @Environment(\.itAppStyle) private var appStyle

    @State private var name = ""
    @State private var price = ""
    @State private var cost = ""
    @State private var description = ""
    @State private var unitId: Int?
    @State private var categoryId: Int?
    @State private var message: String?
    @State private var messageIsDuplicate = false
    @State private var saved = false
    @State private var addedCount = 0
    @ObservedObject private var directory = OfflineDirectory.shared

    init(authSession: AuthSession, kind: CatalogueKind) {
        self.authSession = authSession
        self.kind = kind
        _model = StateObject(wrappedValue: CatalogueFormViewModel(authSession: authSession))
    }

    private var reason: String? {
        CatalogueFormLogic.disabledReason(name: name, price: price, cost: cost, kind: kind)
    }
    private var canSave: Bool { reason == nil && !model.saving && !saved }
    private var noun: String { kind.noun }

    private enum Row { case unit, category, description, cost }
    @State private var expanded: Row?

    private var namePriceReason: String? {
        CatalogueFormLogic.nameReason(name, kind: kind) ?? CatalogueFormLogic.priceReason(price, kind: kind)
    }

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 0) {
                    if let n = CatalogueFormLogic.addedCountText(addedCount) {
                        Text(n).font(appStyle.font(.subheadline, weight: .semibold)).foregroundStyle(appStyle.tenant)
                            .padding(.horizontal, ItSpace.s4).padding(.top, ItSpace.s3)
                    }
                    VStack(alignment: .leading, spacing: ItSpace.s3) {
                        field("Name", text: $name, placeholder: kind == .service ? "What do you call this service?" : "What is it called?")
                        if let r = CatalogueFormLogic.nameReason(name, kind: kind) { ItDisabledReason(r) }
                        if let d = CatalogueFormLogic.duplicateName(typed: name, existing: directory.products.map(\.name)) {
                            Label("You already have \(d)", systemImage: "exclamationmark.circle")
                                .font(appStyle.font(.footnote)).foregroundStyle(appStyle.meta)
                        }
                        field(kind == .service ? "Price" : "What you charge (optional)", text: $price, placeholder: "0.00", decimal: true)
                        if CatalogueFormLogic.nameReason(name, kind: kind) == nil,
                           let r = CatalogueFormLogic.priceReason(price, kind: kind) { ItDisabledReason(r) }
                    }
                    .padding(ItSpace.s4)
                    if let line = CatalogueFormLogic.previewLine(name: name, price: price, unitName: model.units.first { $0.id == unitId }?.name) {
                        VStack(alignment: .leading, spacing: ItSpace.s1) {
                            Text("On a quote or invoice").font(appStyle.font(.caption)).foregroundStyle(appStyle.meta)
                            Text(line).font(appStyle.font(.body, weight: .medium)).foregroundStyle(appStyle.text)
                        }
                        .padding(.horizontal, ItSpace.s4).padding(.bottom, ItSpace.s4)
                        .accessibilityElement(children: .combine)
                    }
                    divider
                    if kind == .product {
                        optionRow(icon: "camera", title: "Photograph the label instead", detail: "Read the name and cost from a photo", trailing: "chevron.right") {
                            dismiss()
                            DispatchQueue.main.asyncAfter(deadline: .now() + 0.35) {
                                NotificationCenter.default.post(name: .mwAddProductOnReceipts, object: nil)
                            }
                        }
                        divider
                        optionRow(icon: "banknote", title: "What you pay", detail: cost.isEmpty ? "Not set" : cost, trailing: expanded == .cost ? "minus" : "plus") { toggle(.cost) }
                        if expanded == .cost {
                            VStack(alignment: .leading, spacing: ItSpace.s2) {
                                box { TextField("0.00", text: $cost).keyboardType(.decimalPad) }
                                if let r = CatalogueFormLogic.costReason(cost) { ItDisabledReason(r) }
                            }.padding(.horizontal, ItSpace.s4).padding(.bottom, ItSpace.s3)
                        }
                    }
                    optionRow(icon: "ruler", title: kind == .service ? "Charged per" : "Unit",
                              detail: label(model.units, unitId, none: kind == .service ? "Not set" : "Not set"),
                              trailing: expanded == .unit ? "minus" : "plus") { toggle(.unit) }
                    if expanded == .unit { picker(model.units, selection: $unitId, none: "Not set") }
                    divider
                    optionRow(icon: "folder", title: "Category", detail: label(model.categories, categoryId, none: "None"),
                              trailing: expanded == .category ? "minus" : "plus") { toggle(.category) }
                    if expanded == .category { picker(model.categories, selection: $categoryId, none: "None") }
                    if kind == .service {
                        divider
                        optionRow(icon: "text.alignleft", title: "Description",
                                  detail: description.isEmpty ? "None" : description, trailing: expanded == .description ? "minus" : "plus") { toggle(.description) }
                        if expanded == .description {
                            box { TextField("Anything the customer should know", text: $description, axis: .vertical) }
                                .padding(.horizontal, ItSpace.s4).padding(.bottom, ItSpace.s3)
                        }
                    }
                    if let note = model.loadNote {
                        Text(note).font(appStyle.font(.footnote)).foregroundStyle(appStyle.meta).padding(ItSpace.s4)
                    }
                    if let message {
                        Text(message)
                            .font(appStyle.font(.footnote))
                            .foregroundStyle(messageIsDuplicate || saved ? appStyle.text : Color.red)
                            .padding(ItSpace.s4)
                    }
                }
            }
            .scrollDismissesKeyboard(.interactively)
            .itAppScreen()
            .itKeyboardDone()
            .navigationTitle("Add a \(noun)")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button { dismiss() } label: { Image(systemName: "xmark.circle.fill").foregroundStyle(appStyle.meta) }
                        .accessibilityLabel("Close")
                }
            }
            .safeAreaInset(edge: .bottom) {
                VStack(spacing: ItSpace.s2) {
                    if let r = reason { ItDisabledReason(r) }
                    Button(model.saving ? "Adding…" : "Add \(noun)") { Task { await save(another: false) } }
                        .buttonStyle(.it(.primary, fullWidth: true))
                        .disabled(!canSave)
                    Button("Add and add another") { Task { await save(another: true) } }
                        .buttonStyle(.it(.outline, fullWidth: true))
                        .disabled(!canSave)
                    if addedCount > 0 {
                        Button("Done") { dismiss() }.buttonStyle(.it(.ghost, fullWidth: true))
                    }
                }
                .padding(ItSpace.s4)
                .background(appStyle.page)
            }
            .task {
                await model.loadOptions()
                await directory.load(using: APIClient(authSession: authSession), prices: true)
            }
        }
    }

    private var divider: some View {
        Rectangle().fill(appStyle.line.opacity(0.5)).frame(height: 8)
    }

    private func toggle(_ row: Row) { expanded = expanded == row ? nil : row }

    private func label(_ options: [CatalogueOption], _ id: Int?, none: String) -> String {
        options.first { $0.id == id }?.name ?? none
    }

    private func box<C: View>(@ViewBuilder _ content: () -> C) -> some View {
        content()
            .padding(ItSpace.s3)
            .frame(minHeight: ItSize.targetPhone)
            .background(RoundedRectangle(cornerRadius: ItRadius.md).fill(appStyle.surface))
            .overlay(RoundedRectangle(cornerRadius: ItRadius.md).strokeBorder(appStyle.line, lineWidth: 1))
    }

    private func field(_ title: String, text: Binding<String>, placeholder: String, decimal: Bool = false) -> some View {
        VStack(alignment: .leading, spacing: ItSpace.s1) {
            Text(title).font(appStyle.font(.subheadline, weight: .semibold)).foregroundStyle(appStyle.text)
            box { TextField(placeholder, text: text).keyboardType(decimal ? .decimalPad : .default) }
        }
    }

    private func optionRow(icon: String, title: String, detail: String, trailing: String, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            HStack(spacing: ItSpace.s3) {
                Image(systemName: icon).font(.system(size: 16)).foregroundStyle(appStyle.tenant).frame(width: 24)
                VStack(alignment: .leading, spacing: 2) {
                    Text(title).font(appStyle.font(.body, weight: .medium)).foregroundStyle(appStyle.text)
                    Text(detail).font(appStyle.font(.caption)).foregroundStyle(appStyle.meta).lineLimit(1)
                }
                Spacer(minLength: ItSpace.s2)
                Image(systemName: trailing).font(.system(size: 14, weight: .semibold)).foregroundStyle(appStyle.tenant)
            }
            .padding(.horizontal, ItSpace.s4)
            .frame(minHeight: ItSize.targetPhone)
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
    }

    private func picker(_ options: [CatalogueOption], selection: Binding<Int?>, none: String) -> some View {
        VStack(alignment: .leading, spacing: 0) {
            ForEach([CatalogueOption(id: -1, name: none)] + options) { o in
                Button {
                    selection.wrappedValue = o.id == -1 ? nil : o.id
                    expanded = nil
                } label: {
                    HStack {
                        Text(o.name).font(appStyle.font(.body)).foregroundStyle(appStyle.text)
                        Spacer()
                        if (selection.wrappedValue ?? -1) == o.id { Image(systemName: "checkmark").foregroundStyle(appStyle.tenant) }
                    }
                    .padding(.horizontal, ItSpace.s4 + 36).frame(minHeight: 44).contentShape(Rectangle())
                }
                .buttonStyle(.plain)
            }
        }
    }

    private func save(another: Bool) async {
        // A second tap while a save is running does nothing (the buttons dim, but taps can queue).
        guard !model.saving else { return }
        message = nil
        messageIsDuplicate = false
        let fields = CatalogueFormLogic.fields(kind: kind, name: name, price: price, cost: cost,
                                               categoryId: categoryId, unitId: unitId, description: description)
        switch await model.save(fields, kind: kind) {
        case .saved(let text):
            if another {
                addedCount += 1
                name = ""; price = ""; cost = ""; description = ""
                expanded = nil
                message = nil
            } else {
                saved = true
                message = text
                try? await Task.sleep(nanoseconds: 1_200_000_000)
                dismiss()
            }
        case .duplicate(let text):
            messageIsDuplicate = true
            message = text
        case .noPermission:
            message = CatalogueFormLogic.noPermissionMessage
        case .noSignal(let text), .failed(let text):
            message = text
        }
    }
}
