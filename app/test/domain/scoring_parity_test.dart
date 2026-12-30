import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:guul12/data/models.dart';
import 'package:guul12/domain/scoring.dart';

/// The app marks answers on the phone and the server marks them again; both must agree, or a
/// student sees "Correct!" that the server counts as wrong. The server's tests read the same file.
void main() {
  test('the app marks the shared cases like the server', () {
    final doc = asMap(jsonDecode(File('../shared/scoring-cases.json').readAsStringSync()));
    final cases = asList(doc['cases']).map(asMap).toList();
    expect(cases.length, greaterThan(50));

    const scorer = AnswerScorer();
    final wrong = [
      for (final c in cases)
        if (scorer.isCorrect(
              QuestionType.fromWire(asString(c['type'])),
              asMap(c['key']),
              c['response'],
            ) !=
            asBool(c['correct']))
          asString(c['why']),
    ];
    expect(wrong, isEmpty);
  });
}
