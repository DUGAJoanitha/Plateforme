import 'api_client.dart';

/// Outcome of a login attempt: either a full session, or a signal that a
/// 2FA code (already emailed) still needs to be verified.
class AuthResult {
  final bool requires2fa;
  final Map<String, dynamic>? user;
  AuthResult({required this.requires2fa, this.user});
}

/// Auth flows: login (with 2FA challenge support), OTP verification, logout
/// and the current user's profile. Mirrors Frontend/app/composables/useAuth.ts.
class AuthService {
  AuthService._();
  static final AuthService instance = AuthService._();

  final _client = ApiClient.instance;

  Future<bool> get isLoggedIn async => (await _client.token) != null;

  Future<AuthResult> login(String email, String password) async {
    final res = await _client.post('/v1/auth/login', body: {
      'email': email,
      'password': password,
    });

    if (res['requires_2fa'] == true) {
      await _client.saveTempToken(res['temp_token'] as String);
      return AuthResult(requires2fa: true);
    }

    await _client.saveToken(res['access_token'] as String);
    return AuthResult(requires2fa: false, user: res['user'] as Map<String, dynamic>?);
  }

  Future<Map<String, dynamic>> verifyOtp(String code) async {
    final res = await _client.post('/v1/auth/2fa/verify', body: {'code': code}, useTempToken: true);
    await _client.saveToken(res['access_token'] as String);
    await _client.clearTempToken();
    return res['user'] as Map<String, dynamic>;
  }

  Future<void> resendOtp() => _client.post('/v1/auth/2fa/resend', useTempToken: true);

  Future<Map<String, dynamic>> me() async {
    final res = await _client.get('/v1/auth/me');
    return res['data'] as Map<String, dynamic>;
  }

  Future<void> logout() async {
    try {
      await _client.post('/v1/auth/logout');
    } catch (_) {
      // Even if the network call fails, still clear the local session below.
    }
    await _client.clearSession();
  }
}
