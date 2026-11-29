import 'dart:async';

import 'package:flutter/services.dart';

/// A one-way code of this phone (SHA-256 of the Android ID, made on the phone), used only for the
/// invite rule "a friend counts on a NEW phone" (QUESTIONS #40). The Android ID itself never
/// leaves the phone, and the server stores only a keyed hash of this code.
abstract interface class DeviceKey {
  /// 64 lowercase hex characters, or null where the phone cannot be asked.
  Future<String?> read();
}

final _shape = RegExp(r'^[a-f0-9]{64}$');

/// Asks Android once (channel `guul12/device`, see MainActivity.kt) and keeps the answer.
class PhoneDeviceKey implements DeviceKey {
  PhoneDeviceKey({this.channel = const MethodChannel('guul12/device')});

  final MethodChannel channel;
  String? _key;

  @override
  Future<String?> read() async {
    final known = _key;
    if (known != null) return known;
    try {
      final value = await channel
          .invokeMethod<String>('deviceKey')
          .timeout(const Duration(seconds: 2));
      if (value != null && _shape.hasMatch(value)) _key = value;
    } on MissingPluginException {
      return null;
    } on PlatformException {
      return null;
    } on TimeoutException {
      return null;
    }
    return _key;
  }
}

/// No phone code (tests, other platforms).
class NoDeviceKey implements DeviceKey {
  const NoDeviceKey();

  @override
  Future<String?> read() async => null;
}

/// For tests: a fixed code.
class FakeDeviceKey implements DeviceKey {
  const FakeDeviceKey(this.key);

  final String? key;

  @override
  Future<String?> read() async => key;
}
