import 'package:flutter_test/flutter_test.dart';

import '../support/fake_server.dart';
import '../support/review_fixture.dart';

/// A server answer the app cannot read (a server mistake, or a newer server than this app knows)
/// must not replace what the phone has saved: the student keeps the last good copy instead of
/// a saved copy that fails every time it is opened.
void main() {
  test('answers the app cannot read never replace the saved copies', () async {
    final (repo, server, _) = await makeRepository();
    server.reviews[11] = sampleReview();
    await repo.syncAll();
    await repo.downloadChapter(21);
    await repo.textbookReview(11);
    final mocks = await repo.refreshMocks();
    final chapterTitle = (await repo.chapter(21)).header.title;

    server.rawReplies.addAll({
      'GET catalog': '{}',
      'GET mocks': '{}',
      'GET units/11/review': '{}',
      'GET chapters/21': '{}',
      'GET me': '{}',
    });
    await expectLater(repo.refreshCatalog(), throwsFormatException);
    await expectLater(repo.refreshMocks(), throwsFormatException);
    await expectLater(repo.textbookReview(11), throwsFormatException);
    await expectLater(repo.downloadChapter(21), throwsFormatException);
    await expectLater(repo.refreshProfile(), throwsFormatException);

    expect((await repo.catalog()).subjects, hasLength(3));
    expect((await repo.mocks()).map((m) => m.id), mocks.map((m) => m.id));
    expect((await repo.chapter(21)).header.title, chapterTitle);
    expect((await repo.profile()).studentId, 'ST-7K3Q9');
    server.online = false;
    expect((await repo.textbookReview(11)).unitId, 11);
  });

  test('a mock paper the app cannot read is not kept, so it is downloaded again', () async {
    final (repo, server, _) = await makeRepository();
    await repo.ensureSession();
    server.mockHash = 'h1b';
    final header = (await repo.refreshMocks()).first;

    server.rawReplies['GET mocks/1'] = '{}';
    await expectLater(repo.mockPaper(header), throwsFormatException);

    server.rawReplies.remove('GET mocks/1');
    expect((await repo.mockPaper(header)).questions, isNotEmpty);
  });
}
