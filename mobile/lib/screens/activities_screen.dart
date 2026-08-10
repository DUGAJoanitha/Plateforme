import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';

class ActivitiesScreen extends StatefulWidget {
  const ActivitiesScreen({super.key});

  @override
  State<ActivitiesScreen> createState() => _ActivitiesScreenState();
}

class _ActivitiesScreenState extends State<ActivitiesScreen> {
  List<Map<String, dynamic>> _activities = [];
  bool _loading = true;
  String? _error;

  static const _statusLabels = {
    'pending': 'À faire',
    'in_progress': 'En cours',
    'blocked': 'Bloquée',
    'completed': 'Terminée',
    'cancelled': 'Annulée',
  };

  static const _statusColors = {
    'pending': AppColors.tertiary,
    'in_progress': AppColors.secondary,
    'blocked': AppColors.error,
    'completed': AppColors.brandTeal,
    'cancelled': AppColors.tertiary,
  };

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });

    try {
      final res = await ApiClient.instance.get('/v1/projects') as Map<String, dynamic>;
      final projects = ((res['data'] as List?) ?? []).cast<Map<String, dynamic>>();

      final perProject = await Future.wait(projects.map((p) async {
        try {
          final r = await ApiClient.instance.get('/v1/projects/${p['id']}/activities') as Map<String, dynamic>;
          final activities = ((r['data'] as List?) ?? []).cast<Map<String, dynamic>>();
          return activities.map((a) => {...a, 'project_name': p['name']}).toList();
        } catch (_) {
          return <Map<String, dynamic>>[];
        }
      }));

      final merged = perProject.expand((a) => a).toList()
        ..sort((a, b) => '${a['start_date']}'.compareTo('${b['start_date']}'));

      if (!mounted) return;
      setState(() => _activities = merged);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les activités.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  String _timeLabel(String? isoDate) {
    final date = isoDate != null ? DateTime.tryParse(isoDate) : null;
    if (date == null) return '--/--';
    return '${date.day.toString().padLeft(2, '0')}/${date.month.toString().padLeft(2, '0')}';
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Activités', style: TextStyle(fontWeight: FontWeight.bold)),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        color: AppColors.brandTeal,
        child: _loading
            ? const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
            : ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  if (_error != null)
                    ErrorBanner(_error!)
                  else if (_activities.isEmpty)
                    const EmptyState(icon: Icons.timeline_outlined, message: 'Aucune activité.')
                  else
                    for (var i = 0; i < _activities.length; i++) _buildActivityItem(_activities[i], isLast: i == _activities.length - 1),
                ],
              ),
      ),
    );
  }

  Widget _buildActivityItem(Map<String, dynamic> activity, {required bool isLast}) {
    final status = activity['status'] as String?;
    final color = _statusColors[status] ?? AppColors.tertiary;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SizedBox(
          width: 50,
          child: Text(_timeLabel(activity['start_date'] as String?), style: const TextStyle(color: AppColors.textSecondary, fontWeight: FontWeight.bold, fontFeatures: [FontFeature.tabularFigures()])),
        ),
        Column(
          children: [
            Container(width: 12, height: 12, decoration: BoxDecoration(color: color, shape: BoxShape.circle)),
            if (!isLast) Container(width: 2, height: 50, color: AppColors.outline),
          ],
        ),
        const SizedBox(width: 16),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(activity['name'] as String? ?? '', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16)),
              const SizedBox(height: 4),
              Row(
                children: [
                  Flexible(
                    child: Text(
                      '${activity['project_name'] ?? ''}',
                      style: const TextStyle(color: AppColors.textSecondary, fontSize: 13),
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  const SizedBox(width: 8),
                  StatusPill(label: _statusLabels[status] ?? status ?? '', color: color),
                ],
              ),
              const SizedBox(height: 24),
            ],
          ),
        ),
      ],
    );
  }
}
