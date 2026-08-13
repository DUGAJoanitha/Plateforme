import 'dart:async';

import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/services/notification_service.dart';
import '../core/services/realtime_notification_service.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';

/// Notification history (Partie 3 of the Inbox consolidation) — the mobile
/// app previously only ever showed ephemeral OS tray notifications
/// (RealtimeNotificationService), with no way to go back and see what was
/// missed. Mirrors Frontend/app/pages/inbox.vue, simplified: a single
/// all/unread filter rather than the web's 6 type tabs.
class NotificationsScreen extends StatefulWidget {
  const NotificationsScreen({super.key});

  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> {
  List<Map<String, dynamic>> _notifications = [];
  bool _loading = true;
  bool _loadingMore = false;
  String? _error;
  bool _unreadOnly = false;
  int _page = 1;
  int _lastPage = 1;
  StreamSubscription? _realtimeSubscription;

  static const _typeIcons = {
    'assigned': Icons.assignment_outlined,
    'mentioned': Icons.alternate_email,
    'shared': Icons.groups_outlined,
    'overdue': Icons.warning_amber_outlined,
    'reminder': Icons.access_time,
    'budget_alert': Icons.account_balance_wallet_outlined,
    'kpi_milestone': Icons.bar_chart,
    'risk_alert': Icons.shield_outlined,
    'activity_update': Icons.sync_alt,
    'system_message': Icons.info_outline,
    'overdue_manual': Icons.warning_amber_outlined,
  };

  @override
  void initState() {
    super.initState();
    _load();

    // Real-time sync: a notification arrives while this screen is open and
    // is prepended live, deduplicated by id — the same safeguard inbox.vue
    // doesn't need (its stream only ever carries genuinely new arrivals) but
    // cheap insurance here since fetchMissedNotifications() and the live
    // socket both funnel through RealtimeNotificationService.
    _realtimeSubscription = RealtimeNotificationService.instance.onNotification.listen((data) {
      if (_notifications.any((n) => n['id'] == data['id'])) return;
      if (mounted) {
        setState(() => _notifications = [
              {...data, 'read_at': null},
              ..._notifications,
            ]);
      }
    });
  }

  @override
  void dispose() {
    _realtimeSubscription?.cancel();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });

