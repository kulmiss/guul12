package com.kulmiss.guul12

import android.annotation.SuppressLint
import android.os.SystemClock
import android.provider.Settings
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel
import java.security.MessageDigest

class MainActivity : FlutterActivity() {
    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        // Time since the phone started, in milliseconds. The exam clock uses it because the student
        // cannot change it (unlike the phone clock).
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "guul12/clock").setMethodCallHandler { call, result ->
            if (call.method == "elapsedRealtime") result.success(SystemClock.elapsedRealtime()) else result.notImplemented()
        }
        // A one-way code of this phone for the invite rule "a friend counts on a NEW phone". Only the
        // SHA-256 of the Android ID leaves this method; the ID itself is never sent or stored.
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "guul12/device").setMethodCallHandler { call, result ->
            if (call.method == "deviceKey") result.success(deviceKey()) else result.notImplemented()
        }
    }

    // ANDROID_ID is the app-scoped ID Google Play allows for fraud prevention (no permission needed).
    @SuppressLint("HardwareIds")
    private fun deviceKey(): String? {
        val id = Settings.Secure.getString(contentResolver, Settings.Secure.ANDROID_ID)
        if (id.isNullOrBlank()) return null
        val digest = MessageDigest.getInstance("SHA-256").digest("guul12:$id".toByteArray(Charsets.UTF_8))
        return digest.joinToString("") { "%02x".format(it) }
    }
}
