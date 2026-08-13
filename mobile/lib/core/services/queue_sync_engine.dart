import 'field_queue_service.dart';
import 'field_service.dart';
import 'sync_failure_classifier.dart';

/// Outcome of one sync pass, enough for a caller to build its own UI
/// feedback (or, for the background task, just to log/ignore).
class SyncResult {
  final int synced;
  final int waiting;
  const SyncResult({required this.synced, required this.waiting});
}

/// Core "attempt queued items" logic — extracted so FieldCollectionScreen
/// (foreground, driven by a UI timer/connectivity listener/manual tap) and
/// BackgroundSyncService's WorkManager callback (no UI, no BuildContext,
/// runs even when the app is closed) can never let their retry/backoff
/// rules drift apart by being maintained in two places.
class QueueSyncEngine {
  static const maxAutoRetries = 5;

  static int backoffSeconds(int retryCount) => (15 * (1 << retryCount)).clamp(15, 300);

  /// [manual] is true only for an explicit agent-initiated "Réessayer" —
  /// that forces even a definitive (rejected/missing-file) or auto-retry-
  /// exhausted item to try once more. The background task and the periodic
  /// foreground timer both call this with manual: false, so they only ever
  /// touch network-class failures whose backoff window has elapsed.
  /// [onlyLocalId] scopes to a single queued item (the per-tile "Réessayer"
  /// button) — omitted, every eligible item is attempted.
  static Future<SyncResult> sync({bool manual = false, String? onlyLocalId}) async {
    var synced = 0;
    var waiting = 0;

    for (final item in await FieldQueueService.instance.getAll()) {
      if (onlyLocalId != null && item.localId != onlyLocalId) continue;

      if (!manual) {
        final reason = item.failureReason;
        final isDefinitive = reason == SyncFailureReason.rejected.name || reason == SyncFailureReason.missingFile.name;
        final autoRetryExhausted = item.retryCount >= maxAutoRetries;

        if (isDefinitive || autoRetryExhausted) continue;
        if (item.nextRetryAt != null && DateTime.now().isBefore(item.nextRetryAt!)) {
          waiting++;
          continue;
        }
      }

      await FieldQueueService.instance.updateStatus(item.localId, SubmissionStatus.syncing);
      try {
        await FieldService.instance.submit(
          projectId: item.projectId,
          formId: item.formId,
          activityId: item.activityId,
          dataJson: item.dataJson,
          gpsLat: item.gpsLat,
          gpsLng: item.gpsLng,
          photoPaths: item.photoPaths,
          documentPaths: item.documentPaths,
          signaturePath: item.signaturePath,
        );
        await FieldQueueService.instance.remove(item.localId);
        synced++;
      } catch (e) {
        final reason = SyncFailureClassifier.classify(e);
        final nextRetryCount = manual ? item.retryCount : item.retryCount + 1;

        await FieldQueueService.instance.updateStatus(
          item.localId,
          SubmissionStatus.failed,
          lastError: SyncFailureClassifier.messageFor(reason, e),
          retryCount: nextRetryCount,
          failureReason: reason.name,
          nextRetryAt: SyncFailureClassifier.isAutoRetryable(reason)
              ? DateTime.now().add(Duration(seconds: backoffSeconds(nextRetryCount)))
              : null,
          clearNextRetryAt: !SyncFailureClassifier.isAutoRetryable(reason),
        );
      }
    }

    return SyncResult(synced: synced, waiting: waiting);
  }
}
