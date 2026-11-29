import CoreImage
import CoreImage.CIFilterBuiltins
import UIKit
import Vision

/// Finds the receipt's edges in a camera photo, crops and straightens it, and measures whether it is good
/// enough to read (fills the frame, roughly square-on, sharp). The server reads cleaner text from the crop;
/// a weak photo gets the "Hold flat, fill the frame" hint with Retake / Use this photo. Best effort: when no
/// receipt edges are found the photo is kept as it was.
enum ReceiptPhotoPrep {
    static let hintText = "Hold flat, fill the frame"

    /// The receipt's longer side should cover at least this share of the photo's matching side.
    static let minFill = 0.5
    /// Largest corner-angle departure from square before the photo counts as skewed.
    static let maxSkewDegrees = 22.0
    /// Variance of the Laplacian on a 600 px wide grey copy; below this the text is soft.
    /// Measured on synthetic receipt text at 1000 px wide (Mac harness, 2026-11-06): sharp 520–1430, a 1 px
    /// Gaussian blur 78–250, 2 px (barely legible) 11–29. Not yet checked on real crew photos, so it sits
    /// low: only clearly blurred photos get the hint, and the crew can always use the photo anyway.
    static let minSharpness = 40.0
    /// Below this the segmentation guess is not trusted to crop.
    static let minConfidence: Float = 0.6

    struct Outcome {
        let image: UIImage
        let cropped: Bool
        let fill: Double
        let skewDegrees: Double
        let sharpness: Double

        var isBlurry: Bool { sharpness < ReceiptPhotoPrep.minSharpness }
        var isSkewed: Bool { skewDegrees > ReceiptPhotoPrep.maxSkewDegrees }
        var isSmall: Bool { fill < ReceiptPhotoPrep.minFill }
        var needsHint: Bool { isBlurry || isSkewed || isSmall }
        /// A long, narrow slip (till roll, fuel pump slip, long invoice): its header digits are only a few hundred pixels wide
        /// when the whole slip is in one frame, and the first lines were lost at 661 px wide in the 2026-11-28 reader test.
        var isThinLongSlip: Bool {
            let w = image.size.width, h = image.size.height
            let long = max(w, h), short = min(w, h)
            return short > 0 && long / short >= ReceiptPhotoPrep.longSlipAspect && short < ReceiptPhotoPrep.longSlipMinWidth
        }
    }

    /// A slip at least this many times longer than it is wide counts as long.
    static let longSlipAspect: CGFloat = 2.8
    /// A long slip narrower than this (pixels) is asked for again, closer or in two shots.
    static let longSlipMinWidth: CGFloat = 900

    /// Longest side worked on: enough for the 1920 px upload, far lighter than a 12 MP original.
    // 3600 (was 2600): a long slip is cropped out of a frame whose long side is capped here, so its width was capped too.
    private static let workingMaxDim: CGFloat = 3600
    private static let ciContext = CIContext(options: [.useSoftwareRenderer: false])

    /// `alreadyCropped`: a page from the document camera — its edges and angle are done; only sharpness is checked.
    /// `turnByPrinting`: also turn the result so the printing reads normally (the shot can fire before the receipt is lined up).
    static func prepare(_ photo: UIImage, alreadyCropped: Bool = false, turnByPrinting: Bool = false) -> Outcome {
        let done = prepareAsShot(photo, alreadyCropped: alreadyCropped)
        guard turnByPrinting, let cg = done.image.cgImage,
              let turned = turn(cg, quarterTurns: ReceiptPrintTurn.quarterTurns(votes: printingVotes(cg))) else { return done }
        return Outcome(image: turned, cropped: done.cropped, fill: done.fill, skewDegrees: done.skewDegrees, sharpness: done.sharpness)
    }

    /// Characters in printed lines running right, down, left and up in the photo. Apple's reader finds sideways text
    /// without being told, and each line's corners say which way it runs.
    private static func printingVotes(_ image: CGImage) -> [Int] {
        let request = VNRecognizeTextRequest()
        request.recognitionLevel = .accurate
        request.usesLanguageCorrection = false
        try? VNImageRequestHandler(cgImage: image, options: [:]).perform([request])
        var votes = [0, 0, 0, 0]
        let w = Double(image.width), h = Double(image.height)
        for line in request.results ?? [] {
            guard let text = line.topCandidates(1).first?.string else { continue }
            let dx = Double(line.topRight.x - line.topLeft.x) * w, dy = Double(line.topRight.y - line.topLeft.y) * h
            let way = abs(dx) >= abs(dy) ? (dx >= 0 ? 0 : 2) : (dy < 0 ? 1 : 3)
            votes[way] += text.filter { $0.isLetter || $0.isNumber }.count
        }
        return votes
    }

    /// The photo with the turn drawn into its pixels (the server strips orientation flags). Nil when no turn is needed.
    private static func turn(_ image: CGImage, quarterTurns: Int) -> UIImage? {
        let ways: [Int: CGImagePropertyOrientation] = [1: .left, 2: .down, 3: .right]
        guard let way = ways[quarterTurns] else { return nil }
        let turned = CIImage(cgImage: image).oriented(way)
        guard let cg = ciContext.createCGImage(turned, from: turned.extent) else { return nil }
        return UIImage(cgImage: cg)
    }

