import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';

/// There is no dedicated /v1/programmes endpoint on the backend — a programme
/// is just a grouping attribute on Project. This screen derives programme
/// cards from the real project list rather than inventing a new endpoint.
class ProgrammesScreen extends StatefulWidget {
  const ProgrammesScreen({super.key});

  @override
  State<ProgrammesScreen> createState() => _ProgrammesScreenState();
}

class _ProgrammesScreenState extends State<ProgrammesScreen> {
  List<Map<String, dynamic>> _programmes = [];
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

      final groups = <String, List<Map<String, dynamic>>>{};
      for (final p in projects) {
        final programme = p['programme'] as Map<String, dynamic>?;
        final key = programme?['name'] as String? ?? 'Projets sans programme';
        groups.putIfAbsent(key, () => []).add(p);
      }

      final result = groups.entries.map((e) {
        final active = e.value.where((p) => p['status'] == 'active').length;
        final completed = e.value.where((p) => p['status'] == 'completed').length;
        return {
          'name': e.key,
          'total': e.value.length,
          'active': active,
          'progress': e.value.isEmpty ? 0.0 : completed / e.value.length,
        };
      }).toList();

      if (!mounted) return;
      setState(() => _programmes = result);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les programmes.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Programmes', style: TextStyle(fontWeight: FontWeight.bold)),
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
                  else if (_programmes.isEmpty)
                    const EmptyState(icon: Icons.dashboard_customize_outlined, message: 'Aucun programme.')
                  else
                    for (final p in _programmes) _buildProgrammeCard(p),
                ],
              ),
      ),
    );
  }

  Widget _buildProgrammeCard(Map<String, dynamic> p) {
    final progress = p['progress'] as double;
    return AppCard(
      margin: const EdgeInsets.only(bottom: 16),
      padding: const EdgeInsets.all(16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const IconChip(icon: Icons.dashboard_customize_outlined, color: AppColors.secondary, size: 36, iconSize: 17),
              const SizedBox(width: 12),
              Expanded(child: Text(p['name'] as String, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16))),
            ],
          ),
          const SizedBox(height: 10),
          Text('${p['active']} projet(s) actif(s) sur ${p['total']}', style: const TextStyle(color: AppColors.textSecondary, fontSize: 14)),
          const SizedBox(height: 16),
          ClipRRect(
            borderRadius: BorderRadius.circular(4),
            child: LinearProgressIndicator(
              value: progress,
              backgroundColor: AppColors.background,
              color: AppColors.brandTeal,
              minHeight: 8,
            ),
          ),
          const SizedBox(height: 8),
          Align(
            alignment: Alignment.centerRight,
            child: Text('${(progress * 100).toInt()}%', style: const TextStyle(fontWeight: FontWeight.bold, color: AppColors.textSecondary, fontFeatures: [FontFeature.tabularFigures()])),
          ),
        ],
      ),
    );
  }
}
