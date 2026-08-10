import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';

class ReportsScreen extends StatefulWidget {
  const ReportsScreen({super.key});

  @override
  State<ReportsScreen> createState() => _ReportsScreenState();
}

class _ReportsScreenState extends State<ReportsScreen> {
  List<Map<String, dynamic>> _reports = [];
  bool _loading = true;
  String? _error;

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
          final r = await ApiClient.instance.get('/v1/projects/${p['id']}/reports') as Map<String, dynamic>;
          final reports = ((r['data'] as List?) ?? []).cast<Map<String, dynamic>>();
          return reports.map((report) => {...report, 'project_name': p['name']}).toList();
        } catch (_) {
          return <Map<String, dynamic>>[];
        }
      }));

      final merged = perProject.expand((r) => r).toList()
        ..sort((a, b) => '${b['created_at']}'.compareTo('${a['created_at']}'));

      if (!mounted) return;
      setState(() => _reports = merged);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les rapports.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  String _dateLabel(String? isoDate) {
    if (isoDate == null) return '';
    final date = DateTime.tryParse(isoDate);
    if (date == null) return '';
    return '${date.day}/${date.month}/${date.year}';
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Rapports', style: TextStyle(fontWeight: FontWeight.bold)),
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
                  else if (_reports.isEmpty)
                    const EmptyState(icon: Icons.description_outlined, message: 'Aucun rapport généré.')
                  else
                    for (final report in _reports) _buildReportCard(context, report),
                ],
              ),
      ),
    );
  }

  Widget _buildReportCard(BuildContext context, Map<String, dynamic> report) {
    return AppCard(
      margin: const EdgeInsets.only(bottom: 16),
      child: Row(
        children: [
          const IconChip(icon: Icons.picture_as_pdf, size: 44, iconSize: 21),
          const SizedBox(width: 16),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(report['title'] as String? ?? '', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16)),
                const SizedBox(height: 4),
                Text(
                  '${_dateLabel(report['created_at'] as String?)} • ${report['project_name'] ?? ''}',
                  style: const TextStyle(color: AppColors.textSecondary, fontSize: 12),
                ),
              ],
            ),
          ),
          IconButton(
            icon: const Icon(Icons.download, color: AppColors.textSecondary),
            onPressed: () {
              ScaffoldMessenger.of(context).showSnackBar(
                const SnackBar(content: Text('Téléchargement de rapports disponible depuis la version web pour le moment.')),
              );
            },
          ),
        ],
      ),
    );
  }
}
