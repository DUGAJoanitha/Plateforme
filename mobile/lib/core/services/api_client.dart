import 'dart:convert';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:http/http.dart' as http;
import 'package:image_picker/image_picker.dart' show XFile;

/// Thrown for any non-2xx API response; [message] is the backend's own
/// validation/error message when available.
class ApiException implements Exception {
  final int statusCode;
  final String message;
  ApiException(this.statusCode, this.message);

  @override
  String toString() => message;
}

class ApiConfig {
  /// 10.0.2.2 is how the Android emulator reaches the host machine's
  /// localhost — not reachable from a real browser, so web uses plain
  /// localhost instead. If you're running on a physical device, replace
  /// this with your machine's LAN IP (e.g. http://192.168.1.23:8000/api).
  static String get baseUrl => kIsWeb ? 'http://localhost:8000/api' : 'http://10.0.2.2:8000/api';
}

/// Low-level HTTP client: attaches the Sanctum bearer token from secure
/// storage, decodes JSON, and normalizes errors. Mirrors
/// Frontend/app/composables/useApi.ts.
class ApiClient {
  ApiClient._();
  static final ApiClient instance = ApiClient._();

  final _storage = const FlutterSecureStorage();
  final _http = http.Client();

  static const _tokenKey = 'auth_token';
  static const _tempTokenKey = 'auth_temp_token';

  Future<String?> get token => _storage.read(key: _tokenKey);
  Future<String?> get tempToken => _storage.read(key: _tempTokenKey);

  Future<void> saveToken(String value) => _storage.write(key: _tokenKey, value: value);
  Future<void> saveTempToken(String value) => _storage.write(key: _tempTokenKey, value: value);
  Future<void> clearTempToken() => _storage.delete(key: _tempTokenKey);

  Future<void> clearSession() async {
    await _storage.delete(key: _tokenKey);
    await _storage.delete(key: _tempTokenKey);
  }

  Future<dynamic> get(String path) => _request('GET', path);

  Future<dynamic> post(String path, {Map<String, dynamic>? body, bool useTempToken = false}) =>
      _request('POST', path, body: body, useTempToken: useTempToken);

  Future<dynamic> put(String path, {Map<String, dynamic>? body}) => _request('PUT', path, body: body);

  Future<dynamic> delete(String path) => _request('DELETE', path);

  /// Multipart POST — used by field submissions, which mix plain fields
  /// (data_json, gps_lat/lng) with photo files under a `photos[]` array.
  Future<dynamic> postMultipart(
    String path, {
    required Map<String, String> fields,
    Map<String, List<String>> files = const {},
  }) async {
    final authToken = await token;
    final uri = Uri.parse('${ApiConfig.baseUrl}$path');
    final request = http.MultipartRequest('POST', uri)
      ..headers['Accept'] = 'application/json'
      ..fields.addAll(fields);

    if (authToken != null) {
      request.headers['Authorization'] = 'Bearer $authToken';
    }

    for (final entry in files.entries) {
      for (final filePath in entry.value) {
        // http.MultipartFile.fromPath is backed by dart:io and throws on
        // web. XFile.readAsBytes() works everywhere (on web it fetches the
        // blob: URL image_picker/signature-export handed us), so route
        // through bytes there instead — fromPath stays the mobile path
        // since it streams instead of buffering the whole file in memory.
        if (kIsWeb) {
          final bytes = await XFile(filePath).readAsBytes();
          request.files.add(http.MultipartFile.fromBytes(entry.key, bytes, filename: filePath.split('/').last));
        } else {
          request.files.add(await http.MultipartFile.fromPath(entry.key, filePath));
        }
      }
    }

    final streamed = await request.send();
    final response = await http.Response.fromStream(streamed);
    final decoded = response.body.isNotEmpty ? jsonDecode(response.body) : null;

    if (response.statusCode == 401) {
      await clearSession();
    }

    if (response.statusCode >= 400) {
      final message = (decoded is Map && decoded['message'] is String)
          ? decoded['message'] as String
          : 'Une erreur est survenue (${response.statusCode}).';
      throw ApiException(response.statusCode, message);
    }

    return decoded;
  }

  Future<dynamic> _request(
    String method,
    String path, {
    Map<String, dynamic>? body,
    bool useTempToken = false,
  }) async {
    final authToken = useTempToken ? await tempToken : await token;
    final headers = {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      if (authToken != null) 'Authorization': 'Bearer $authToken',
    };
    final uri = Uri.parse('${ApiConfig.baseUrl}$path');
    final encodedBody = body != null ? jsonEncode(body) : null;

    late http.Response response;
    switch (method) {
      case 'GET':
        response = await _http.get(uri, headers: headers);
        break;
      case 'PUT':
        response = await _http.put(uri, headers: headers, body: encodedBody);
        break;
      case 'DELETE':
        response = await _http.delete(uri, headers: headers);
        break;
      default:
        response = await _http.post(uri, headers: headers, body: encodedBody);
    }

    final decoded = response.body.isNotEmpty ? jsonDecode(response.body) : null;

    // A 401 on a non-auth request means the stored token is dead; drop it
    // so the next screen redirects to login instead of retrying forever.
    if (response.statusCode == 401 && !useTempToken) {
      await clearSession();
    }

    if (response.statusCode >= 400) {
      final message = (decoded is Map && decoded['message'] is String)
          ? decoded['message'] as String
          : 'Une erreur est survenue (${response.statusCode}).';
      throw ApiException(response.statusCode, message);
    }

    return decoded;
  }
}