    try {
      final result = await NotificationService.instance.listWithMeta(perPage: 50);
      if (!mounted) return;
      setState(() {
        _notifications = result.items;
        _page = result.currentPage;
        _lastPage = result.lastPage;
      });
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les notifications.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _loadMore() async {
    setState(() => _loadingMore = true);
    try {
      final result = await NotificationService.instance.listWithMeta(perPage: 50, page: _page + 1);
      if (!mounted) return;
      setState(() {
        _notifications = [..._notifications, ...result.items];
        _page = result.currentPage;
        _lastPage = result.lastPage;
      });
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } catch (_) {
      // Keep the current list intact on failure.
    } finally {
      if (mounted) setState(() => _loadingMore = false);
    }
  }

  List<Map<String, dynamic>> get _displayed =>
      _unreadOnly ? _notifications.where((n) => n['read_at'] == null).toList() : _notifications;

  Future<void> _openNotification(Map<String, dynamic> n) async {
    if (n['read_at'] == null) {
      final id = n['id'] as int?;
      if (id != null) {
        try {
          await NotificationService.instance.markRead(id);
          if (mounted) setState(() => n['read_at'] = DateTime.now().toIso8601String());
        } catch (_) {
          // Left unread — the user can retry by tapping again.
        }
      }
    }
  }

  Future<void> _markAllRead() async {
    try {
      await NotificationService.instance.markAllRead();
      final now = DateTime.now().toIso8601String();
      if (mounted) {
        setState(() {
          _notifications = _notifications.map((n) => {...n, 'read_at': n['read_at'] ?? now}).toList();
        });
      }
    } catch (_) {
      // Left as-is — the user can retry.
    }
  }

  String _timeLabel(String? iso) {
    final date = iso != null ? DateTime.tryParse(iso) : null;
    if (date == null) return '';
    return '${date.day.toString().padLeft(2, '0')}/${date.month.toString().padLeft(2, '0')} '
        '${date.hour.toString().padLeft(2, '0')}:${date.minute.toString().padLeft(2, '0')}';
  }

  @override
  Widget build(BuildContext context) {
    final hasUnread = _notifications.any((n) => n['read_at'] == null);
    final items = _displayed;

    return Scaffold(
      appBar: AppBar(
        title: const Text('Notifications', style: TextStyle(fontWeight: FontWeight.bold)),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
        actions: [
          if (hasUnread)
            TextButton(
              onPressed: _markAllRead,
              child: const Text('Tout marquer lu', style: TextStyle(color: AppColors.brandTeal, fontSize: 12, fontWeight: FontWeight.w600)),
            ),
        ],
      ),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
            child: Row(
              children: [
                ChoiceChip(
                  label: const Text('Toutes'),
                  selected: !_unreadOnly,
                  onSelected: (_) => setState(() => _unreadOnly = false),
                ),
                const SizedBox(width: 8),
                ChoiceChip(
                  label: const Text('Non lues'),
                  selected: _unreadOnly,
                  onSelected: (_) => setState(() => _unreadOnly = true),
                ),
              ],
            ),
          ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _load,
              color: AppColors.brandTeal,
              child: _loading
                  ? const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
                  : ListView(
                      padding: const EdgeInsets.all(16),
                      children: [
                        if (_error != null)
                          ErrorBanner(_error!)
                        else if (items.isEmpty)
                          EmptyState(
                            icon: Icons.notifications_none,
                            message: _unreadOnly ? 'Aucune notification non lue.' : 'Aucune notification.',
                          )
                        else
                          for (final n in items) _buildItem(n),
                        if (_page < _lastPage) _buildLoadMore(),
                      ],
                    ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildLoadMore() {
    return Padding(
      padding: const EdgeInsets.only(top: 4, bottom: 8),
      child: Center(
        child: OutlinedButton(
          onPressed: _loadingMore ? null : _loadMore,
          style: OutlinedButton.styleFrom(
            foregroundColor: AppColors.brandTeal,
            side: const BorderSide(color: AppColors.outline),
            padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 10),
          ),
          child: Text(
            _loadingMore ? 'Chargement...' : 'Voir plus',
            style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
          ),
        ),
      ),
    );
  }

  Widget _buildItem(Map<String, dynamic> n) {
    final isUnread = n['read_at'] == null;
    final icon = _typeIcons[n['type'] as String?] ?? Icons.notifications_outlined;

    return InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: () => _openNotification(n),
      child: Container(
        margin: const EdgeInsets.only(bottom: 10),
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
        decoration: BoxDecoration(
          color: isUnread ? AppColors.brandTeal.withValues(alpha: 0.05) : AppColors.surface,
          borderRadius: BorderRadius.circular(14),
          border: isUnread
              ? const Border(
                  top: BorderSide(color: AppColors.outline),
                  right: BorderSide(color: AppColors.outline),
                  bottom: BorderSide(color: AppColors.outline),
                  left: BorderSide(color: AppColors.brandTeal, width: 3),
                )
              : Border.all(color: AppColors.outline),
          boxShadow: AppColors.cardShadow(opacity: 0.04),
        ),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Container(
              width: 34,
              height: 34,
              margin: const EdgeInsets.only(top: 2),
              decoration: BoxDecoration(color: AppColors.brandTeal.withValues(alpha: 0.1), shape: BoxShape.circle),
              child: Icon(icon, size: 18, color: AppColors.brandTeal),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          n['title'] as String? ?? '',
                          style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13),
                        ),
                      ),
                      if (isUnread)
                        Container(
                          width: 6,
                          height: 6,
                          margin: const EdgeInsets.only(left: 6, top: 4),
                          decoration: const BoxDecoration(color: AppColors.brandTeal, shape: BoxShape.circle),
                        ),
                    ],
                  ),
                  const SizedBox(height: 2),
                  Text(
                    n['body'] as String? ?? '',
                    style: const TextStyle(color: AppColors.textSecondary, fontSize: 12),
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                  ),
                  const SizedBox(height: 4),
                  Text(
                    _timeLabel(n['created_at'] as String?),
                    style: const TextStyle(color: AppColors.textSecondary, fontSize: 10),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}
