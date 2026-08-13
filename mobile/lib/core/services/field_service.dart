import 'dart:convert';

import 'api_client.dart';

/// Field forms & submissions — mirrors Frontend/app/pages/field.vue and the
/// backend's FieldController. schema_json convention (not backend-enforced,
/// just the shape this app and the web app agree on):
///   { "fields": [ { "name": "...", "type": "text|number|select|date|boolean",
///                   "label": "...", "options": ["..."] } ] }
class FieldService {
  FieldService._();
  static final FieldService instance = FieldService._();

  final _client = ApiClient.instance;

  /// [activityId] narrows to forms created for that one activity — a form
  /// is now always tied to a specific activity (see FieldController::
  /// storeForm()), so without this filter an agent assigned to several
  /// activities on the same project would see every one of their forms
  /// mixed together regardless of which activity they're currently
  /// collecting for.
  Future<List<Map<String, dynamic>>> listForms(int projectId, {int? activityId}) async {
    final path = activityId != null
        ? '/v1/projects/$projectId/field/forms?activity_id=$activityId'
        : '/v1/projects/$projectId/field/forms';
    final res = await _client.get(path) as Map<String, dynamic>;
    return ((res['data'] as List?) ?? []).cast<Map<String, dynamic>>();
  }

  Future<Map<String, dynamic>> submit({
    required int projectId,
    required int formId,
    int? activityId,
    required Map<String, dynamic> dataJson,
    double? gpsLat,
    double? gpsLng,
    DateTime? capturedAt,
    List<String> photoPaths = const [],
    List<String> documentPaths = const [],
    String? signaturePath,
  }) async {
    final fields = <String, String>{
      'data_json': jsonEncode(dataJson),
      if (activityId != null) 'activity_id': '$activityId',
      if (gpsLat != null) 'gps_lat': '$gpsLat',
      if (gpsLng != null) 'gps_lng': '$gpsLng',
      if (capturedAt != null) 'captured_at': capturedAt.toIso8601String(),
    };

    // Plan §8.1 — documents (PDF) ride the existing photos[] multipart field:
    // the backend's submitData validation now accepts pdf alongside the
    // original image formats, so no API contract change is needed.
    final files = <String, List<String>>{
      if (photoPaths.isNotEmpty || documentPaths.isNotEmpty)
        'photos[]': [...photoPaths, ...documentPaths],
      if (signaturePath != null) 'signature': [signaturePath],
    };

    final res = await _client.postMultipart(
      '/v1/projects/$projectId/field/forms/$formId/submit',
      fields: fields,
      files: files,
    ) as Map<String, dynamic>;

    return res;
  }

  /// Project-wide submissions (every form), for the manager-side review
  /// screen — mirrors FieldController::listSubmissions() /
  /// Frontend/app/pages/field.vue + field/review.vue. [status] narrows to
  /// e.g. 'pending' or 'flagged_fraud'; omitted returns every status.
  Future<List<Map<String, dynamic>>> listSubmissions(int projectId, {String? status}) async {
    final path = status != null
        ? '/v1/projects/$projectId/field/submissions?status=$status'
        : '/v1/projects/$projectId/field/submissions';
    final res = await _client.get(path) as Map<String, dynamic>;
    final data = res['data'];
    final list = (data is Map ? data['data'] : data) as List? ?? [];
    return list.cast<Map<String, dynamic>>();
  }

  /// Full detail (answers, photo_urls, gps, signature) for one submission —
  /// a manager must see this before validating/rejecting, never act blind
  /// from the list. Mirrors FieldController::showSubmission().
  Future<Map<String, dynamic>> getSubmission(int projectId, int submissionId) async {
    final res = await _client.get('/v1/projects/$projectId/field/submissions/$submissionId') as Map<String, dynamic>;
    return res['data'] as Map<String, dynamic>;
  }

  Future<void> validateSubmission(int projectId, int submissionId) async {
    await _client.post('/v1/projects/$projectId/field/submissions/$submissionId/validate');
  }

  Future<void> rejectSubmission(int projectId, int submissionId, String reason) async {
    await _client.post(
      '/v1/projects/$projectId/field/submissions/$submissionId/reject',
      body: {'reason': reason},
    );
  }
}
