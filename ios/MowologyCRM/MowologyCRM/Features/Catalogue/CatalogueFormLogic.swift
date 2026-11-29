//
//  CatalogueFormLogic.swift
//  MowologyCRM
//
//  Pure rules for Add → Service and Add → Product: why Save is off, price text to the string the server takes,
//  the request fields, and how the server's answer reads. No UI, no network, so the Mac logic tests can run it.
//

import Foundation

enum CatalogueKind: String {
    case service, product

    var noun: String { self == .service ? "service" : "product" }
}

struct CatalogueOption: Identifiable, Equatable {
    let id: Int
    let name: String
}

enum CatalogueFormLogic {
    /// "12", "12.5", "$1,200.50", "12,50" -> "12.50" style string with two decimals; nil when it is not a non-negative amount.
    static func normalizedPrice(_ text: String) -> String? {
        var s = text.trimmingCharacters(in: .whitespacesAndNewlines)
        s = s.replacingOccurrences(of: "$", with: "").replacingOccurrences(of: " ", with: "")
        guard !s.isEmpty else { return nil }
        if s.contains(",") && !s.contains(".") {
            // "12,50" is a decimal comma; "1,200" is a thousands comma.
            let parts = s.split(separator: ",", omittingEmptySubsequences: false)
            if parts.count == 2, parts[1].count <= 2 { s = s.replacingOccurrences(of: ",", with: ".") }
            else { s = s.replacingOccurrences(of: ",", with: "") }
        } else {
            s = s.replacingOccurrences(of: ",", with: "")
        }
        guard let value = Double(s), value.isFinite, value >= 0, value < 100_000_000 else { return nil }
        return String(format: "%.2f", value)
    }

    /// The reason Save is off, in the order the fields are on screen; nil when it can be saved.
    static func nameReason(_ name: String, kind: CatalogueKind) -> String? {
        FormReasonRules.requiredText(name, reason: "Enter a \(kind.noun) name")
    }

    /// Service price is required; product prices are optional but must be a real amount when typed.
    static func priceReason(_ text: String, kind: CatalogueKind) -> String? {
        let blank = text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
        if blank { return kind == .service ? "Enter a price" : nil }
        return normalizedPrice(text) == nil ? "Enter a price as a number, like 45 or 45.50" : nil
    }

    static func costReason(_ text: String) -> String? {
        let blank = text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
        return blank || normalizedPrice(text) != nil ? nil : "Enter what you pay as a number, like 12.50"
    }

    static func disabledReason(name: String, price: String, cost: String, kind: CatalogueKind) -> String? {
        nameReason(name, kind: kind) ?? priceReason(price, kind: kind) ?? (kind == .product ? costReason(cost) : nil)
    }

    /// Form fields for the server. Empty optional fields are left out.
    static func fields(kind: CatalogueKind, name: String, price: String, cost: String,
                       categoryId: Int?, unitId: Int?, description: String) -> [String: String] {
        var out: [String: String] = ["kind": kind.rawValue,
                                     "name": name.trimmingCharacters(in: .whitespacesAndNewlines)]
        out["price"] = normalizedPrice(price) ?? "0.00"
        if kind == .product, let c = normalizedPrice(cost) { out["cost"] = c }
        if let categoryId { out["category_id"] = String(categoryId) }
        if let unitId { out["unit_type_id"] = String(unitId) }
        let d = description.trimmingCharacters(in: .whitespacesAndNewlines)
        if !d.isEmpty { out["description"] = d }
        return out
    }

    /// The line as it will read on a quote or invoice, updating as the owner types. nil until there is a name.
    static func previewLine(name: String, price: String, unitName: String?) -> String? {
        let n = name.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !n.isEmpty else { return nil }
        guard let p = normalizedPrice(price) else { return "\(n) \u{00B7} Price not set" }
        var out = "\(n) \u{00B7} $\(p)"
        if let u = unitName?.trimmingCharacters(in: .whitespacesAndNewlines), !u.isEmpty {
            out += u.lowercased().hasPrefix("per ") ? " \(u.lowercased())" : " per \(u.lowercased())"
        }
        return out
    }

    private static func squashed(_ s: String) -> String {
        s.lowercased().filter { !$0.isWhitespace }
    }

    /// An existing catalogue name that matches what is being typed (3+ characters, case and spaces ignored,
    /// contains either way). nil when nothing matches or there is no list to compare with.
    static func duplicateName(typed: String, existing: [String]) -> String? {
        let t = squashed(typed)
        guard t.count >= 3 else { return nil }
        return existing.first { e in
            let x = squashed(e)
            return !x.isEmpty && (x.contains(t) || t.contains(x))
        }
    }

    static func addedCountText(_ n: Int) -> String? { n > 0 ? "\(n) added" : nil }

    enum Outcome: Equatable {
        case saved(String)
        case duplicate(String)
        case noPermission
        case noSignal(String)
        case failed(String)
    }

    static func noSignalMessage(_ kind: CatalogueKind) -> String {
        "No signal. Adding a \(kind.noun) needs a connection."
    }

    static let noPermissionMessage = "Your account can't add to the catalogue. Ask the owner to give you access."

    /// Reads the server's answer. `status` is the HTTP status, `json` the decoded body.
    static func outcome(status: Int, json: [String: Any]?, kind: CatalogueKind) -> Outcome {
        let message = (json?["message"] as? String) ?? (json?["error"] as? String)
        if status == 403 { return .noPermission }
        if json?["duplicate"] as? Bool == true {
            return .duplicate(message ?? "That \(kind.noun) is already in your catalogue.")
        }
        if (200..<300).contains(status), json?["success"] as? Bool == true {
            return .saved(message ?? "Added to your catalogue.")
        }
        return .failed(message ?? "It couldn't be saved. Nothing was added.")
    }
}
