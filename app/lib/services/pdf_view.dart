import 'package:material_ui/material_ui.dart';
import 'package:pdfrx/pdfrx.dart';

/// Shows a PDF that is streamed from [uri] (pages appear while the file is still downloading).
/// [loading] is shown with the bytes so far; [error] when the file cannot be had.
typedef PdfViewBuilder = Widget Function({
  required Uri uri,
  required Map<String, String> headers,
  required Widget Function(int done, int? total) loading,
  required Widget Function(Object error) error,
});

/// The phone's viewer (PDFium through pdfrx). Tests replace it: PDFium is not in the test host.
Widget phonePdfView({
  required Uri uri,
  required Map<String, String> headers,
  required Widget Function(int done, int? total) loading,
  required Widget Function(Object error) error,
}) => PdfViewer.uri(
  uri,
  headers: headers,
  timeout: const Duration(seconds: 30),
  params: PdfViewerParams(
    backgroundColor: Colors.transparent,
    loadingBannerBuilder: (context, done, total) => loading(done, total),
    errorBannerBuilder: (context, e, stackTrace, documentRef) => error(e),
  ),
);
