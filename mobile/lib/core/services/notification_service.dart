import 'api_client.dart';

/// REST client for the Inbox module — mirrors Frontend/app/composables/
/// useNotifications.ts. Real-time delivery itself is
/// RealtimeNotificationService's job (WebSocket + OS tray notifications);
/// this is the plain list/read-state side, used by NotificationsScreen and
/// by the dashboard's unread badge.
class NotificationService {
  NotificationService._();
  static final NotificationService instance = NotificationService._();

  final _client = ApiClient.instance;

  Future<List<Map<String, dynamic>>> list({String? type, int perPage = 30}) async {
    final query = <String>['per_page=$perPage'];
    if (type != null) query.add('type=$type');

    final res = await _client.get('/v1/notifications?${query.join('&')}') as Map<String, dynamic>;
    return ((res['data'] as List?) ?? []).cast<Map<String, dynamic>>();
  }

  Future<int> unreadCount() async {
    final res = await _client.get('/v1/notifications/unread-count') as Map<String, dynamic>;
    return (res['unread_count'] as num?)?.toInt() ?? 0;
  }

  Future<void> markRead(int id) => _client.post('/v1/notifications/$id/read');

  Future<void> markAllRead() => _client.post('/v1/notifications/read-all');
}
