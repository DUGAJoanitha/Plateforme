import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter/material.dart';

import '../core/services/api_client.dart';
import '../core/services/field_queue_service.dart';
import '../core/services/field_service.dart';
import '../core/services/my_work_service.dart';
import '../core/services/queue_sync_engine.dart';
import '../core/services/sync_failure_classifier.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';
import 'field_form_screen.dart';

class FieldCollectionScreen extends StatefulWidget {
  const FieldCollectionScreen({super.key});

  @override
  State<FieldCollectionScreen> createState() => _FieldCollectionScreenState();
}

class _FieldCollectionScreenState extends State<FieldCollectionScreen> {
  static const _autoSyncInterval = Duration(seconds: 30);

  List<Map<String, dynamic>> _projects = [];
  int? _selectedProjectId;
  List<Map<String, dynamic>> _forms = [];
  List<QueuedSubmission> _queue = [];

  // Activities assigned to the current agent within the selected project —
  // a collection must be tied to one of these (see _loadActivities), not
  // picked freely from every activity in the project.
  List<Map<String, dynamic>> _myActivities = [];
  int? _selectedActivityId;

  bool _loadingProjects = true;
  bool _loadingForms = false;
  bool _loadingActivities = false;
  bool _syncing = false;
  String? _error;
  Timer? _autoSyncTimer;
  StreamSubscription<List<ConnectivityResult>>? _connectivitySubscription;
  bool _wasOffline = false;

  @override
  void initState() {
    super.initState();
    _loadProjects();
    _loadQueue();
    // Auto-retry loop: periodically re-attempts network-class failures whose
    // backoff window has elapsed, without the agent having to reopen the
    // screen or tap anything — approximates "retry once connectivity returns".
    // Kept alongside the connectivity listener below (not replaced by it):
    // a device can report "connected" to a Wi-Fi/cellular radio that still
    // has no real path to the server, so this remains the fallback that
    // eventually retries regardless of what the OS claims about the link.
    _autoSyncTimer = Timer.periodic(_autoSyncInterval, (_) => _syncQueue());
    _connectivitySubscription = Connectivity().onConnectivityChanged.listen(_onConnectivityChanged);
  }

  @override
  void dispose() {
    _autoSyncTimer?.cancel();
    _connectivitySubscription?.cancel();
    super.dispose();
  }

