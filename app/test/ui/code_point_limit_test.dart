import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:guul12/l10n/generated/app_localizations.dart';
import 'package:guul12/ui/screens/profile_fields.dart';
import 'package:guul12/ui/widgets/code_point_limit.dart';
import 'package:material_ui/material_ui.dart';

TextEditingValue typed(String text) => TextEditingValue(
  text: text,
  selection: TextSelection.collapsed(offset: text.length),
);

void main() {
  // The server counts letters as code points (PHP mb_strlen); a text box counts what the student
  // sees. 👍🏽 is one on screen and two for the server, so a box could take text the server refuses.
  const limit = CodePointLimit(5);

  test('text within the limit is kept as typed', () {
    expect(limit.formatEditUpdate(typed('abc'), typed('abcde')).text, 'abcde');
    expect(limit.formatEditUpdate(typed(''), typed('👍🏽ab')).text, '👍🏽ab');
  });

  test('text over the limit is cut where the server would still take it', () {
    expect(limit.formatEditUpdate(typed('abcde'), typed('abcdef')).text, 'abcde');
    // Pasted at once: cut, and never in the middle of an emoji.
    final cut = limit.formatEditUpdate(typed(''), typed('👍🏽👍🏽👍🏽')).text;
    expect(cut, '👍🏽👍🏽');
    expect(cut.runes.length, lessThanOrEqualTo(5));
    expect(
      limit.formatEditUpdate(typed(''), typed('👍🏽👍🏽👍🏽')).selection.baseOffset,
      cut.length,
    );
  });

  testWidgets('the city box takes no more than the server does', (tester) async {
    final city = TextEditingController();
    addTearDown(city.dispose);
    await tester.pumpWidget(
      MaterialApp(
        localizationsDelegates: AppLocalizations.localizationsDelegates,
        supportedLocales: AppLocalizations.supportedLocales,
        home: Scaffold(body: CityField(controller: city)),
      ),
    );

    await tester.enterText(find.byType(TextField), '👍🏽' * 40);

    expect(city.text.runes.length, lessThanOrEqualTo(64));
    expect(city.text, '👍🏽' * 32);
  });
}
