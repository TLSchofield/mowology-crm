//
//  InvoiceScannerView.swift
//  MowologyCRM
//
//  The camera for a paper invoice: the system document scanner (VisionKit) finds the edges, flattens the page and
//  takes several pages in one go. Not available on the simulator: the screen then offers the library and files only.
//

import SwiftUI
import VisionKit

struct InvoiceScannerView: UIViewControllerRepresentable {
    /// The scanned pages, in order, when the person taps Save.
    /// How many more pages this invoice can take: the rest of a long scan is never turned into images.
    let limit: Int
    let onFinish: ([UIImage]) -> Void
    let onCancel: () -> Void

    static var isAvailable: Bool { VNDocumentCameraViewController.isSupported }

    func makeUIViewController(context: Context) -> VNDocumentCameraViewController {
        let vc = VNDocumentCameraViewController()
        vc.delegate = context.coordinator
        return vc
    }

    func updateUIViewController(_ vc: VNDocumentCameraViewController, context: Context) {}

    func makeCoordinator() -> Coordinator { Coordinator(self) }

    final class Coordinator: NSObject, VNDocumentCameraViewControllerDelegate {
        let parent: InvoiceScannerView
        init(_ parent: InvoiceScannerView) { self.parent = parent }

        func documentCameraViewController(_ controller: VNDocumentCameraViewController, didFinishWith scan: VNDocumentCameraScan) {
            let pages = (0..<min(scan.pageCount, max(1, parent.limit))).map { scan.imageOfPage(at: $0) }
            parent.onFinish(pages)
        }
        func documentCameraViewControllerDidCancel(_ controller: VNDocumentCameraViewController) { parent.onCancel() }
        func documentCameraViewController(_ controller: VNDocumentCameraViewController, didFailWithError error: Error) { parent.onCancel() }
    }
}
