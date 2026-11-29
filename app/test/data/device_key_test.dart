import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:guul12/data/api_client.dart';
import 'package:guul12/data/repository.dart';
import 'package:guul12/services/device_key.dart';

import '../support/fake_server.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('the phone code for the invite rule', () {
    test('a new install sends it once, with the first registration only', () async {
      final (repo, server, _) = await makeRepository();
      expect(await repo.syncAll(), isTrue);
      expect(await repo.syncAll(), isTrue);

      expect(server.deviceKeys, [testDeviceKey]);
      expect(server.lateDeviceKeys, isEmpty, reason: 'already known from the registration');
    });

    test('an app installed before the check sends it once after the update', () async {
      final (old, server, tokens) = await makeRepository(deviceKey: const NoDeviceKey());
      expect(await old.syncAll(), isTrue);
      expect(server.deviceKeys, [null]);

      final updated = Repository(
        api: old.api,
        db: old.db,
        tokens: tokens,
        deviceKey: FakeDeviceKey(testDeviceKey),
      );
      expect(await updated.syncAll(), isTrue);
      expect(await updated.syncAll(), isTrue);

      expect(server.lateDeviceKeys, [testDeviceKey]);
      expect(server.registrations, 1, reason: 'the same account, not a new one');
    });

    test('offline: the late code never blocks anything and is sent on the next sync', () async {
      final (old, server, tokens) = await makeRepository(deviceKey: const NoDeviceKey());
      expect(await old.syncAll(), isTrue);
      final updated = Repository(
        api: old.api,
        db: old.db,
        tokens: tokens,
        deviceKey: FakeDeviceKey(testDeviceKey),
      );

      server.online = false;
      await updated.ensureSession();
      expect(server.lateDeviceKeys, isEmpty);

      server.online = true;
      expect(await updated.syncAll(), isTrue);
      expect(server.lateDeviceKeys, [testDeviceKey]);
    });

    test('entering a friend\'s code sends the phone code', () async {
      final (repo, server, _) = await makeRepository();
      await repo.ensureSession();

      await repo.enterReferralCode('friend');
      expect(server.referralDeviceKeys, [testDeviceKey]);
    });

    test('a phone without a code cannot enter one (and asks nothing of the server)', () async {
      final (repo, server, _) = await makeRepository(deviceKey: const NoDeviceKey());
      await repo.ensureSession();

      await expectLater(
        repo.enterReferralCode('friend'),
        throwsA(isA<ApiException>().having((e) => e.code, 'code', 'phone_unknown')),
      );
      expect(server.referralDeviceKeys, isEmpty);
    });
  });

  group('PhoneDeviceKey', () {
    const channel = MethodChannel('guul12/device-test');
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    tearDown(() => messenger.setMockMethodCallHandler(channel, null));

    test('asks Android once and keeps a well-formed code', () async {
      var calls = 0;
      messenger.setMockMethodCallHandler(channel, (call) async {
        calls++;
        expect(call.method, 'deviceKey');
        return 'cd' * 32;
      });
      final key = PhoneDeviceKey(channel: channel);
      expect(await key.read(), 'cd' * 32);
      expect(await key.read(), 'cd' * 32);
      expect(calls, 1);
    });

    test('anything that is not a SHA-256 hex code is refused', () async {
      for (final bad in <String?>[
        null,
        '',
        'CD' * 32,
        'cd' * 31,
        '${'cd' * 32}0',
        'raw-android-id',
      ]) {
        messenger.setMockMethodCallHandler(channel, (call) async => bad);
        expect(await PhoneDeviceKey(channel: channel).read(), isNull, reason: '$bad');
      }
    });

    test('no Android side or an error: null, never a crash', () async {
      expect(await PhoneDeviceKey(channel: channel).read(), isNull, reason: 'no handler');
      messenger.setMockMethodCallHandler(
        channel,
        (call) async => throw PlatformException(code: 'x'),
      );
      expect(await PhoneDeviceKey(channel: channel).read(), isNull);
    });
  });
}
