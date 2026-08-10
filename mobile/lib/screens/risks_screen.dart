import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';

class RisksScreen extends StatefulWidget {
  const RisksScreen({super.key});

  @override
  State<RisksScreen> createState() => _RisksScreenState();
}

class _RisksScreenState extends State<RisksScreen> {
  List<Map<String, dynamic>> _risks = [];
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
          final r = await ApiClient.instance.get('/v1/projects/${p['id']}/risks') as Map<String, dynamic>;
          final risks = ((r['data'] as List?) ?? []).cast<Map<String, dynamic>>();
          return risks.map((risk) => {...risk, 'project_name': p['name']}).toList();
        } catch (_) {
          return <Map<String, dynamic>>[];
        }
      }));

      final merged = perProject.expand((r) => r).toList()
        ..sort((a, b) => ((b['score'] as num?) ?? 0).compareTo((a['score'] as num?) ?? 0));

      if (!mounted) return;
      setState(() => _risks = merged);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les risques.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  (String, Color) _levelInfo(num score) {
    if (score >= 20) return ('Critique', AppColors.error);
    if (score >= 15) return ('Élevé', AppColors.error);
    if (score >= 8) return ('Moyen', AppColors.tertiary);
    return ('Faible', AppColors.secondary);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Risques', style: TextStyle(fontWeight: FontWeight.bold)),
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
                  else if (_risks.isEmpty)
                    const EmptyState(icon: Icons.shield_outlined, message: 'Aucun risque identifié.')
                  else
                    for (final risk in _risks) _buildRiskCard(risk),
                ],
              ),
      ),
    );
  }

  Widget _buildRiskCard(Map<String, dynamic> risk) {
    final score = (risk['score'] as num?) ?? 0;
    final (levelLabel, color) = _levelInfo(score);

    return AppCard(
      margin: const EdgeInsets.only(bottom: 16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              IconChip(icon: Icons.shield_outlined, color: color, size: 36, iconSize: 17),
              const SizedBox(width: 12),
              Expanded(child: Text(risk['project_name'] as String? ?? '', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16))),
              const SizedBox(width: 8),
              StatusPill(label: levelLabel, color: color),
            ],
          ),
          const SizedBox(height: 10),
          Text(risk['description'] as String? ?? '', style: const TextStyle(color: AppColors.textSecondary, fontSize: 14)),
        ],
      ),
    );
  }
}
