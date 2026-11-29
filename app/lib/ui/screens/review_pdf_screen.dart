import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../app/providers.dart';
import '../../data/api_client.dart';
import '../../data/models.dart';
import '../widgets/common.dart';
import 'textbook_review_screen.dart';

/// Where the viewer streams the solved PDF from (a new sign-in header each time it is opened).
final _pdfSourceProvider = FutureProvider.autoDispose
    .family<({Uri uri, Map<String, String> headers}), (int, ReviewPdf)>(
      (ref, key) => ref.watch(repositoryProvider).reviewPdfSource(key.$1, key.$2),
    );

/// The solved review exercise of one unit as a PDF, streamed from the server (online only;
/// free for every student, DECISIONS #84).
class ReviewPdfScreen extends ConsumerStatefulWidget {
  const ReviewPdfScreen({required this.unitId, super.key});

  final int unitId;

  @override
  ConsumerState<ReviewPdfScreen> createState() => _ReviewPdfScreenState();
}

class _ReviewPdfScreenState extends ConsumerState<ReviewPdfScreen> {
  /// Bumped by "Try again": a new viewer starts a new download.
  int _attempt = 0;

  void _retry() {
    ref
      ..invalidate(textbookReviewProvider(widget.unitId))
      ..invalidate(_pdfSourceProvider);
    setState(() => _attempt++);
  }

  @override
  Widget build(BuildContext context) {
    final l = context.l10n;
    final unit = ref
        .watch(catalogProvider)
        .value
        ?.units
        .where((u) => u.id == widget.unitId)
        .firstOrNull;
    final review = ref.watch(textbookReviewProvider(widget.unitId));
    final failed = MessageView(
      icon: Icons.wifi_off_rounded,
      message: l.reviewPdfError,
      onRetry: _retry,
    );
    return Scaffold(
      appBar: AppBar(title: Text(unit == null ? l.reviewPdf : l.reviewPdfTitle(unit.number))),
      body: switch (review) {
        AsyncData(:final value) => switch (value.pdf) {
          null => MessageView(icon: Icons.picture_as_pdf_outlined, message: l.reviewPdfMissing),
          final pdf => switch (ref.watch(_pdfSourceProvider((widget.unitId, pdf)))) {
            AsyncData(value: final source) => KeyedSubtree(
              key: ValueKey('pdf-$_attempt-${pdf.version}'),
              child: ref.watch(pdfViewProvider)(
                uri: source.uri,
                headers: source.headers,
                loading: (done, total) => _Loading(done: done, total: total ?? pdf.bytes),
                error: (_) => failed,
              ),
            ),
            AsyncError() => failed,
            _ => const LoadingView(),
          },
        },
        AsyncError(:final error) =>
          error is ApiException && error.isOffline
              ? failed
              : MessageView(message: l.commonError, onRetry: _retry),
        _ => const LoadingView(),
      },
    );
  }
}

/// "Loading the PDF… 40%" with a bar (the size is known from the server).
class _Loading extends StatelessWidget {
  const _Loading({required this.done, required this.total});

  final int done;
  final int total;

  @override
  Widget build(BuildContext context) {
    final share = total <= 0 ? null : (done / total).clamp(0.0, 1.0);
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(32),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(
              context.l10n.reviewPdfLoading(((share ?? 0) * 100).round()),
              style: Theme.of(context).textTheme.bodyLarge,
            ),
            const SizedBox(height: 12),
            SizedBox(width: 220, child: LinearProgressIndicator(value: share)),
          ],
        ),
      ),
    );
  }
}
