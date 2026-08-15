import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/services/auth_service.dart';
import '../core/services/notification_service.dart';
import '../core/theme/app_theme.dart';
import '../core/theme/project_status.dart';
import '../core/widgets/app_ui.dart';
import '../core/widgets/blob_background.dart';
import '../core/widgets/scale_button.dart';
import '../core/widgets/submission_detail_sheet.dart';
import 'activities_screen.dart';
import 'field_collection_screen.dart';
import 'notifications_screen.dart';
import 'programmes_screen.dart';
import 'reports_screen.dart';
import 'risks_screen.dart';

class DashboardScreen extends StatefulWidget {
  const DashboardScreen({super.key});

  @override
  State<DashboardScreen> createState() => _DashboardScreenState();
}

class _DashboardScreenState extends State<DashboardScreen>
    with SingleTickerProviderStateMixin {
  Map<String, dynamic>? _user;
  Map<String, dynamic>? _data;
  int _unreadCount = 0;
  bool _loading = true;
  String? _error;

  static const _roleLabels = {
    'super_admin': 'Super administrateur',
    'coordinator': 'Coordinateur',
    'se_manager': 'Responsable S&E',
    'field_agent': 'Agent terrain',
    'accountant': 'Comptable',
    'partner': 'Bailleur/Partenaire',
  };

  // Content reveals once loaded rather than popping in instantly — re-runs
  // on every successful load, including pull-to-refresh, so the screen
  // always feels alive rather than just the very first time it mounts.
  late final AnimationController _revealController;

  Animation<double> _reveal(double start, double end) => CurvedAnimation(
    parent: _revealController,
    curve: Interval(start, end, curve: Curves.easeOutCubic),
  );

  Widget _fadeSlide(
    Widget child,
    Animation<double> anim, {
    double offset = 18,
  }) {
    return FadeTransition(
      opacity: anim,
      child: AnimatedBuilder(
        animation: anim,
        builder: (context, c) => Transform.translate(
          offset: Offset(0, (1 - anim.value) * offset),
          child: c,
        ),
        child: child,
      ),
    );
  }

  @override
  void initState() {
    super.initState();
    _revealController = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 700),
    );
    _load();
  }

  @override
  void dispose() {
    _revealController.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });

    try {
      final results = await Future.wait([
        AuthService.instance.me(),
        ApiClient.instance.get('/v1/dashboard'),
        NotificationService.instance.unreadCount(),
      ]);
      if (!mounted) return;
      setState(() {
        _user = results[0] as Map<String, dynamic>;
        _data =
            (results[1] as Map<String, dynamic>)['data']
                as Map<String, dynamic>;
        _unreadCount = results[2] as int;
      });
      _revealController.forward(from: 0);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } catch (_) {
      if (mounted) setState(() => _error = 'Impossible de charger le tableau de bord.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  static const double _headerHeight = 168;
  static const double _cardOverlap = 26;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);

    return Scaffold(
      backgroundColor: AppColors.brandTeal,
      body: Stack(
        children: [
          Positioned(
            top: 0,
            left: 0,
            right: 0,
            height: _headerHeight,
            child: BlobBackground(
              height: _headerHeight,
              child: SafeArea(
                bottom: false,
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 16),
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            'Bonjour,',
                            style: TextStyle(
                              fontSize: 12,
                              fontWeight: FontWeight.w600,
                              color: Colors.white.withValues(alpha: 0.75),
                            ),
                          ),
                          Text(
                            (_user?['name'] as String?) ?? '...',
                            style: theme.textTheme.headlineSmall?.copyWith(
                              fontWeight: FontWeight.bold,
                              color: Colors.white,
                            ),
                          ),
                          if (_user != null)
                            Text(
                              _roleLabels[_user!['role']] ?? '',
                              style: TextStyle(
                                color: Colors.white.withValues(alpha: 0.75),
                                fontSize: 12,
                              ),
                            ),
                        ],
                      ),
                      Row(
                        children: [
                          IconButton(
                            onPressed: () async {
                              await Navigator.of(context).push(
                                MaterialPageRoute(
                                  builder: (_) => const NotificationsScreen(),
                                ),
                              );
                              _load(); // refresh the badge — items may have been read while the screen was open
                            },
                            icon: Badge(
                              label: Text('$_unreadCount'),
                              isLabelVisible: _unreadCount > 0,
                              child: const Icon(
                                Icons.notifications_outlined,
                                color: Colors.white,
                              ),
                            ),
                          ),
                          CircleAvatar(
                            backgroundColor: Colors.white,
                            child: Text(
                              _initials(),
                              style: const TextStyle(
                                color: AppColors.brandTeal,
                                fontWeight: FontWeight.bold,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
          Positioned(
            top: _headerHeight - _cardOverlap,
            left: 0,
            right: 0,
            bottom: 0,
            child: ClipRRect(
              borderRadius: const BorderRadius.only(
                topLeft: Radius.circular(28),
                topRight: Radius.circular(28),
              ),
              child: Container(
                color: AppColors.surfaceContainerLow,
                child: RefreshIndicator(
                  onRefresh: _load,
                  color: AppColors.brandTeal,
                  child: SingleChildScrollView(
                    physics: const AlwaysScrollableScrollPhysics(),
                    padding: const EdgeInsets.fromLTRB(16, 20, 16, 16),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        _fadeSlide(
                          _buildQuickLinks(context),
                          _reveal(0.0, 0.5),
                        ),
                        const SizedBox(height: 20),
                        AnimatedSwitcher(
                          duration: const Duration(milliseconds: 350),
                          child: _loading
                              ? const Padding(
                                  key: ValueKey('loading'),
                                  padding: EdgeInsets.only(top: 64),
                                  child: Center(
                                    child: CircularProgressIndicator(
                                      color: AppColors.brandTeal,
                                    ),
                                  ),
                                )
                              : _error != null
                              ? KeyedSubtree(
                                  key: const ValueKey('error'),
                                  child: ErrorBanner(_error!),
                                )
                              : _data != null
                              ? _fadeSlide(
                                  KeyedSubtree(
                                    key: const ValueKey('content'),
                                    child: _buildRoleContent(
                                      _user?['role'] as String?,
                                      _data!,
                                    ),
                                  ),
                                  _reveal(0.15, 0.7),
                                  offset: 24,
                                )
                              : const SizedBox.shrink(key: ValueKey('empty')),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  String _initials() {
    final name = _user?['name'] as String?;
    if (name == null || name.trim().isEmpty) return 'NX';
    return name
        .trim()
        .split(RegExp(r'\s+'))
        .map((p) => p[0])
        .take(2)
        .join()
        .toUpperCase();
  }

  Widget _buildQuickLinks(BuildContext context) {
    Widget tile(String label, IconData icon, Color color, Widget screen) {
      return Expanded(
        child: ScaleButton(
          onTap: () => Navigator.of(
            context,
          ).push(MaterialPageRoute(builder: (_) => screen)),
          child: Container(
            padding: const EdgeInsets.symmetric(vertical: 16, horizontal: 6),
            decoration: BoxDecoration(
              color: AppColors.surface,
              borderRadius: BorderRadius.circular(18),
              border: Border.all(color: AppColors.outline),
              boxShadow: AppColors.cardShadow(opacity: 0.04),
            ),
            child: Column(
              children: [
                IconChip(icon: icon, color: color, size: 38, iconSize: 19),
                const SizedBox(height: 8),
                Text(
                  label,
                  style: const TextStyle(
                    fontSize: 11,
                    fontWeight: FontWeight.w600,
                    color: AppColors.textPrimary,
                  ),
                ),
              ],
            ),
          ),
        ),
      );
    }

    return Row(
      children: [
        tile('Activités', Icons.timeline_outlined, AppColors.brandTeal, const ActivitiesScreen()),
        const SizedBox(width: 8),
        tile(
          'Programmes',
          Icons.dashboard_customize_outlined,
          AppColors.secondary,
          const ProgrammesScreen(),
        ),
        const SizedBox(width: 8),
        tile('Rapports', Icons.description_outlined, AppColors.tertiary, const ReportsScreen()),
        const SizedBox(width: 8),
        tile('Risques', Icons.warning_amber_outlined, AppColors.error, const RisksScreen()),
      ],
    );
  }

  Widget _buildRoleContent(String? role, Map<String, dynamic> data) {
    switch (role) {
      case 'field_agent':
        return _fieldAgentContent(data);
      case 'coordinator':
        return _coordinatorContent(data);
      case 'se_manager':
        return _seManagerContent(data);
      case 'accountant':
        return _accountantContent(data);
      case 'super_admin':
        return _superAdminContent(data);
      case 'partner':
        return _donorContent(data);
      default:
        return const Text(
          'Aucune donnée disponible pour ce rôle.',
          style: TextStyle(color: AppColors.textSecondary),
        );
    }
  }

  Widget _fieldAgentContent(Map<String, dynamic> data) {
    final activities = (data['my_activities'] as List?) ?? [];
    final pendingSync = (data['sync_status'] as Map?)?['pending_upload'] ?? 0;
    final submissions = (data['recent_submissions'] as List?) ?? [];

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Container(
          width: double.infinity,
          padding: const EdgeInsets.all(20),
          decoration: BoxDecoration(
            color: AppColors.brandTeal,
            borderRadius: BorderRadius.circular(24),
            boxShadow: AppColors.cardShadow(opacity: 0.18, blur: 20),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  const Text(
                    'Synchronisation',
                    style: TextStyle(color: Colors.white70, fontSize: 14, fontWeight: FontWeight.w600),
                  ),
                  Container(
                    width: 34,
                    height: 34,
                    decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.14), shape: BoxShape.circle),
                    child: const Icon(Icons.sync, color: Colors.white, size: 17),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              Text(
                '$pendingSync formulaire(s) en attente',
                style: const TextStyle(
                  color: Colors.white,
                  fontSize: 20,
                  fontWeight: FontWeight.bold,
                ),
              ),
              const SizedBox(height: 16),
              SizedBox(
                width: double.infinity,
                child: OutlinedButton.icon(
                  style: OutlinedButton.styleFrom(
                    backgroundColor: Colors.white,
                    foregroundColor: AppColors.brandTeal,
                    side: BorderSide.none,
                  ),
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => const FieldCollectionScreen(),
                    ),
                  ),
                  icon: const Icon(Icons.add_location_alt_outlined),
                  label: const Text('Nouvelle collecte'),
                ),
              ),
            ],
          ),
        ),
        const SizedBox(height: 24),
        _sectionTitle('Mes activités assignées'),
        if (activities.isEmpty) _emptyText('Aucune activité assignée.'),
        for (final a in activities)
          _listTile(
            a['name'] as String? ?? '',
            _endDateLabel(a['end_date'] as String?),
            subtitle: a['project_name'] as String?,
            icon: Icons.timeline_outlined,
          ),
        const SizedBox(height: 24),
        _sectionTitle('Dernières soumissions'),
        if (submissions.isEmpty) _emptyText('Aucune soumission.'),
        for (final s in submissions)
          _listTile(
            'Soumission #${s['id']}',
            _submissionLabel(s['status'] as String?),
            icon: Icons.assignment_turned_in_outlined,
            onTap: s['project_id'] == null
                ? null
                : () => showModalBottomSheet<void>(
                      context: context,
                      isScrollControlled: true,
                      backgroundColor: Colors.transparent,
                      builder: (_) => SubmissionDetailSheet(
                        projectId: s['project_id'] as int,
                        submissionId: s['id'] as int,
                        canReview: false,
                      ),
                    ),
          ),
      ],
    );
  }

  Widget _coordinatorContent(Map<String, dynamic> data) {
    final projects = (data['projects'] as List?) ?? [];
    final activities = data['activities'] as Map? ?? {};
    final budget = data['budget'] as Map? ?? {};

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        _statRow([
          _StatItem('Projets', '${projects.length}', icon: Icons.folder_outlined, color: AppColors.brandTeal),
          _StatItem('Échéances (7j)', '${activities['due_soon'] ?? 0}', icon: Icons.schedule, color: AppColors.secondary),
          _StatItem('En retard', '${activities['overdue'] ?? 0}', icon: Icons.warning_amber_outlined, color: AppColors.error),
        ]),
        const SizedBox(height: 24),
        Container(
          width: double.infinity,
          padding: const EdgeInsets.all(20),
          decoration: BoxDecoration(
            color: AppColors.brandTeal,
            borderRadius: BorderRadius.circular(24),
            boxShadow: AppColors.cardShadow(opacity: 0.18, blur: 20),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  const Text(
                    'Budget consommé',
                    style: TextStyle(color: Colors.white70, fontSize: 14, fontWeight: FontWeight.w600),
                  ),
                  Container(
                    width: 34,
                    height: 34,
                    decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.14), shape: BoxShape.circle),
                    child: const Icon(Icons.account_balance_wallet_outlined, color: Colors.white, size: 17),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              Text(
                _formatMoney(budget['spent']),
                style: const TextStyle(
                  color: Colors.white,
                  fontSize: 24,
                  fontWeight: FontWeight.bold,
                  fontFeatures: [FontFeature.tabularFigures()],
                ),
              ),
            ],
          ),
        ),
        const SizedBox(height: 24),
        _sectionTitle('Mes projets'),
        if (projects.isEmpty) _emptyText('Aucun projet.'),
        for (final p in projects)
          _projectProgressCard(
            name: p['name'] as String? ?? '',
            status: p['status'] as String?,
            progress: (p['progress'] as num?) ?? 0,
          ),
      ],
    );
  }

  Widget _seManagerContent(Map<String, dynamic> data) {
    final kpiComparison = (data['kpi_comparison'] as List?) ?? [];
    final rate = data['global_realisation_rate'] ?? 0;
    final alerts = (data['data_quality_alerts'] as List?) ?? [];

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        _statRow([
          _StatItem('Taux de réalisation', '$rate%', icon: Icons.trending_up, color: AppColors.brandTeal),
          _StatItem('Projets suivis', '${kpiComparison.length}', icon: Icons.folder_outlined, color: AppColors.secondary),
          _StatItem('Alertes qualité', '${alerts.length}', icon: Icons.report_gmailerrorred_outlined, color: AppColors.error),
        ]),
        const SizedBox(height: 24),
        _sectionTitle('Performance par projet'),
        if (kpiComparison.isEmpty) _emptyText('Aucune donnée disponible.'),
        for (final p in kpiComparison)
          _listTile(
            p['project_name'] as String? ?? '',
            '${p['avg_performance'] ?? '—'}%',
            icon: Icons.bar_chart,
          ),
      ],
    );
  }

  Widget _accountantContent(Map<String, dynamic> data) {
    final pending = (data['pending_expenses'] as List?) ?? [];
    final budgets = (data['budget_overview'] as List?) ?? [];
    final overBudget = (data['over_budget_projects'] as List?) ?? [];

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        _statRow([
          _StatItem('Dépenses en attente', '${pending.length}', icon: Icons.hourglass_empty, color: AppColors.secondary),
          _StatItem('Dépassements', '${overBudget.length}', icon: Icons.trending_up, color: AppColors.error),
        ]),
        const SizedBox(height: 24),
        _sectionTitle('File d\'attente des dépenses'),
        if (pending.isEmpty) _emptyText('Aucune dépense en attente.'),
        for (final e in pending)
          _listTile(
            e['description'] as String? ?? '',
            _formatMoney(e['amount']),
            icon: Icons.receipt_long_outlined,
          ),
        const SizedBox(height: 24),
        _sectionTitle('Budgets par projet'),
        if (budgets.isEmpty) _emptyText('Aucun budget enregistré.'),
        for (final b in budgets)
          _listTile(
            b['project_name'] as String? ?? '',
            '${_formatMoney(b['spent'])} / ${_formatMoney(b['allocated'])}',
            icon: Icons.account_balance_wallet_outlined,
          ),
      ],
    );
  }

  Widget _superAdminContent(Map<String, dynamic> data) {
    final users = data['users'] as Map? ?? {};
    final projects = data['projects'] as Map? ?? {};
    final alerts = data['system_alerts'] as Map? ?? {};

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        _statRow([
          _StatItem('Projets actifs', '${projects['active_total'] ?? 0}', icon: Icons.folder_open_outlined, color: AppColors.brandTeal),
          _StatItem('Utilisateurs actifs', '${users['active_total'] ?? 0}', icon: Icons.people_outline, color: AppColors.secondary),
          _StatItem('Projets', '${projects['total'] ?? 0}', icon: Icons.folder_outlined, color: AppColors.tertiary),
        ]),
        const SizedBox(height: 24),
        _sectionTitle('Alertes système'),
        _listTile('Jobs en échec', '${alerts['failed_jobs'] ?? 0}', icon: Icons.error_outline),
        _listTile('Jobs en attente', '${alerts['pending_jobs'] ?? 0}', icon: Icons.hourglass_empty),
      ],
    );
  }

  Widget _donorContent(Map<String, dynamic> data) {
    final projects = (data['projects'] as List?) ?? [];
    final reports = (data['reports'] as List?) ?? [];

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        _statRow([
          _StatItem('Projets financés', '${projects.length}', icon: Icons.folder_outlined, color: AppColors.brandTeal),
          _StatItem('Rapports', '${reports.length}', icon: Icons.description_outlined, color: AppColors.secondary),
        ]),
        const SizedBox(height: 24),
        _sectionTitle('Vue synthétique'),
        if (projects.isEmpty) _emptyText('Aucun projet.'),
        for (final p in projects)
          _projectProgressCard(
            name: p['name'] as String? ?? '',
            status: p['status'] as String?,
            progress: (p['progress'] as num?) ?? 0,
            caption: p['narrative'] as String?,
          ),
      ],
    );
  }

  Widget _statRow(List<_StatItem> items) {
    return Row(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final item in items) ...[
          Expanded(
            child: Container(
              padding: const EdgeInsets.symmetric(vertical: 16, horizontal: 10),
              decoration: BoxDecoration(
                color: AppColors.surface,
                borderRadius: BorderRadius.circular(16),
                border: Border.all(color: AppColors.outline),
                boxShadow: AppColors.cardShadow(opacity: 0.04),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  IconChip(icon: item.icon, color: item.color, size: 30, iconSize: 15),
                  const SizedBox(height: 10),
                  Text(
                    item.value,
                    style: TextStyle(
                      fontWeight: FontWeight.w800,
                      fontSize: 19,
                      color: item.color,
                      fontFeatures: const [FontFeature.tabularFigures()],
                    ),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    item.label,
                    style: const TextStyle(
                      fontSize: 10.5,
                      fontWeight: FontWeight.w600,
                      color: AppColors.textSecondary,
                    ),
                  ),
                ],
              ),
            ),
          ),
          if (item != items.last) const SizedBox(width: 8),
        ],
      ],
    );
  }

  Widget _sectionTitle(String title) => SectionHeader(title);

  Widget _emptyText(String text) => EmptyState(icon: Icons.inbox_outlined, message: text);

  Widget _listTile(String title, String trailing, {String? subtitle, IconData icon = Icons.circle_outlined, VoidCallback? onTap}) {
    final card = AppCard(
      margin: const EdgeInsets.only(bottom: 10),
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      child: Row(
        children: [
          IconChip(icon: icon, size: 34, iconSize: 16),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  title,
                  style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13),
                  overflow: TextOverflow.ellipsis,
                ),
                // Which project this belongs to — a field_agent can be
                // assigned across several projects at once, so the activity
                // name alone isn't enough to place it.
                if (subtitle != null && subtitle.isNotEmpty) ...[
                  const SizedBox(height: 2),
                  Text(
                    subtitle,
                    style: const TextStyle(color: AppColors.brandTeal, fontSize: 11, fontWeight: FontWeight.w600),
                    overflow: TextOverflow.ellipsis,
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(width: 8),
          Text(
            trailing,
            style: const TextStyle(
              color: AppColors.textSecondary,
              fontSize: 12,
              fontWeight: FontWeight.w600,
            ),
          ),
          if (onTap != null) ...[
            const SizedBox(width: 4),
            const Icon(Icons.chevron_right, size: 18, color: AppColors.textSecondary),
          ],
        ],
      ),
    );

    if (onTap == null) return card;
    return InkWell(borderRadius: BorderRadius.circular(14), onTap: onTap, child: card);
  }

  /// A project row with status pill + thin progress bar — matches the
  /// imported design's project-card language, shared by the coordinator
  /// and donor dashboard sections.
  Widget _projectProgressCard({
    required String name,
    required String? status,
    required num progress,
    String? caption,
  }) {
    final style = ProjectStatusStyle.of(status);
    return AppCard(
      margin: const EdgeInsets.only(bottom: 10),
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Expanded(
                child: Text(
                  name,
                  style: const TextStyle(
                    fontWeight: FontWeight.bold,
                    fontSize: 14,
                  ),
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 10,
                  vertical: 4,
                ),
                decoration: BoxDecoration(
                  color: style.background,
                  borderRadius: BorderRadius.circular(100),
                ),
                child: Text(
                  style.label,
                  style: TextStyle(
                    color: style.color,
                    fontSize: 11,
                    fontWeight: FontWeight.bold,
                  ),
                ),
              ),
            ],
          ),
          if (caption != null) ...[
            const SizedBox(height: 2),
            Text(
              caption,
              style: const TextStyle(
                color: AppColors.textSecondary,
                fontSize: 12,
              ),
            ),
          ],
          const SizedBox(height: 10),
          ClipRRect(
            borderRadius: BorderRadius.circular(3),
            child: LinearProgressIndicator(
              value: progress / 100,
              minHeight: 6,
              backgroundColor: AppColors.inputBorder,
              color: AppColors.brandTeal,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            '$progress% complété',
            style: const TextStyle(
              color: AppColors.textSecondary,
              fontSize: 12,
              fontWeight: FontWeight.w600,
            ),
          ),
        ],
      ),
    );
  }

  String _endDateLabel(String? isoDate) {
    if (isoDate == null) return '';
    final date = DateTime.tryParse(isoDate);
    if (date == null) return '';
    return '${date.day}/${date.month}/${date.year}';
  }

  // Only ever renders the agent's OWN "Dernières soumissions" — from their
  // side, 'pending' means "I already sent it, someone else needs to review
  // it now", not "not yet done". "En attente" read as if the submission
  // itself hadn't gone through.
  String _submissionLabel(String? status) {
    const labels = {
      'pending': 'Soumis',
      'synced': 'Synchronisée',
      'validated': 'Validée',
      'rejected': 'Rejetée',
    };
    return labels[status] ?? status ?? '';
  }

  String _formatMoney(dynamic value) {
    final n = num.tryParse('$value') ?? 0;
    if (n == 0) return '0 FCFA';
    return '${(n / 1000000).toStringAsFixed(1)}M FCFA';
  }
}

class _StatItem {
  final String label;
  final String value;
  final IconData icon;
  final Color color;
  const _StatItem(this.label, this.value, {this.icon = Icons.insights_outlined, this.color = AppColors.brandTeal});
}
