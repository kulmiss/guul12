import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart' show StringCharacters;

/// Keeps a text box within [max] letters counted the way the server counts them (code points,
/// PHP mb_strlen). A box's own `maxLength` counts what the student sees: 👍🏽 is one there but
/// two for the server, so text the box takes could be refused by the server. Over the limit, the
/// text is cut between whole characters (never inside an emoji).
class CodePointLimit extends TextInputFormatter {
  const CodePointLimit(this.max);

  final int max;

  @override
  TextEditingValue formatEditUpdate(TextEditingValue oldValue, TextEditingValue newValue) {
    if (newValue.text.runes.length <= max) return newValue;
    final kept = StringBuffer();
    var count = 0;
    for (final character in newValue.text.characters) {
      final size = character.runes.length;
      if (count + size > max) break;
      kept.write(character);
      count += size;
    }
    final text = kept.toString();
    return TextEditingValue(
      text: text,
      selection: TextSelection.collapsed(offset: text.length),
    );
  }
}
