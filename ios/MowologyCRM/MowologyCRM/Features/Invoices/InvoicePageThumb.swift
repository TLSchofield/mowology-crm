//
//  InvoicePageThumb.swift
//  MowologyCRM
//
//  A small picture of one invoice page, so the owner can see what was scanned before sending and what is waiting to
//  send (Tim, 2026-11-30: "no thumbnail, I was unsure"). Decoded small with ImageIO, off the main thread, so a 2400 px
//  page is never held at full size. A PDF shows a document icon.
//

import ImageIO
import SwiftUI

struct InvoicePageThumb: View {
    enum Source { case data(Data), file(URL) }
    let source: Source
    let isPDF: Bool
    var size: CGFloat = 56

    @Environment(\.itAppStyle) private var appStyle
    @State private var image: UIImage?

    var body: some View {
        ZStack {
            RoundedRectangle(cornerRadius: 6).fill(appStyle.surface)
            if let image {
                Image(uiImage: image).resizable().scaledToFill()
            } else {
                Image(systemName: isPDF ? "doc.text" : "photo").foregroundStyle(appStyle.meta)
            }
        }
        .frame(width: size, height: size)
        .clipShape(RoundedRectangle(cornerRadius: 6))
        .overlay(RoundedRectangle(cornerRadius: 6).stroke(appStyle.line, lineWidth: 1))
        .accessibilityHidden(true)   // the row's text names the page
        .task {
            guard !isPDF else { return }
            let px = size * 3
            let src = source
            image = await Task.detached(priority: .utility) { Self.decode(src, maxPixel: px) }.value
        }
    }

    nonisolated private static func decode(_ source: Source, maxPixel: CGFloat) -> UIImage? {
        let imageSource: CGImageSource?
        switch source {
        case .data(let d): imageSource = CGImageSourceCreateWithData(d as CFData, nil)
        case .file(let u): imageSource = CGImageSourceCreateWithURL(u as CFURL, nil)
        }
        guard let imageSource else { return nil }
        let options: [CFString: Any] = [
            kCGImageSourceCreateThumbnailFromImageAlways: true,
            kCGImageSourceCreateThumbnailWithTransform: true,
            kCGImageSourceThumbnailMaxPixelSize: maxPixel,
        ]
        return CGImageSourceCreateThumbnailAtIndex(imageSource, 0, options as CFDictionary).map { UIImage(cgImage: $0) }
    }
}
