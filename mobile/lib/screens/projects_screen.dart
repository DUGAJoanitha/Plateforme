import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/theme/app_theme.dart';
import '../core/theme/project_status.dart';
import '../core/widgets/app_ui.dart';
import '../core/widgets/scale_button.dart';

class ProjectsScreen extends StatefulWidget {
  const ProjectsScreen({super.key});

  @override
  State<ProjectsScreen> createState() => _ProjectsScreenState();
}

class _ProjectsScreenState extends State<ProjectsScreen> {
  String _activeFilter = 'all';
  String _search = '';
  List<Map<String, dynamic>> _projects = [];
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

      // Progress isn't on the list payload — fetch each project's summary in
      // parallel, same approach as the web dashboard.
      final dashboards = await Future.wait(projects.map((p) async {
        try {
          final d = await ApiClient.instance.get('/v1/projects/${p['id']}/dashboard') as Map<String, dynamic>;
          return d['data'] as Map<String, dynamic>?;
        } catch (_) {
          return null;
        }
      }));

      final merged = <Map<String, dynamic>>[];
      for (var i = 0; i < projects.length; i++) {
        final activities = dashboards[i]?['activities'] as Map?;
        final percentage = activities?['percentage'];
        merged.add({
          ...projects[i],
          'progress': percentage != null ? (percentage as num).round() : 0,
        });
      }

      if (!mounted) return;
      setState(() => _projects = merged);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les projets.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  List<Map<String, dynamic>> get _filtered {
    var list = _projects;
    if (_activeFilter != 'all') {
      list = list.where((p) => p['status'] == _activeFilter).toList();
    }
    if (_search.trim().isNotEmpty) {
      final q = _search.trim().toLowerCase();
      list = list.where((p) => (p['name'] as String? ?? '').toLowerCase().contains(q)).toList();
    }
    return list;
  }

  Widget _buildFilterChip(String id, String label) {
    final isActive = _activeFilter == id;
    return ScaleButton(
      onTap: () => setState(() => _activeFilter = id),
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
        decoration: BoxDecoration(
          color: isActive ? AppColors.brandTeal : AppColors.surface,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: isActive ? AppColors.brandTeal : AppColors.inputBorder),
        ),
        child: Text(
          label,
          style: TextStyle(
            color: isActive ? Colors.white : AppColors.textSecondary,
            fontWeight: FontWeight.w600,
            fontSize: 14,
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Projets', style: TextStyle(fontWeight: FontWeight.bold)),
        backgroundColor: AppColors.surfaceContainerLow,
        scrolledUnderElevation: 0,
      ),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
            child: TextField(
              onChanged: (v) => setState(() => _search = v),
              style: const TextStyle(fontSize: 13, color: AppColors.textSecondary),
              decoration: InputDecoration(
                hintText: 'Rechercher un projet…',
                hintStyle: const TextStyle(fontSize: 13, color: AppColors.textSecondary),
                prefixIcon: const Icon(Icons.search, size: 20, color: AppColors.textSecondary),
                filled: true,
                fillColor: AppColors.surface,
                contentPadding: const EdgeInsets.symmetric(vertical: 11),
                border: OutlineInputBorder(borderRadius: BorderRadius.circular(12), borderSide: const BorderSide(color: AppColors.inputBorder)),
                enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(12), borderSide: const BorderSide(color: AppColors.inputBorder)),
                focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(12), borderSide: const BorderSide(color: AppColors.brandTeal)),
              ),
            ),
          ),
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            padding: const EdgeInsets.all(16),
            child: Row(
              children: [
                _buildFilterChip('all', 'Tous'),
                const SizedBox(width: 8),
                _buildFilterChip('active', 'En cours'),
                const SizedBox(width: 8),
                _buildFilterChip('on_hold', 'En pause'),
                const SizedBox(width: 8),
                _buildFilterChip('completed', 'Terminés'),
              ],
            ),
          ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _load,
              color: AppColors.brandTeal,
              child: _loading
                  ? const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
                  : _error != null
                      ? ListView(
                          padding: const EdgeInsets.all(16),
                          children: [ErrorBanner(_error!)],
                        )
                      : _filtered.isEmpty
                          ? ListView(
                              children: const [
                                EmptyState(icon: Icons.folder_open_outlined, message: 'Aucun projet.'),
                              ],
                            )
                          : ListView.builder(
                              padding: const EdgeInsets.symmetric(horizontal: 16),
                              itemCount: _filtered.length,
                              itemBuilder: (context, index) {
                                final project = _filtered[index];
                                final style = ProjectStatusStyle.of(project['status'] as String?);
                                final progress = (project['progress'] as int?) ?? 0;

                                return AppCard(
                                  margin: const EdgeInsets.only(bottom: 14),
                                  padding: const EdgeInsets.all(16),
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      Row(
                                        children: [
                                          IconChip(icon: Icons.folder_outlined, color: style.color, size: 36, iconSize: 17),
                                          const SizedBox(width: 12),
                                          Expanded(
                                            child: Text(
                                              project['name'] as String? ?? '',
                                              style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16),
                                              overflow: TextOverflow.ellipsis,
                                            ),
                                          ),
                                          const SizedBox(width: 8),
                                          StatusPill(label: style.label, color: style.color),
                                        ],
                                      ),
                                      if ((project['description'] as String? ?? '').isNotEmpty) ...[
                                        const SizedBox(height: 8),
                                        Text(
                                          project['description'] as String,
                                          style: const TextStyle(color: AppColors.textSecondary, fontSize: 14),
                                          maxLines: 2,
                                          overflow: TextOverflow.ellipsis,
                                        ),
                                      ],
                                      const SizedBox(height: 12),
                                      ClipRRect(
                                        borderRadius: BorderRadius.circular(3),
                                        child: LinearProgressIndicator(
                                          value: progress / 100,
                                          backgroundColor: AppColors.inputBorder,
                                          color: AppColors.brandTeal,
                                          minHeight: 6,
                                        ),
                                      ),
                                      const SizedBox(height: 6),
                                      Text('$progress% complété', style: const TextStyle(fontWeight: FontWeight.w600, color: AppColors.textSecondary, fontSize: 12)),
                                    ],
                                  ),
                                );
                              },
                            ),
            ),
          ),
        ],
      ),
    );
  }
}
