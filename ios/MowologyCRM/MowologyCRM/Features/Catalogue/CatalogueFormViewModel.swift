//
//  CatalogueFormViewModel.swift
//  MowologyCRM
//
//  Loads the categories and units, and sends one new catalogue item to /crm/api/product-quick-add.php.
//  Needs a connection: there is deliberately no queue, because the server checks for an existing item first.
//

import Foundation

@MainActor
final class CatalogueFormViewModel: ObservableObject {
    @Published var categories: [CatalogueOption] = []
    @Published var units: [CatalogueOption] = []
    @Published var loadNote: String?
    @Published var saving = false

    private let authSession: AuthSession
    init(authSession: AuthSession) { self.authSession = authSession }

    private func request(_ method: String) -> URLRequest? {
        guard let url = Server.url("/crm/api/product-quick-add.php") else { return nil }
        var r = URLRequest(url: url)
        r.httpMethod = method
        r.timeoutInterval = 30
        r.setValue("application/json", forHTTPHeaderField: "Accept")
        if let token = authSession.token { r.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization") }
        return r
    }

    func loadOptions() async {
        guard categories.isEmpty && units.isEmpty, let r = request("GET") else { return }
        do {
            let (data, resp) = try await URLSession.shared.data(for: r)
            let status = (resp as? HTTPURLResponse)?.statusCode ?? 0
            guard status == 200, let json = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any] else {
                loadNote = status == 403 ? CatalogueFormLogic.noPermissionMessage : "The lists couldn't be loaded. You can still add it."
                return
            }
            func options(_ key: String, label: ([String: Any]) -> String?) -> [CatalogueOption] {
                (json[key] as? [[String: Any]] ?? []).compactMap { row in
                    guard let id = (row["id"] as? Int) ?? Int("\(row["id"] ?? "")"), let name = label(row) else { return nil }
                    return CatalogueOption(id: id, name: name)
                }
            }
            categories = options("categories") { $0["name"] as? String }
            units = options("units") { row in
                let name = row["name"] as? String ?? ""
                return name.isEmpty ? (row["abbreviation"] as? String) : name
            }
        } catch {
            loadNote = "No signal, so the lists didn't load. You can still add it once you're back online."
        }
    }

    func save(_ fields: [String: String], kind: CatalogueKind) async -> CatalogueFormLogic.Outcome {
        guard !saving else { return .failed("Still adding. Please wait a moment.") }
        guard var r = request("POST") else { return .failed("It couldn't be saved. Nothing was added.") }
        saving = true
        defer { saving = false }
        r.setValue("application/x-www-form-urlencoded; charset=utf-8", forHTTPHeaderField: "Content-Type")
        var allowed = CharacterSet.alphanumerics
        allowed.insert(charactersIn: "-._~")
        r.httpBody = fields.sorted { $0.key < $1.key }.map {
            "\($0.key)=\($0.value.addingPercentEncoding(withAllowedCharacters: allowed) ?? "")"
        }.joined(separator: "&").data(using: .utf8)
        do {
            let (data, resp) = try await URLSession.shared.data(for: r)
            let status = (resp as? HTTPURLResponse)?.statusCode ?? 0
            if status == 401 { authSession.logout() }
            return CatalogueFormLogic.outcome(status: status,
                                              json: (try? JSONSerialization.jsonObject(with: data)) as? [String: Any], kind: kind)
        } catch {
            return .noSignal(CatalogueFormLogic.noSignalMessage(kind))
        }
    }
}
