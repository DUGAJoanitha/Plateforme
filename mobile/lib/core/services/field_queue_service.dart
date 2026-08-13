import 'dart:convert';

import 'package:flutter/foundation.dart' show visibleForTesting;
import 'package:hive/hive.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Per-submission lifecycle state, tracked individually rather than the
/// queue being a single opaque blob — a screen can show exactly which
/// items are mid-sync vs. permanently failed vs. still waiting.
enum SubmissionStatus { pending, syncing, synced, failed }

SubmissionStatus _statusFromName(String? name) =>
    SubmissionStatus.values.firstWhere((s) => s.name == name, orElse: () => SubmissionStatus.pending);

/// A field submission waiting to be sent — either because it was created
/// while offline, or because the live submit attempt failed.
class QueuedSubmission {
  final String localId;
  final int projectId;
  final int formId;
  final int? activityId;
  final Map<String, dynamic> dataJson;
  final double? gpsLat;
  final double? gpsLng;
  final List<String> photoPaths;
  final List<String> documentPaths;
  final String? signaturePath;
  final String formName;
  final DateTime createdAt;
  final SubmissionStatus status;
  final int retryCount;
  final String? lastError;
  final String? failureReason;
  final DateTime? nextRetryAt;

  QueuedSubmission({
    required this.localId,
    required this.projectId,
    required this.formId,
    this.activityId,
    required this.dataJson,
    this.gpsLat,
    this.gpsLng,
    this.photoPaths = const [],
    this.documentPaths = const [],
    this.signaturePath,
    required this.formName,
    required this.createdAt,
    this.status = SubmissionStatus.pending,
    this.retryCount = 0,
    this.lastError,
    this.failureReason,
    this.nextRetryAt,
  });

  QueuedSubmission copyWith({
    SubmissionStatus? status,
    int? retryCount,
    String? lastError,
    String? failureReason,
    DateTime? nextRetryAt,
    bool clearNextRetryAt = false,
  }) =>
      QueuedSubmission(
        localId: localId,
        projectId: projectId,
        formId: formId,
        activityId: activityId,
        dataJson: dataJson,
        gpsLat: gpsLat,
        gpsLng: gpsLng,
        photoPaths: photoPaths,
        documentPaths: documentPaths,
        signaturePath: signaturePath,
        formName: formName,
        createdAt: createdAt,
        status: status ?? this.status,
        retryCount: retryCount ?? this.retryCount,
        lastError: lastError ?? this.lastError,
        failureReason: failureReason ?? this.failureReason,
        nextRetryAt: clearNextRetryAt ? null : (nextRetryAt ?? this.nextRetryAt),
      );

  Map<String, dynamic> toJson() => {
        'local_id': localId,
        'project_id': projectId,
        'form_id': formId,
        'activity_id': activityId,
        'data_json': dataJson,
        'gps_lat': gpsLat,
        'gps_lng': gpsLng,
        'photo_paths': photoPaths,
        'document_paths': documentPaths,
        'signature_path': signaturePath,
        'form_name': formName,
        'created_at': createdAt.toIso8601String(),
        'status': status.name,
        'retry_count': retryCount,
        'last_error': lastError,
        'failure_reason': failureReason,
        'next_retry_at': nextRetryAt?.toIso8601String(),
      };

  factory QueuedSubmission.fromJson(Map<String, dynamic> json) => QueuedSubmission(
        localId: json['local_id'] as String,
        projectId: json['project_id'] as int,
        formId: json['form_id'] as int,
        activityId: json['activity_id'] as int?,
        dataJson: Map<String, dynamic>.from(json['data_json'] as Map),
        gpsLat: (json['gps_lat'] as num?)?.toDouble(),
        gpsLng: (json['gps_lng'] as num?)?.toDouble(),
        photoPaths: List<String>.from(json['photo_paths'] as List? ?? []),
        documentPaths: List<String>.from(json['document_paths'] as List? ?? []),
        signaturePath: json['signature_path'] as String?,
        formName: json['form_name'] as String? ?? '',
        createdAt: DateTime.parse(json['created_at'] as String),
        status: _statusFromName(json['status'] as String?),
        retryCount: json['retry_count'] as int? ?? 0,
        lastError: json['last_error'] as String?,
        failureReason: json['failure_reason'] as String?,
        nextRetryAt: json['next_retry_at'] != null ? DateTime.parse(json['next_retry_at'] as String) : null,
      );
}

