import 'dart:async';
import 'dart:convert';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:web_socket_channel/web_socket_channel.dart';

import 'api_client.dart';

/// Real-time notifications over Laravel Reverb (Pusher-protocol WebSocket),
/// mirroring Frontend/app/composables/useEcho.ts + useNotifications.ts.
///
/// Speaks the Pusher wire protocol directly over a plain WebSocket rather
/// than using the official pusher_channels_flutter package: every published
/// version of that package (checked up to 2.6.0) only exposes Pusher Cloud's
/// `cluster` config at the Dart API level, with no way to point it at a
/// self-hosted server's host/port — so it can never reach Reverb on a native
/// platform. The protocol itself (connect, subscribe with a signed auth
/// token, ping/pong keepalive) is simple enough to implement directly.
///
/// Priority use case: a field_agent must be told the moment their submission
/// is rejected by the SE-manager, even if the app is backgrounded (not
/// killed — a WebSocket, like the Nuxt/Echo side, only stays open while the
/// process is alive; that's a fundamentally different guarantee from FCM/
/// APNs push, which this app does not have and isn't in scope here).
///
/// Handles reconnection after a network drop (both a connectivity_plus
/// listener and the socket's own error/done callbacks trigger a retry with
/// backoff) and fetches whatever was missed through the normal REST endpoint
/// once back online — the socket has no delivery guarantee for the outage.
class RealtimeNotificationService {
  RealtimeNotificationService._();
  static final RealtimeNotificationService instance = RealtimeNotificationService._();

  final _localNotifications = FlutterLocalNotificationsPlugin();
  final _client = ApiClient.instance;

  WebSocketChannel? _channel;
  StreamSubscription? _channelSubscription;
  StreamSubscription<List<ConnectivityResult>>? _connectivitySubscription;
  Timer? _reconnectTimer;
  Timer? _pingTimer;

  int? _userId;
  String? _socketId;
  bool _stopped = true;
  int _reconnectAttempt = 0;

  static const _lastSeenIdKey = 'notifications_last_seen_id';

  /// Lets NotificationsScreen (the in-app history list) react to the exact
  /// same real-time arrivals as the OS tray notification below, instead of
  /// only polling REST on its own — mirrors useNotifications.ts'
  /// onNotificationCreated() on the web. Only fed from the live WebSocket
  /// event, not from fetchMissedNotifications()'s catch-up: a screen that's
  /// open already loads full history via NotificationService.list() on
  /// mount, so replaying missed items here would just duplicate them.
  final _notificationController = StreamController<Map<String, dynamic>>.broadcast();
  Stream<Map<String, dynamic>> get onNotification => _notificationController.stream;

  /// Same connection settings as the web app's useEcho.ts — keep these two
  /// in sync manually (no shared config source between the two apps). The
  /// Android emulator reaches the host machine via 10.0.2.2, matching
  /// ApiConfig.baseUrl's own convention.
  static const _reverbKey = String.fromEnvironment('REVERB_APP_KEY', defaultValue: '');
  static const _reverbHost = String.fromEnvironment('REVERB_HOST', defaultValue: '10.0.2.2');
  static const _reverbPort = int.fromEnvironment('REVERB_PORT', defaultValue: 8080);
  static const _reverbUseTLS = bool.fromEnvironment('REVERB_USE_TLS', defaultValue: false);

  Future<void> start(int userId) async {
    _userId = userId;
    _stopped = false;
    _reconnectAttempt = 0;

    await _initLocalNotifications();
    _connectivitySubscription ??= Connectivity().onConnectivityChanged.listen(_onConnectivityChanged);
    await _connect();
    await fetchMissedNotifications();
  }

  Future<void> stop() async {
    _stopped = true;
    _reconnectTimer?.cancel();
    _pingTimer?.cancel();
    await _connectivitySubscription?.cancel();
    _connectivitySubscription = null;
    await _channelSubscription?.cancel();
    await _channel?.sink.close();
    _channel = null;
    _socketId = null;
    _userId = null;
  }

  Future<void> _initLocalNotifications() async {
    const androidSettings = AndroidInitializationSettings('@mipmap/ic_launcher');
    const iosSettings = DarwinInitializationSettings();
    await _localNotifications.initialize(
      const InitializationSettings(android: androidSettings, iOS: iosSettings),
    );

    // Android 13+ (API 33) requires this runtime prompt before any
    // notification.show() call has any effect — initialize() alone only
    // registers the plugin/channel, it does not grant POST_NOTIFICATIONS.
    // No iOS equivalent needed here: DarwinInitializationSettings already
    // requests alert/badge/sound permission by default during initialize().
    await _localNotifications
        .resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>()
        ?.requestNotificationsPermission();
  }

  Future<void> _connect() async {
    if (_stopped) return;

    final scheme = _reverbUseTLS ? 'wss' : 'ws';
    final uri = Uri.parse(
      '$scheme://$_reverbHost:$_reverbPort/app/$_reverbKey?protocol=7&client=flutter&version=1.0&flash=false',
    );

    try {
      _channel = WebSocketChannel.connect(uri);
      _channelSubscription = _channel!.stream.listen(
        _onMessage,
        onError: (_) => _scheduleReconnect(),
        onDone: () => _scheduleReconnect(),
        cancelOnError: true,
      );
    } catch (_) {
      _scheduleReconnect();
    }
  }

