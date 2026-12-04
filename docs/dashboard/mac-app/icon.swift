// Draws the app icon (Ittai indigo square, gold gauge) into an .iconset folder. Run by build.sh.
import Cocoa
let out = CommandLine.arguments[1]
try? FileManager.default.createDirectory(atPath: out, withIntermediateDirectories: true)
func draw(_ px: Int) -> Data {
    let img = NSImage(size: NSSize(width: px, height: px))
    img.lockFocus()
    let r = NSRect(x: 0, y: 0, width: px, height: px).insetBy(dx: CGFloat(px) * 0.06, dy: CGFloat(px) * 0.06)
    NSColor(red: 0x23/255, green: 0x3A/255, blue: 0x5E/255, alpha: 1).setFill()
    NSBezierPath(roundedRect: r, xRadius: CGFloat(px) * 0.22, yRadius: CGFloat(px) * 0.22).fill()
    NSColor(red: 0xA8/255, green: 0x84/255, blue: 0x3A/255, alpha: 1).setFill()
    NSBezierPath(roundedRect: NSRect(x: r.minX, y: r.minY, width: r.width, height: r.height * 0.045), xRadius: 0, yRadius: 0).fill()
    if let sym = NSImage(systemSymbolName: "gauge.medium", accessibilityDescription: nil)?
        .withSymbolConfiguration(NSImage.SymbolConfiguration(pointSize: CGFloat(px) * 0.5, weight: .semibold)) {
        let tinted = NSImage(size: sym.size); tinted.lockFocus()
        sym.draw(at: .zero, from: .zero, operation: .sourceOver, fraction: 1)
        NSColor.white.set(); NSRect(origin: .zero, size: sym.size).fill(using: .sourceAtop); tinted.unlockFocus()
        tinted.draw(in: NSRect(x: CGFloat(px)/2 - sym.size.width/2, y: CGFloat(px)/2 - sym.size.height/2 + CGFloat(px) * 0.02, width: sym.size.width, height: sym.size.height))
    }
    img.unlockFocus()
    let rep = NSBitmapImageRep(data: img.tiffRepresentation!)!
    return rep.representation(using: .png, properties: [:])!
}
for (name, px) in [("16x16", 16), ("16x16@2x", 32), ("32x32", 32), ("32x32@2x", 64), ("128x128", 128), ("128x128@2x", 256), ("256x256", 256), ("256x256@2x", 512), ("512x512", 512), ("512x512@2x", 1024)] {
    try! draw(px).write(to: URL(fileURLWithPath: out + "/icon_\(name).png"))
}
