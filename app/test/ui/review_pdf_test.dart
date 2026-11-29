import 'package:flutter_test/flutter_test.dart';
import 'package:guul12/app/providers.dart';
import 'package:guul12/data/models.dart';
import 'package:material_ui/material_ui.dart';

import '../support/app_harness.dart';
import '../support/fake_server.dart';
import '../support/review_fixture.dart';

/// Stands in for the PDFium viewer (not in the test host): records what it was asked to open
/// and shows the screen's own loading or error view.
class FakePdfView {
  final opened = <(Uri, Map<String, String>)>[];

  /// What the next viewer shows: null = a page, else a loading share or an error.
  (int, int?)? loading;
  Object? error;

  Widget call({
    required Uri uri,
    required Map<String, String> headers,
    required Widget Function(int done, int? total) loading,
    required Widget Function(Object error) error,
  }) {
    opened.add((uri, headers));
    final e = this.error;
    if (e != null) return error(e);
    final l = this.loading;
    if (l != null) return loading(l.$1, l.$2);
    return const Center(child: Text('PDF PAGE'));
  }
}

FakeServer serverWith(Map<String, Object?>? pdf) {
  final server = FakeServer();
  onboardedProfile(server);
  server.reviews[11] = {...sampleReview(), 'pdf': pdf};
  return server;
}

Future<FakePdfView> openReview(WidgetTester tester, FakeServer server) async {
  final view = FakePdfView();
  await pumpGuul(tester, server: server, overrides: [pdfViewProvider.overrideWithValue(view.call)]);
  await tapOn(tester, find.text('Study'));
  await tapOn(tester, find.text('Physics'));
  await tapOn(tester, find.text('Unit 2: Two-dimensional motion'));
  await tapOn(tester, find.text('Review exercise (textbook)'));
  return view;
}

void main() {
  test('the review reads its PDF, and none when there is none', () {
    final review = TextbookReview.fromJson({
      ...sampleReview(),
      'pdf': {'version': 'abc123def456', 'bytes': 340254},
    });
    expect(review.pdf?.version, 'abc123def456');
    expect(review.pdf?.bytes, 340254);
    expect(TextbookReview.fromJson({...sampleReview(), 'pdf': null}).pdf, isNull);
    expect(TextbookReview.fromJson(sampleReview()).pdf, isNull, reason: 'saved before the field');
  });

  testWidgets('no PDF uploaded: no PDF button', (tester) async {
    final view = await openReview(tester, serverWith(null));
    expect(find.text('Unit 2 review exercise'), findsOneWidget);
    expect(find.byTooltip('Solved PDF'), findsNothing);
    expect(view.opened, isEmpty);
  });

  testWidgets('the PDF button streams the solved PDF with the sign-in', (tester) async {
    final view = await openReview(tester, serverWith({'version': 'abc123def456', 'bytes': 1000}));

    await tapOn(tester, find.byTooltip('Solved PDF'));
    expect(find.text('Unit 2: solved PDF'), findsOneWidget);
    expect(find.text('PDF PAGE'), findsOneWidget);
    final (uri, headers) = view.opened.single;
    expect(uri.toString(), 'https://api.test/api/v1/units/11/review/pdf?v=abc123def456');
    expect(headers['Authorization'], 'Bearer t1');
    // No price or payment words anywhere on the way (free for everyone).
    expect(find.textContaining('Premium'), findsNothing);

    await tester.pageBack();
    await settle(tester);
    expect(find.text('Unit 2 review exercise'), findsOneWidget);
  });

  testWidgets('while it downloads: how much has arrived', (tester) async {
    final view = await openReview(tester, serverWith({'version': 'v1', 'bytes': 1000}))
      ..loading = (400, null);
    await tapOn(tester, find.byTooltip('Solved PDF'));
    expect(find.text('Loading the PDF… 40%'), findsOneWidget, reason: 'size from the server');
    expect(view.opened, hasLength(1));
  });

  testWidgets('no internet: a clear message, and Try again starts a new download', (tester) async {
    final view = await openReview(tester, serverWith({'version': 'v1', 'bytes': 1000}))
      ..error = Exception('offline');
    await tapOn(tester, find.byTooltip('Solved PDF'));
    expect(
      find.text('The PDF needs the internet. Check your connection and try again.'),
      findsOneWidget,
    );

    view.error = null;
    await tapOn(tester, find.text('Try again'));
    expect(find.text('PDF PAGE'), findsOneWidget);
    expect(view.opened, hasLength(2));
  });
}
