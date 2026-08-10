import 'package:flutter/material.dart';

import '../core/services/api_client.dart';
import '../core/services/field_service.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';
import '../core/widgets/submission_detail_sheet.dart';

/// Manager-side review of field submissions — coordinator/se_manager/
/// super_admin only (mirrors FieldSubmissionPolicy::viewFlagged). A
/// submission is never validated/rejected blind: opening it always shows
/// the answers, photos, GPS and signature first, mirroring
/// Frontend/app/pages/field.vue's detail modal and field/review.vue.
class FieldReviewScreen extends StatefulWidget {
  const FieldReviewScreen({super.key});

  @override
  State<FieldReviewScreen> createState() => _FieldReviewScreenState();
}

enum _StatusFilter { pending, flagged, all }

class _FieldReviewScreenState extends State<FieldReviewScreen> {
  List<Map<String, dynamic>> _projects = [];
  int? _selectedProjectId;
  List<Map<String, dynamic>> _submissions = [];
  _StatusFilter _filter = _StatusFilter.pending;

  bool _loadingProjects = true;
  bool _loadingSubmissions = false;
  String? _error;

  static const _statusMeta = {
    'pending': ('En attente', AppColors.textSecondary),
    'synced': ('Synchronisée', AppColors.brandTeal),
    'validated': ('Validée', Color(0xFF2E7D32)),
    'rejected': ('Rejetée', AppColors.error),
    'flagged_fraud': ('Suspicion de fraude', AppColors.error),
  };

  @override
  void initState() {
    super.initState();
    _loadProjects();
  }

  String? get _filterStatus => switch (_filter) {
        _StatusFilter.pending => 'pending',
        _StatusFilter.flagged => 'flagged_fraud',
        _StatusFilter.all => null,
      };

  Future<void> _loadProjects() async {
    setState(() {
      _loadingProjects = true;
      _error = null;
    });
    try {
      final res = await ApiClient.instance.get('/v1/projects') as Map<String, dynamic>;
      final projects = ((res['data'] as List?) ?? []).cast<Map<String, dynamic>>();
      if (!mounted) return;
      setState(() {
        _projects = projects;
        _selectedProjectId = projects.isNotEmpty ? projects.first['id'] as int : null;
      });
      if (_selectedProjectId != null) await _loadSubmissions();
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les projets.');
    } finally {
      if (mounted) setState(() => _loadingProjects = false);
    }
  }

  Future<void> _loadSubmissions() async {
    if (_selectedProjectId == null) return;
    setState(() {
      _loadingSubmissions = true;
      _error = null;
    });
    try {
      final submissions = await FieldService.instance.listSubmissions(_selectedProjectId!, status: _filterStatus);
      if (!mounted) return;
      setState(() => _submissions = submissions);
    } catch (_) {
      if (mounted) setState(() => _submissions = []);
    } finally {
      if (mounted) setState(() => _loadingSubmissions = false);
    }
  }

  Future<void> _openDetail(Map<String, dynamic> sub) async {
    final changed = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.transparent,
      builder: (_) => SubmissionDetailSheet(projectId: _selectedProjectId!, submissionId: sub['id'] as int),
    );
    if (changed == true) await _loadSubmissions();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Validation terrain', style: TextStyle(fontWeight: FontWeight.bold)),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
      ),
      body: RefreshIndicator(
        onRefresh: _loadSubmissions,
        color: AppColors.brandTeal,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            const Text('Projet', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
            const SizedBox(height: 8),
            if (_loadingProjects)
              const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
            else if (_error != null)
              ErrorBanner(_error!)
            else if (_projects.isEmpty)
              const Text('Aucun projet disponible.', style: TextStyle(color: AppColors.textSecondary))
            else
              DropdownButtonFormField<int>(
                initialValue: _selectedProjectId,
                decoration: InputDecoration(
                  border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
                  filled: true,
                  fillColor: AppColors.surface,
                ),
                items: _projects.map((p) => DropdownMenuItem(value: p['id'] as int, child: Text(p['name'] as String))).toList(),
                onChanged: (id) {
                  if (id == null) return;
                  setState(() => _selectedProjectId = id);
                  _loadSubmissions();
                },
              ),
            const SizedBox(height: 16),
            Row(
              children: [
                ChoiceChip(
                  label: const Text('En attente'),
                  selected: _filter == _StatusFilter.pending,
                  onSelected: (_) {
                    setState(() => _filter = _StatusFilter.pending);
                    _loadSubmissions();
                  },
                ),
                const SizedBox(width: 8),
                ChoiceChip(
                  label: const Text('Signalées'),
                  selected: _filter == _StatusFilter.flagged,
                  onSelected: (_) {
                    setState(() => _filter = _StatusFilter.flagged);
                    _loadSubmissions();
                  },
                ),
                const SizedBox(width: 8),
                ChoiceChip(
                  label: const Text('Toutes'),
                  selected: _filter == _StatusFilter.all,
                  onSelected: (_) {
                    setState(() => _filter = _StatusFilter.all);
                    _loadSubmissions();
                  },
                ),
              ],
            ),
            const SizedBox(height: 16),
            if (_loadingSubmissions)
              const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
            else if (_submissions.isEmpty)
              const EmptyState(icon: Icons.fact_check_outlined, message: 'Aucune soumission à afficher.')
            else
              for (final sub in _submissions) _buildSubmissionTile(sub),
          ],
        ),
      ),
    );
  }

  Widget _buildSubmissionTile(Map<String, dynamic> sub) {
    final status = sub['status'] as String? ?? 'pending';
    final meta = _statusMeta[status] ?? (status, AppColors.textSecondary);
    final photoCount = (sub['photos_json'] is List) ? (sub['photos_json'] as List).length : null;

    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: AppColors.outline, width: 0.5),
      ),
      child: ListTile(
        contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
        leading: Container(
          padding: const EdgeInsets.all(10),
          decoration: BoxDecoration(color: meta.$2.withAlpha(26), borderRadius: BorderRadius.circular(12)),
          child: Icon(Icons.assignment_turned_in_outlined, color: meta.$2),
        ),
        title: Text(sub['agent']?['name'] as String? ?? 'Agent inconnu', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
        subtitle: Text(
          [
            sub['activity']?['name'] as String? ?? 'Aucune activité liée',
            if (photoCount != null) '$photoCount photo(s)',
          ].join(' · '),
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
        ),
        trailing: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
              decoration: BoxDecoration(color: meta.$2.withAlpha(26), borderRadius: BorderRadius.circular(20)),
              child: Text(meta.$1, style: TextStyle(color: meta.$2, fontSize: 10, fontWeight: FontWeight.w700)),
            ),
          ],
        ),
        onTap: () => _openDetail(sub),
      ),
    );
  }
}
