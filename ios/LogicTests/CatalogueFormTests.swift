import Foundation

func eq<T: Equatable>(_ a: T, _ b: T, _ label: String) {
    guard a == b else { fatalError("\(label): expected \(b), got \(a)") }
}

eq(CatalogueFormLogic.normalizedPrice("45"), "45.00", "whole")
eq(CatalogueFormLogic.normalizedPrice("$1,200.5"), "1200.50", "thousands")
eq(CatalogueFormLogic.normalizedPrice("12,50"), "12.50", "decimal comma")
eq(CatalogueFormLogic.normalizedPrice("1,200"), "1200.00", "thousands comma")
eq(CatalogueFormLogic.normalizedPrice("abc"), nil, "letters")
eq(CatalogueFormLogic.normalizedPrice("-3"), nil, "negative")
eq(CatalogueFormLogic.normalizedPrice(" "), nil, "blank")

eq(CatalogueFormLogic.disabledReason(name: " ", price: "", cost: "", kind: .service), "Enter a service name", "service name")
eq(CatalogueFormLogic.disabledReason(name: "Visit", price: "", cost: "", kind: .service), "Enter a price", "service price")
eq(CatalogueFormLogic.disabledReason(name: "Visit", price: "x", cost: "", kind: .service), "Enter a price as a number, like 45 or 45.50", "bad price")
eq(CatalogueFormLogic.disabledReason(name: "Visit", price: "45", cost: "", kind: .service), nil, "service ok")
eq(CatalogueFormLogic.disabledReason(name: "Salt", price: "", cost: "", kind: .product), nil, "product ok blank")
eq(CatalogueFormLogic.disabledReason(name: "", price: "", cost: "", kind: .product), "Enter a product name", "product name")
eq(CatalogueFormLogic.disabledReason(name: "Salt", price: "", cost: "zz", kind: .product), "Enter what you pay as a number, like 12.50", "bad cost")

let f = CatalogueFormLogic.fields(kind: .product, name: " Salt ", price: "", cost: "3", categoryId: 2, unitId: nil, description: "")
eq(f, ["kind": "product", "name": "Salt", "price": "0.00", "cost": "3.00", "category_id": "2"], "product fields")
let g = CatalogueFormLogic.fields(kind: .service, name: "Visit", price: "45", cost: "9", categoryId: nil, unitId: 4, description: "Hi")
eq(g, ["kind": "service", "name": "Visit", "price": "45.00", "unit_type_id": "4", "description": "Hi"], "service fields")

eq(CatalogueFormLogic.outcome(status: 200, json: ["success": true, "message": "Added"], kind: .service), .saved("Added"), "saved")
eq(CatalogueFormLogic.outcome(status: 200, json: ["success": false, "duplicate": true, "message": "Already: Visit"], kind: .service), .duplicate("Already: Visit"), "duplicate")
eq(CatalogueFormLogic.outcome(status: 403, json: ["error": "x"], kind: .service), .noPermission, "403")
eq(CatalogueFormLogic.outcome(status: 422, json: ["success": false, "message": "Bad"], kind: .service), .failed("Bad"), "failed")
eq(CatalogueFormLogic.noSignalMessage(.service), "No signal. Adding a service needs a connection.", "no signal")
eq(CatalogueFormLogic.previewLine(name: " ", price: "45", unitName: "Visit"), nil, "no name no preview")
eq(CatalogueFormLogic.previewLine(name: "Garden care", price: "45", unitName: "Visit"), "Garden care \u{00B7} $45.00 per visit", "preview")
eq(CatalogueFormLogic.previewLine(name: "Garden care", price: "45", unitName: "Per visit"), "Garden care \u{00B7} $45.00 per visit", "preview per")
eq(CatalogueFormLogic.previewLine(name: "Salt", price: "", unitName: nil), "Salt \u{00B7} Price not set", "preview no price")
eq(CatalogueFormLogic.previewLine(name: "Salt", price: "2", unitName: nil), "Salt \u{00B7} $2.00", "preview no unit")
eq(CatalogueFormLogic.duplicateName(typed: "ga", existing: ["Garden care"]), nil, "short")
eq(CatalogueFormLogic.duplicateName(typed: "garden", existing: ["Garden care"]), "Garden care", "typed inside")
eq(CatalogueFormLogic.duplicateName(typed: "Garden  Care weekly", existing: ["garden care"]), "garden care", "existing inside, spaces")
eq(CatalogueFormLogic.duplicateName(typed: "Hedge", existing: ["Garden care"]), nil, "no match")
eq(CatalogueFormLogic.duplicateName(typed: "Hedge", existing: []), nil, "no list")
eq(CatalogueFormLogic.addedCountText(0), nil, "zero")
eq(CatalogueFormLogic.addedCountText(2), "2 added", "count")
print("CatalogueFormTests passed")
