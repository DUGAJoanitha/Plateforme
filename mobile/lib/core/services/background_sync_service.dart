import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/widgets.dart';
import 'package:hive_flutter/hive_flutter.dart';
import 'package:workmanager/workmanager.dart';

import 'field_queue_service.dart';
import 'queue_sync_engine.dart';

const _periodicTaskName = 'field-collection-sync';
const _periodicTaskUniqueName = 'field-collection-sync-periodic';

/// OS-level background retry for the offline field-collection queue — the
/// same QueueSyncEngine the foreground screen uses, run on a schedule the
/// operating system controls rather than a Dart Timer that only exists
/// while the app process is alive.
///
/// Real platform limits, not implementation choices:
/// - **Android** (WorkManager): 15 minutes is the OS-enforced floor for a
///   periodic task — asking for anything shorter is silently clamped up to
///   it. Requires `INTERNET` and `ACCESS_NETWORK_STATE` permissions in
///   AndroidManifest.xml (both already needed for the app's normal API
///   calls) and, on Android 12+, `dontkillme`-style battery-optimisation
///   exemptions are NOT requested here — a user can still have the OS
///   defer or skip runs under aggressive battery saving.
/// - **iOS** (BGTaskScheduler, what workmanager uses under the hood):
///   background execution is granted *opportunistically* by the OS based on
///   usage patterns — there is no guaranteed interval, and it will not run
///   at all if the user force-quits the app (swipes it away) rather than
///   just backgrounding it. Requires the `BGTaskSchedulerPermittedIdentifiers`
///   entry in Info.plist (see ios/Runner/Info.plist) and the "Background
///   fetch"/"Background processing" capability enabled in Xcode.
///
/// Neither platform's background execution has been run on a real device
/// from this environment — only `flutter analyze`/`flutter test` verify the
/// Dart side compiles and the engine's logic is correct in isolation.
/// Confirm actual OS-triggered runs on a physical device/emulator.
class BackgroundSyncService {
  static Future<void> initialize() async {
    // WorkManager (Android) / BGTaskScheduler (iOS) have no web equivalent —
    // PluginUtilities.getCallbackHandle() throws UnimplementedError on web,
    // which would otherwise crash startup before runApp() ever runs. The
    // web build already has no offline queue to speak of in the same sense
    // (no OS-level background execution model at all), so this is simply a
    // no-op there — the foreground QueueSyncEngine (timer + connectivity
    // listener) is the only sync path on web, same as it always was.
    if (kIsWeb) return;

    await Workmanager().initialize(callbackDispatcher);
    await Workmanager().registerPeriodicTask(
      _periodicTaskUniqueName,
      _periodicTaskName,
      frequency: const Duration(minutes: 15),
      constraints: Constraints(networkType: NetworkType.connected),
      existingWorkPolicy: ExistingWorkPolicy.keep,
    );
  }
}

/// Runs in a separate background isolate spawned by the OS — none of the
/// running app's state (Hive boxes already open, static instances) carries
/// over, so everything this needs is re-initialized from scratch here.
@pragma('vm:entry-point')
void callbackDispatcher() {
  Workmanager().executeTask((task, inputData) async {
    WidgetsFlutterBinding.ensureInitialized();
    await Hive.initFlutter();
    await FieldQueueService.instance.init();

    try {
      await QueueSyncEngine.sync();
    } catch (_) {
      // Never let a sync failure make WorkManager think the task itself
      // crashed — an individual item's failure is already recorded on the
      // queue entry by the engine; the task run as a whole still succeeded.
    }

    return Future.value(true);
  });
}
