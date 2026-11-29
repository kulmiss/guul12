import 'package:flutter_test/flutter_test.dart';
import 'package:guul12/data/models.dart';

import '../support/app_harness.dart';
import '../support/fake_server.dart';

/// Owner (29 Nov): every grade shows its subjects as placeholders; content comes later.
FakeServer serverFor({required int grade, String? stream}) {
  final server = FakeServer();
  onboardedProfile(server);
  server.profile.addAll({'grade': grade, 'stream': stream});
  server.subjectGrades.addAll({
    'physics': [9, 10, 11, 12],
    'english': [9, 10, 11, 12],
    'history': [9, 10, 11, 12],
  });
  return server;
}

void main() {
  test('grade tabs: the subject\'s grades plus any grade that has units', () {
    final catalog = Catalog.fromJson({
      'cursor': 1,
      'subjects': [
        {
          'id': 1,
          'code': 'physics',
          'name': 'Physics',
          'stream': null,
          'grades': [10, 9],
          'is_exam_subject': true,
          'sort': 1,
        },
        {
          'id': 2,
          'code': 'aptitude',
          'name': 'Aptitude',
          'stream': null,
          'is_exam_subject': true,
          'sort': 2,
        },
      ],
      'units': [
        {
          'id': 1,
          'subject_id': 1,
          'grade': 12,
          'stream': null,
          'number': 1,
          'title': 'U',
          'sort': 1,
        },
        {
          'id': 2,
          'subject_id': 2,
          'grade': 12,
          'stream': null,
          'number': 1,
          'title': 'V',
          'sort': 1,
        },
      ],
      'chapters': <Object?>[],
    });
    expect(catalog.subject(1)?.grades, [9, 10]);
    expect(catalog.gradeTabsFor(1, null), [9, 10, 12]);
    expect(catalog.subject(2)?.grades, isEmpty, reason: 'older servers send no grades');
    expect(catalog.gradeTabsFor(2, null), [12], reason: 'then only grades with units, as before');
  });

  testWidgets('a Grade 9 student sees Grade 9 as coming soon and can open Grade 12', (
    tester,
  ) async {
    await pumpGuul(tester, server: serverFor(grade: 9));
    await tapOn(tester, find.text('Study'));
    // Grades 9–10 have no streams: every subject is listed.
    expect(find.text('Physics'), findsOneWidget);
    expect(find.text('History'), findsOneWidget);
    await tapOn(tester, find.text('Physics'));

    for (final g in [9, 10, 11, 12]) {
      expect(find.text('Grade $g'), findsOneWidget);
    }
    expect(find.text('Grade 9 Physics is coming soon.'), findsOneWidget);
    expect(find.text('Unit 2: Two-dimensional motion'), findsNothing);

    await tapOn(tester, find.text('Study Grade 12 now'));
    expect(find.text('Unit 2: Two-dimensional motion'), findsOneWidget);
    expect(find.textContaining('coming soon'), findsNothing);

    await tapOn(tester, find.text('Grade 10'));
    expect(find.text('Grade 10 Physics is coming soon.'), findsOneWidget);
  });

  testWidgets('a Grade 12 student starts on Grade 12 with its units', (tester) async {
    await pumpGuul(tester, server: serverFor(grade: 12, stream: 'natural'));
    await tapOn(tester, find.text('Study'));
    expect(find.text('History'), findsNothing, reason: 'other stream');
    await tapOn(tester, find.text('Physics'));
    expect(find.text('Grade 9'), findsOneWidget);
    expect(find.text('Unit 2: Two-dimensional motion'), findsOneWidget);
    expect(find.textContaining('coming soon'), findsNothing);
  });

  testWidgets('a grade with no content anywhere: coming soon, no button', (tester) async {
    await pumpGuul(tester, server: serverFor(grade: 11, stream: 'natural'));
    await tapOn(tester, find.text('Study'));
    await tapOn(tester, find.text('English'));
    expect(find.text('Grade 11 English is coming soon.'), findsOneWidget);
    expect(find.textContaining('Study Grade'), findsNothing);
  });
}