  void _scheduleReconnect() {
    _pingTimer?.cancel();
    if (_stopped || _reconnectTimer != null) return;

    // Capped exponential backoff: 2s, 4s, 8s, ... up to 30s.
    final delaySeconds = (2 << _reconnectAttempt).clamp(2, 30);
    _reconnectAttempt++;
    _reconnectTimer = Timer(Duration(seconds: delaySeconds), () {
      _reconnectTimer = null;
      _connect();
    });
  }

  void _onMessage(dynamic raw) {
    final message = jsonDecode(raw as String) as Map<String, dynamic>;
    final event = message['event'] as String?;

    switch (event) {
      case 'pusher:connection_established':
        _reconnectAttempt = 0;
        final data = jsonDecode(message['data'] as String) as Map<String, dynamic>;
        _socketId = data['socket_id'] as String?;
        final activityTimeout = (data['activity_timeout'] as num?)?.toInt() ?? 120;
        _pingTimer?.cancel();
        _pingTimer = Timer.periodic(Duration(seconds: activityTimeout), (_) => _sendPing());
        _subscribeToUserChannel();
        break;
      case 'pusher:ping':
        _sendPong();
        break;
      case 'pusher:error':
        _scheduleReconnect();
        break;
      case 'notification.created':
        final data = jsonDecode(message['data'] as String) as Map<String, dynamic>;
        _showLocalNotification(data);
        _notificationController.add(data);
        _rememberLastSeenId(data['id'] as int?);
        break;
      default:
        break;
    }
  }

  void _send(String event, dynamic data) {
    _channel?.sink.add(jsonEncode({'event': event, 'data': data}));
  }

  void _sendPing() => _send('pusher:ping', {});
  void _sendPong() => _send('pusher:pong', {});

  /// Private-channel auth for a Bearer-token client — mirrors useEcho.ts'
  /// authEndpoint/auth.headers config: the backend expects channel_name +
  /// socket_id and returns a signed `{auth: "key:signature"}` payload.
  Future<void> _subscribeToUserChannel() async {
    if (_userId == null || _socketId == null) return;
    final channelName = 'private-user.$_userId';

    try {
      final token = await _client.token;
      final response = await http.post(
        Uri.parse('${ApiConfig.baseUrl}/broadcasting/auth'),
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          if (token != null) 'Authorization': 'Bearer $token',
        },
        body: jsonEncode({'socket_id': _socketId, 'channel_name': channelName}),
      );

      if (response.statusCode >= 400) return;

      final auth = (jsonDecode(response.body) as Map<String, dynamic>)['auth'] as String?;
      if (auth == null) return;

      _send('pusher:subscribe', {'channel': channelName, 'auth': auth});
    } catch (_) {
      // Auth request failed (offline, token expired, etc.) — the next
      // reconnect or connectivity change will retry.
    }
  }

  void _showLocalNotification(Map<String, dynamic> data) {
    _localNotifications.show(
      (data['id'] as int?) ?? DateTime.now().millisecondsSinceEpoch.remainder(100000),
      data['title'] as String? ?? 'NEXOVA',
      data['body'] as String? ?? '',
      const NotificationDetails(
        android: AndroidNotificationDetails(
          'nexova_realtime',
          'Notifications NEXOVA',
          channelDescription: 'Alertes en temps réel (soumissions rejetées, seuils, KPI, etc.)',
          importance: Importance.high,
          priority: Priority.high,
        ),
        iOS: DarwinNotificationDetails(),
      ),
    );
  }

  /// Reconnection after a network drop: forces a fresh socket (the previous
  /// one is almost certainly dead) and always runs a missed-notifications
  /// catch-up, since the socket guarantees nothing for the outage window.
  void _onConnectivityChanged(List<ConnectivityResult> results) {
    final isOnline = results.any((r) => r != ConnectivityResult.none);
    if (!isOnline || _userId == null || _stopped) return;

    _reconnectTimer?.cancel();
    _reconnectTimer = null;
    _reconnectAttempt = 0;
    _connect();
    fetchMissedNotifications();
  }

  /// Catch-up via the normal REST endpoint — used both after a reconnect and
  /// once at startup, so nothing raised while the app was closed is missed
  /// either. Only notifies for ids newer than the last one already shown.
  Future<void> fetchMissedNotifications() async {
    try {
      final res = await _client.get('/v1/notifications?unread_only=true&per_page=20');
      final items = (res['data'] as List?) ?? [];
      final lastSeenId = await _lastSeenId();

      for (final item in items.reversed) {
        final map = item as Map<String, dynamic>;
        final id = map['id'] as int?;
        if (id != null && (lastSeenId == null || id > lastSeenId)) {
          _showLocalNotification(map);
          await _rememberLastSeenId(id);
        }
      }
    } catch (_) {
      // Still offline, or the request failed — next connectivity change or
      // app start will retry; nothing else to do here.
    }
  }

  Future<int?> _lastSeenId() async {
    final prefs = await SharedPreferences.getInstance();
    return prefs.getInt(_lastSeenIdKey);
  }

  Future<void> _rememberLastSeenId(int? id) async {
    if (id == null) return;
    final prefs = await SharedPreferences.getInstance();
    final current = prefs.getInt(_lastSeenIdKey);
    if (current == null || id > current) {
      await prefs.setInt(_lastSeenIdKey, id);
    }
  }
}