/// Local offline queue for field submissions — distinct from the backend's
/// own "pending" validation status. This is purely "not yet reached the
/// server", stored on-device so an agent can keep collecting without signal.
///
/// Backed by Hive (a real embedded DB) rather than a single JSON blob in
/// shared_preferences, so each submission carries its own status
/// (pending/syncing/synced/failed) instead of the queue being all-or-nothing.
/// [init] migrates any pre-existing shared_preferences queue on first launch
/// after the upgrade, then removes the legacy blob.
class FieldQueueService {
  FieldQueueService._();
  static final FieldQueueService instance = FieldQueueService._();

  static const _boxName = 'field_submission_queue';
  static const _legacyPrefsKey = 'field_submission_queue';

  Box<Map>? _box;
  bool _initialized = false;

  Future<void> init() async {
    if (_initialized) return;
    _box = await Hive.openBox<Map>(_boxName);
    await _migrateFromSharedPreferences();
    _initialized = true;
  }

  /// Test-only: closes the current box and clears initialization state so a
  /// test can point Hive at a fresh temp directory and call [init] again.
  /// Production code never calls this — the singleton initializes once in
  /// main().
  @visibleForTesting
  Future<void> resetForTests() async {
    if (_box != null && _box!.isOpen) await _box!.close();
    _box = null;
    _initialized = false;
  }

  Future<void> _migrateFromSharedPreferences() async {
    final prefs = await SharedPreferences.getInstance();
    final raw = prefs.getString(_legacyPrefsKey);
    if (raw == null || raw.isEmpty) return;

    try {
      final list = jsonDecode(raw) as List;
      for (final entry in list) {
        final json = Map<String, dynamic>.from(entry as Map);
        json['status'] ??= SubmissionStatus.pending.name;
        json['retry_count'] ??= 0;
        await _box!.put(json['local_id'] as String, json);
      }
    } catch (_) {
      // Corrupt legacy blob — nothing usable to carry over, don't block startup on it.
    }

    await prefs.remove(_legacyPrefsKey);
  }

  Box<Map> get _requireBox {
    final box = _box;
    if (box == null) {
      throw StateError('FieldQueueService.init() must be awaited before use (called once in main()).');
    }
    return box;
  }

  Future<List<QueuedSubmission>> getAll() async {
    return _requireBox.values.map((m) => QueuedSubmission.fromJson(Map<String, dynamic>.from(m))).toList()
      ..sort((a, b) => a.createdAt.compareTo(b.createdAt));
  }

  Future<void> add(QueuedSubmission submission) => _requireBox.put(submission.localId, submission.toJson());

  Future<void> remove(String localId) => _requireBox.delete(localId);

  Future<void> updateStatus(
    String localId,
    SubmissionStatus status, {
    String? lastError,
    int? retryCount,
    String? failureReason,
    DateTime? nextRetryAt,
    bool clearNextRetryAt = false,
  }) async {
    final existing = _requireBox.get(localId);
    if (existing == null) return;

    final updated = QueuedSubmission.fromJson(Map<String, dynamic>.from(existing)).copyWith(
      status: status,
      retryCount: retryCount,
      lastError: lastError,
      failureReason: failureReason,
      nextRetryAt: nextRetryAt,
      clearNextRetryAt: clearNextRetryAt,
    );
    await _requireBox.put(localId, updated.toJson());
  }
}