  /// Syncs immediately on reconnection instead of waiting for the next
  /// _autoSyncTimer tick (up to 30s away) — the whole point of "hors ligne,
  /// synchronise plus tard" is that "plus tard" should mean "as soon as
  /// possible", not "on the next poll".
  void _onConnectivityChanged(List<ConnectivityResult> results) {
    final isOffline = results.every((r) => r == ConnectivityResult.none);
    if (_wasOffline && !isOffline) _syncQueue();
    _wasOffline = isOffline;
  }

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
      if (_selectedProjectId != null) {
        // Sequential, not parallel: which forms are visible depends on which
        // activity ends up selected (see _loadForms()'s activityId filter).
        await _loadActivities(_selectedProjectId!);
        await _loadForms(_selectedProjectId!);
      }
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les projets.');
    } finally {
      if (mounted) setState(() => _loadingProjects = false);
    }
  }

  Future<void> _loadForms(int projectId) async {
    if (_selectedActivityId == null) {
      setState(() => _forms = []);
      return;
    }
    setState(() => _loadingForms = true);
    try {
      final forms = await FieldService.instance.listForms(projectId, activityId: _selectedActivityId);
      if (!mounted) return;
      setState(() => _forms = forms);
    } catch (_) {
      if (mounted) setState(() => _forms = []);
    } finally {
      if (mounted) setState(() => _loadingForms = false);
    }
  }

  /// A collection must be tied to one of the agent's own assigned, not-yet-
  /// completed activities in the project — reusing "Mon travail"'s data
  /// source rather than the full project activity list, since only *my*
  /// assignments are valid targets for *my* field evidence.
  Future<void> _loadActivities(int projectId) async {
    setState(() {
      _loadingActivities = true;
      _selectedActivityId = null;
    });
    try {
      final res = await MyWorkService.instance.tasks();
      final data = (res['data'] as Map?) ?? {};
      final all = [
        ...((data['overdue'] as List?) ?? []),
        ...((data['today'] as List?) ?? []),
        ...((data['upcoming'] as List?) ?? []),
      ].cast<Map<String, dynamic>>();
      final activities = all.where((t) => t['source'] == 'activity' && t['project_id'] == projectId).toList();
      if (!mounted) return;
      setState(() {
        _myActivities = activities;
        _selectedActivityId = activities.isNotEmpty ? activities.first['id'] as int : null;
      });
    } catch (_) {
      if (mounted) setState(() => _myActivities = []);
    } finally {
      if (mounted) setState(() => _loadingActivities = false);
    }
  }

  Future<void> _loadQueue() async {
    final queue = await FieldQueueService.instance.getAll();
    if (mounted) setState(() => _queue = queue);
  }

  /// Attempts every eligible queued item via the shared QueueSyncEngine —
  /// the same logic BackgroundSyncService's WorkManager callback runs when
  /// the app isn't even open, so the two can never drift apart. [manual] is
  /// true only when the agent explicitly taps "Réessayer".
  Future<void> _syncQueue({bool manual = false, String? onlyLocalId}) async {
    if (_syncing || _queue.isEmpty) return;
    setState(() => _syncing = true);

    final result = await QueueSyncEngine.sync(manual: manual, onlyLocalId: onlyLocalId);

    await _loadQueue();
    if (!mounted) return;
    setState(() => _syncing = false);

    if (manual) {
      final message = result.synced > 0
          ? '${result.synced} collecte(s) synchronisée(s).'
          : result.waiting > 0
              ? 'Toujours hors-ligne : rien de synchronisé.'
              : 'Aucune collecte synchronisée — voir les détails ci-dessous.';
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Collecte terrain', style: TextStyle(fontWeight: FontWeight.bold)),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
      ),
      body: RefreshIndicator(
        onRefresh: () async {
          await _loadProjects();
          await _loadQueue();
        },
        color: AppColors.brandTeal,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_queue.isNotEmpty) ...[
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(color: AppColors.brandTeal, borderRadius: BorderRadius.circular(20)),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('${_queue.length} collecte(s) en attente d\'envoi', style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 15)),
                    const SizedBox(height: 4),
                    const Text('Enregistrées localement, pas encore envoyées au serveur.', style: TextStyle(color: Colors.white70, fontSize: 12)),
                    const SizedBox(height: 12),
                    SizedBox(
                      width: double.infinity,
                      child: OutlinedButton(
                        style: OutlinedButton.styleFrom(
                          backgroundColor: Colors.white,
                          foregroundColor: AppColors.brandTeal,
                          side: BorderSide.none,
                        ),
                        onPressed: _syncing ? null : () => _syncQueue(manual: true),
                        child: Text(_syncing ? 'Synchronisation...' : 'Synchroniser maintenant'),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 12),
              for (final item in _queue) _buildQueueItemTile(item),
              const SizedBox(height: 8),
            ],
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
                onChanged: (id) async {
                  if (id == null) return;
                  setState(() => _selectedProjectId = id);
                  await _loadActivities(id);
                  await _loadForms(id);
                },
              ),
            const SizedBox(height: 24),
            const Text('Activité assignée', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
            const SizedBox(height: 4),
            const Text(
              'Chaque collecte doit prouver une activité précise qui vous est assignée.',
              style: TextStyle(color: AppColors.textSecondary, fontSize: 12),
            ),
            const SizedBox(height: 8),
            if (_loadingActivities)
              const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
            else if (_myActivities.isEmpty)
              const ErrorBanner(
                "Aucune activité ne vous est assignée sur ce projet. Contactez votre coordinateur pour être assigné avant de collecter.",
              )
            else
              DropdownButtonFormField<int>(
                initialValue: _selectedActivityId,
                decoration: InputDecoration(
                  border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
                  filled: true,
                  fillColor: AppColors.surface,
                ),
                items: _myActivities
                    .map((a) => DropdownMenuItem(
                          value: a['id'] as int,
                          child: Text(a['title'] as String? ?? '', overflow: TextOverflow.ellipsis),
                        ))
                    .toList(),
                onChanged: (id) {
                  setState(() => _selectedActivityId = id);
                  if (_selectedProjectId != null) _loadForms(_selectedProjectId!);
                },
              ),
            const SizedBox(height: 24),
            const Text('Formulaires disponibles', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
            const SizedBox(height: 8),
            if (_myActivities.isEmpty) ...[
              const Text(
                'La liste des formulaires apparaîtra une fois une activité assignée sélectionnée.',
                style: TextStyle(color: AppColors.textSecondary, fontSize: 13),
              ),
            ] else if (_loadingForms)
              const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
            else if (_forms.isEmpty)
              const Text('Aucun formulaire pour ce projet.', style: TextStyle(color: AppColors.textSecondary))
            else
              for (final form in _forms) _buildFormTile(form),
          ],
        ),
      ),
    );
  }

  Widget _buildQueueItemTile(QueuedSubmission item) {
    final isDefinitive = item.failureReason == SyncFailureReason.rejected.name ||
        item.failureReason == SyncFailureReason.missingFile.name;
    final autoRetryExhausted = item.retryCount >= QueueSyncEngine.maxAutoRetries;
    final needsManualAction = item.status == SubmissionStatus.failed && (isDefinitive || autoRetryExhausted);

    IconData icon;
    Color color;
    String label;
    switch (item.status) {
      case SubmissionStatus.syncing:
        icon = Icons.sync;
        color = AppColors.brandTeal;
        label = 'Envoi en cours...';
        break;
      case SubmissionStatus.failed:
        icon = item.failureReason == SyncFailureReason.missingFile.name ? Icons.image_not_supported_outlined : Icons.error_outline;
        color = AppColors.error;
        label = item.lastError ?? 'Échec de la synchronisation.';
        break;
      case SubmissionStatus.synced:
        icon = Icons.check_circle_outline;
        color = AppColors.brandTeal;
        label = 'Synchronisée.';
        break;
      case SubmissionStatus.pending:
        icon = Icons.schedule;
        color = AppColors.textSecondary;
        label = 'En attente d\'envoi.';
        break;
    }

    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: AppColors.surface, borderRadius: BorderRadius.circular(14), border: Border.all(color: AppColors.outline, width: 0.5)),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, color: color, size: 18),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(item.formName, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13)),
                const SizedBox(height: 2),
                Text(label, style: TextStyle(fontSize: 11, color: color)),
              ],
            ),
          ),
          if (needsManualAction)
            TextButton(
              onPressed: _syncing ? null : () => _syncQueue(manual: true, onlyLocalId: item.localId),
              child: const Text('Réessayer', style: TextStyle(fontSize: 12)),
            ),
        ],
      ),
    );
  }

  Widget _buildFormTile(Map<String, dynamic> form) {
    final alreadySubmitted = form['already_submitted_by_me'] == true;

    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: AppColors.outline, width: 0.5),
      ),
      child: Opacity(
        opacity: alreadySubmitted ? 0.5 : 1,
        child: ListTile(
          contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
          leading: Container(
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(color: AppColors.brandTeal.withAlpha(26), borderRadius: BorderRadius.circular(12)),
            child: const Icon(Icons.assignment_outlined, color: AppColors.brandTeal),
          ),
          title: Text(form['name'] as String? ?? '', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
          subtitle: alreadySubmitted
              ? const Text('Déjà soumis', style: TextStyle(color: AppColors.brandTeal, fontWeight: FontWeight.w600, fontSize: 12))
              : (form['description'] != null ? Text(form['description'] as String, maxLines: 1, overflow: TextOverflow.ellipsis) : null),
          trailing: alreadySubmitted ? const Icon(Icons.check_circle_outline, color: AppColors.brandTeal) : const Icon(Icons.chevron_right, color: AppColors.textSecondary),
          onTap: (_selectedActivityId == null || alreadySubmitted)
              ? null
              : () async {
                  final activity = _myActivities.firstWhere((a) => a['id'] == _selectedActivityId);
                  final result = await Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => FieldFormScreen(
                        projectId: _selectedProjectId!,
                        form: form,
                        activityId: _selectedActivityId!,
                        activityName: activity['title'] as String? ?? '',
                      ),
                    ),
                  );
                  if (result == true) {
                    await _loadQueue();
                    await _loadForms(_selectedProjectId!);
                  }
                },
        ),
      ),
    );
  }
}