    private static func prepareAsShot(_ photo: UIImage, alreadyCropped: Bool) -> Outcome {
        let upright = uprightCopy(photo)
        guard let cg = upright.cgImage else {
            return Outcome(image: photo, cropped: false, fill: 1, skewDegrees: 0, sharpness: .greatestFiniteMagnitude)
        }
        if alreadyCropped {
            return Outcome(image: upright, cropped: true, fill: 1, skewDegrees: 0, sharpness: sharpness(of: cg))
        }
        let w = CGFloat(cg.width), h = CGFloat(cg.height)

        var quad: VNRectangleObservation?
        let request = VNDetectDocumentSegmentationRequest()
        do {
            try VNImageRequestHandler(cgImage: cg, options: [:]).perform([request])
            quad = request.results?.first
        } catch {
            quad = nil
        }

        guard let q = quad, q.confidence >= minConfidence else {
            return Outcome(image: upright, cropped: false, fill: 0, skewDegrees: 0, sharpness: sharpness(of: cg))
        }

        // Corners in pixels, origin bottom-left (Vision's and Core Image's frame alike).
        let corners = expanded([q.topLeft, q.topRight, q.bottomRight, q.bottomLeft], by: 0.015)
            .map { CGPoint(x: min(max($0.x, 0), 1) * w, y: min(max($0.y, 0), 1) * h) }
        let xs = corners.map(\.x), ys = corners.map(\.y)
        let fill = max(Double((xs.max()! - xs.min()!) / w), Double((ys.max()! - ys.min()!) / h))
        let skew = maxCornerSkew(corners)

        let filter = CIFilter.perspectiveCorrection()
        filter.inputImage = CIImage(cgImage: cg)
        filter.topLeft = corners[0]
        filter.topRight = corners[1]
        filter.bottomRight = corners[2]
        filter.bottomLeft = corners[3]
        guard let out = filter.outputImage,
              out.extent.width >= 200, out.extent.height >= 200,
              let croppedCG = ciContext.createCGImage(out, from: out.extent) else {
            return Outcome(image: upright, cropped: false, fill: fill, skewDegrees: skew, sharpness: sharpness(of: cg))
        }
        return Outcome(image: UIImage(cgImage: croppedCG), cropped: true, fill: fill, skewDegrees: skew,
                       sharpness: sharpness(of: croppedCG))
    }

    /// The photo drawn upright (camera photos carry their rotation as a flag) and no larger than the working size.
    private static func uprightCopy(_ image: UIImage) -> UIImage {
        let size = image.size
        let scale = min(1, workingMaxDim / max(size.width, size.height))
        let target = CGSize(width: (size.width * scale).rounded(), height: (size.height * scale).rounded())
        let format = UIGraphicsImageRendererFormat.default()
        format.scale = 1
        return UIGraphicsImageRenderer(size: target, format: format).image { _ in
            image.draw(in: CGRect(origin: .zero, size: target))
        }
    }

    /// Push each corner a little away from the centre so the crop never shaves the receipt's printed edge.
    private static func expanded(_ pts: [CGPoint], by f: CGFloat) -> [CGPoint] {
        let cx = pts.map(\.x).reduce(0, +) / CGFloat(pts.count)
        let cy = pts.map(\.y).reduce(0, +) / CGFloat(pts.count)
        return pts.map { CGPoint(x: $0.x + ($0.x - cx) * f * 2, y: $0.y + ($0.y - cy) * f * 2) }
    }

    /// Largest departure of any corner angle from 90°, in degrees (0 for a photo taken square-on).
    static func maxCornerSkew(_ c: [CGPoint]) -> Double {
        var worst = 0.0
        for i in 0..<c.count {
            let p = c[i], a = c[(i + c.count - 1) % c.count], b = c[(i + 1) % c.count]
            let v1 = CGVector(dx: a.x - p.x, dy: a.y - p.y), v2 = CGVector(dx: b.x - p.x, dy: b.y - p.y)
            let len = hypot(v1.dx, v1.dy) * hypot(v2.dx, v2.dy)
            guard len > 0 else { continue }
            let cosA = max(-1, min(1, (v1.dx * v2.dx + v1.dy * v2.dy) / len))
            worst = max(worst, abs(acos(Double(cosA)) * 180 / .pi - 90))
        }
        return worst
    }

    /// Variance of the Laplacian over a 600 px wide grey copy: high for crisp print, low for a blurred photo.
    static func sharpness(of image: CGImage) -> Double {
        let width = 600
        let height = max(1, min(3000, Int(Double(image.height) * Double(width) / Double(max(image.width, 1)))))
        var pixels = [UInt8](repeating: 0, count: width * height)
        let drawn: Bool = pixels.withUnsafeMutableBytes { buf in
            guard let ctx = CGContext(data: buf.baseAddress, width: width, height: height, bitsPerComponent: 8,
                                      bytesPerRow: width, space: CGColorSpaceCreateDeviceGray(),
                                      bitmapInfo: CGImageAlphaInfo.none.rawValue) else { return false }
            ctx.interpolationQuality = .medium
            ctx.draw(image, in: CGRect(x: 0, y: 0, width: width, height: height))
            return true
        }
        guard drawn, width > 2, height > 2 else { return .greatestFiniteMagnitude }
        var sum = 0.0, sumSq = 0.0, n = 0.0
        for y in 1..<(height - 1) {
            let row = y * width
            for x in 1..<(width - 1) {
                let i = row + x
                let lap = 4 * Double(pixels[i]) - Double(pixels[i - 1]) - Double(pixels[i + 1])
                    - Double(pixels[i - width]) - Double(pixels[i + width])
                sum += lap
                sumSq += lap * lap
                n += 1
            }
        }
        let mean = sum / n
        return sumSq / n - mean * mean
    }
}
