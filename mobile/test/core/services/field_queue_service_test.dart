import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:hive/hive.dart';
import 'package:mobile/core/services/field_queue_service.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Priority 5/6 coverage: the offline queue is a real embedded DB (Hive) with
/// a per-submission lifecycle (pending/syncing/synced/failed), not a single
/// opaque JSON blob — and it must transparently migrate any queue left over
/// from the previous shared_preferences-only implementation.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late Directory tempDir;

  QueuedSubmission sample({String? localId, DateTime? createdAt}) => QueuedSubmission(
        localId: localId ?? 'local-1',
        projectId: 1,
        formId: 2,
        dataJson: {'note': 'x'},
        gpsLat: 6.13,
        gpsLng: 1.22,
        formName: 'Fiche test',
        createdAt: createdAt ?? DateTime(2026, 1, 1),
      );

  setUp(() async {
    tempDir = await Directory.systemTemp.createTemp('field_queue_test');
    await FieldQueueService.instance.resetForTests();
    Hive.init(tempDir.path);
    SharedPreferences.setMockInitialValues({});
    await FieldQueueService.instance.init();
  });

  tearDown(() async {
    await FieldQueueService.instance.resetForTests();
    await tempDir.delete(recursive: true);
  });

  test('add persists a submission with default pending status', () async {
    await FieldQueueService.instance.add(sample());

    final all = await FieldQueueService.instance.getAll();
    expect(all, hasLength(1));
    expect(all.first.status, SubmissionStatus.pending);
    expect(all.first.retryCount, 0);
  });

  test('remove deletes the submission by localId', () async {
    await FieldQueueService.instance.add(sample());
    await FieldQueueService.instance.remove('local-1');

    expect(await FieldQueueService.instance.getAll(), isEmpty);
  });

  test('updateStatus tracks per-submission failure state independently of other items', () async {
    await FieldQueueService.instance.add(sample(localId: 'a'));
    await FieldQueueService.instance.add(sample(localId: 'b'));

    await FieldQueueService.instance.updateStatus(
      'a',
      SubmissionStatus.failed,
      lastError: 'Le serveur a refusé cette collecte.',
      retryCount: 1,
      failureReason: 'rejected',
    );

    final all = await FieldQueueService.instance.getAll();
    final a = all.firstWhere((s) => s.localId == 'a');
    final b = all.firstWhere((s) => s.localId == 'b');

    expect(a.status, SubmissionStatus.failed);
    expect(a.retryCount, 1);
    expect(a.failureReason, 'rejected');
    // The other queued item must be completely unaffected.
    expect(b.status, SubmissionStatus.pending);
    expect(b.retryCount, 0);
  });

  test('retry count increments across repeated failures (auto-retry-limit tracking)', () async {
    await FieldQueueService.instance.add(sample());

    for (var i = 1; i <= 3; i++) {
      await FieldQueueService.instance.updateStatus('local-1', SubmissionStatus.failed, retryCount: i);
    }

    final all = await FieldQueueService.instance.getAll();
    expect(all.first.retryCount, 3);
  });

  test('getAll orders submissions oldest-first', () async {
    await FieldQueueService.instance.add(sample(localId: 'newer', createdAt: DateTime(2026, 1, 2)));
    await FieldQueueService.instance.add(sample(localId: 'older', createdAt: DateTime(2026, 1, 1)));

    final all = await FieldQueueService.instance.getAll();
    expect(all.map((s) => s.localId).toList(), ['older', 'newer']);
  });

  test('migrates a legacy shared_preferences queue on init and removes the old key', () async {
    // Simulate a pre-upgrade install: reset to a state where init() hasn't
    // run yet, with data sitting in the old shared_preferences blob.
    await FieldQueueService.instance.resetForTests();
    SharedPreferences.setMockInitialValues({
      'field_submission_queue': '''
        [{
          "local_id": "legacy-1",
          "project_id": 1,
          "form_id": 2,
          "activity_id": null,
          "data_json": {"note": "old"},
          "gps_lat": 6.1,
          "gps_lng": 1.2,
          "photo_paths": [],
          "form_name": "Ancienne fiche",
          "created_at": "2025-06-01T10:00:00.000"
        }]
      ''',
    });

    await FieldQueueService.instance.init();

    final all = await FieldQueueService.instance.getAll();
    expect(all, hasLength(1));
    expect(all.first.localId, 'legacy-1');
    // Fields absent from the legacy format get sane defaults, not nulls that crash parsing.
    expect(all.first.status, SubmissionStatus.pending);
    expect(all.first.retryCount, 0);

    final prefs = await SharedPreferences.getInstance();
    expect(prefs.getString('field_submission_queue'), isNull);
  });
}
