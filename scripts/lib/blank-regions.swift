// scripts/lib/blank-regions.swift — crop a screenshot and paint solid boxes over regions (macOS, no dependencies).
//   swift scripts/lib/blank-regions.swift <in.png> <out.png> <cropTop> <cropBottom> [x,y,w,h ...]
// Used by codex-screen-review.sh so no status bar, notification icons or personal text leave this Mac.
import AppKit
import Foundation

let a = CommandLine.arguments
guard a.count >= 5, let top = Int(a[3]), let bottom = Int(a[4]),
      let img = NSImage(contentsOfFile: a[1]),
      let rep = img.representations.first as? NSBitmapImageRep ?? NSBitmapImageRep(data: img.tiffRepresentation ?? Data()) else {
    FileHandle.standardError.write("usage: blank-regions.swift in out cropTop cropBottom [x,y,w,h…]\n".data(using: .utf8)!); exit(2)
}
let w = rep.pixelsWide, h = rep.pixelsHigh
guard top >= 0, bottom >= 0, top + bottom < h else { FileHandle.standardError.write("crop too large\n".data(using: .utf8)!); exit(2) }
let outH = h - top - bottom
guard let ctx = CGContext(data: nil, width: w, height: outH, bitsPerComponent: 8, bytesPerRow: 0,
                          space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue),
      let cg = rep.cgImage else { exit(2) }
// CoreGraphics origin is bottom-left; draw the full image shifted so the cropped band shows.
ctx.draw(cg, in: CGRect(x: 0, y: -bottom, width: w, height: h))
ctx.setFillColor(CGColor(red: 0.2, green: 0.2, blue: 0.2, alpha: 1))
for r in a.dropFirst(5) {
    let p = r.split(separator: ",").compactMap { Int($0) }
    guard p.count == 4 else { FileHandle.standardError.write("bad region \(r)\n".data(using: .utf8)!); exit(2) }
    // regions are given in the ORIGINAL image's top-left coordinates
    let y = outH - (p[1] - top) - p[3]
    ctx.fill(CGRect(x: p[0], y: y, width: p[2], height: p[3]))
}
guard let outImg = ctx.makeImage() else { exit(2) }
let outRep = NSBitmapImageRep(cgImage: outImg)
guard let png = outRep.representation(using: .png, properties: [:]) else { exit(2) }
try png.write(to: URL(fileURLWithPath: a[2]))
