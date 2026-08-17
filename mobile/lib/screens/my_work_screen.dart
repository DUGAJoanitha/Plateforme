import 'package:flutter/material.dart';
import 'package:table_calendar/table_calendar.dart';
import '../core/services/api_client.dart';
import '../core/services/my_work_service.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';
import '../core/widgets/scale_button.dart';
import 'expense_submission_screen.dart';

/// "Mon travail" tab (Partie D) — the field_agent-facing mirror of
/// Frontend/app/pages/my-work.vue's "Tâches" tab: activities assigned to the
/// current user (responsible_id or the activity_user pivot), grouped by
/// due date, so a newly-assigned activity shows up here with no manual sync.
class MyWorkScreen extends StatefulWidget {
  const MyWorkScreen({super.key});

  @override
  State<MyWorkScreen> createState() => _MyWorkScreenState();
}

class _MyWorkScreenState extends State<MyWorkScreen> {
  List<Map<String, dynamic>> _overdue = [];
  List<Map<String, dynamic>> _today = [];
  List<Map<String, dynamic>> _upcoming = [];
  bool _loading = true;
  String? _error;

  // Liste / Calendrier toggle — the calendar reuses the exact same tasks
  // data as the list, just organized by day instead of by due-date bucket.
  bool _showCalendar = false;
  DateTime _focusedDay = DateTime.now();
  DateTime _selectedDay = DateTime.now();

  static const _statusLabels = {
    'pending': 'À faire',
    'in_progress': 'En cours',
    'blocked': 'Bloquée',
    'completed': 'Terminée',
    'cancelled': 'Annulée',
  };

  static const _monthNames = [
    'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
    'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre',
  ];
  static const _weekdayShort = ['L', 'M', 'M', 'J', 'V', 'S', 'D'];

  List<Map<String, dynamic>> get _all => [..._overdue, ..._today, ..._upcoming];

  List<Map<String, dynamic>> _eventsForDay(DateTime day) {
    return _all.where((t) {
      final due = DateTime.tryParse(t['due_date'] as String? ?? '');
      return due != null && isSameDay(due, day);
    }).toList();
  }

  Color _accentForDay(DateTime day) {
    final today = DateTime.now();
    final d = DateTime(day.year, day.month, day.day);
    final t = DateTime(today.year, today.month, today.day);
    if (d.isBefore(t)) return AppColors.error;
    if (d.isAtSameMomentAs(t)) return AppColors.brandTeal;
    return AppColors.textSecondary;
  }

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
      final res = await MyWorkService.instance.tasks();
      final data = (res['data'] as Map?) ?? {};
      if (!mounted) return;
      setState(() {
        _overdue = ((data['overdue'] as List?) ?? []).cast<Map<String, dynamic>>();
        _today = ((data['today'] as List?) ?? []).cast<Map<String, dynamic>>();
        _upcoming = ((data['upcoming'] as List?) ?? []).cast<Map<String, dynamic>>();
      });
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger vos tâches.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  String _dateLabel(String? isoDate) {
    if (isoDate == null) return 'Sans échéance';
    final date = DateTime.tryParse(isoDate);
    if (date == null) return 'Sans échéance';
    return '${date.day.toString().padLeft(2, '0')}/${date.month.toString().padLeft(2, '0')}';
  }

  @override
  Widget build(BuildContext context) {
    final isEmpty = _overdue.isEmpty && _today.isEmpty && _upcoming.isEmpty;

    return Scaffold(
      appBar: AppBar(
        title: const Text('Mon travail', style: TextStyle(fontWeight: FontWeight.bold)),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
          : Column(
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
                  child: _buildViewToggle(),
                ),
                Expanded(
                  child: RefreshIndicator(
                    onRefresh: _load,
                    color: AppColors.brandTeal,
                    child: _error != null
                        ? ListView(
                            padding: const EdgeInsets.all(16),
                            children: [ErrorBanner(_error!)],
                          )
                        : _showCalendar
                            ? _buildCalendarView()
                            : ListView(
                                padding: const EdgeInsets.all(16),
                                children: [
                                  if (isEmpty)
                                    const EmptyState(
                                      icon: Icons.task_alt,
                                      message: 'Aucune tâche en cours.',
                                      caption: 'Profitez-en !',
                                    )
                                  else ...[
                                    if (_overdue.isNotEmpty) _buildGroup('En retard', _overdue, AppColors.error),
                                    if (_today.isNotEmpty) _buildGroup('Aujourd\'hui', _today, AppColors.brandTeal),
                                    if (_upcoming.isNotEmpty) _buildGroup('À venir', _upcoming, AppColors.textSecondary),
                                  ],
                                ],
                              ),
                  ),
                ),
              ],
            ),
    );
  }

  Widget _buildViewToggle() {
    Widget segment(String label, IconData icon, bool selected, VoidCallback onTap) {
      return Expanded(
        child: ScaleButton(
          onTap: onTap,
          child: Container(
            padding: const EdgeInsets.symmetric(vertical: 10),
            decoration: BoxDecoration(
              color: selected ? AppColors.brandTeal : AppColors.surface,
              borderRadius: BorderRadius.circular(12),
              border: Border.all(color: selected ? AppColors.brandTeal : AppColors.inputBorder),
            ),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                Icon(icon, size: 16, color: selected ? Colors.white : AppColors.textSecondary),
                const SizedBox(width: 6),
                Text(
                  label,
                  style: TextStyle(
                    fontSize: 13,
                    fontWeight: FontWeight.w600,
                    color: selected ? Colors.white : AppColors.textSecondary,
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
        segment('Liste', Icons.view_list_outlined, !_showCalendar, () => setState(() => _showCalendar = false)),
        const SizedBox(width: 8),
        segment('Calendrier', Icons.calendar_month_outlined, _showCalendar, () => setState(() => _showCalendar = true)),
      ],
    );
  }

  Widget _buildCalendarView() {
    final dayEvents = _eventsForDay(_selectedDay)
      ..sort((a, b) => '${a['due_date']}'.compareTo('${b['due_date']}'));

    return ListView(
      padding: const EdgeInsets.fromLTRB(12, 8, 12, 16),
      children: [
        Container(
          decoration: BoxDecoration(
            color: AppColors.surface,
            borderRadius: BorderRadius.circular(16),
            boxShadow: AppColors.cardShadow(opacity: 0.05),
          ),
          padding: const EdgeInsets.symmetric(vertical: 8),
          child: TableCalendar<Map<String, dynamic>>(
            firstDay: DateTime.now().subtract(const Duration(days: 365)),
            lastDay: DateTime.now().add(const Duration(days: 365)),
            focusedDay: _focusedDay,
            selectedDayPredicate: (day) => isSameDay(_selectedDay, day),
            eventLoader: _eventsForDay,
            startingDayOfWeek: StartingDayOfWeek.monday,
            onDaySelected: (selected, focused) {
              setState(() {
                _selectedDay = selected;
                _focusedDay = focused;
              });
            },
            onPageChanged: (focused) => _focusedDay = focused,
            headerStyle: HeaderStyle(
              formatButtonVisible: false,
              titleCentered: true,
              titleTextStyle: const TextStyle(fontWeight: FontWeight.bold, fontSize: 15),
              titleTextFormatter: (date, _) => '${_monthNames[date.month - 1]} ${date.year}',
              leftChevronIcon: const Icon(Icons.chevron_left, color: AppColors.textSecondary),
              rightChevronIcon: const Icon(Icons.chevron_right, color: AppColors.textSecondary),
            ),
            daysOfWeekStyle: DaysOfWeekStyle(
              dowTextFormatter: (date, _) => _weekdayShort[date.weekday - 1],
              weekdayStyle: const TextStyle(color: AppColors.textSecondary, fontSize: 12, fontWeight: FontWeight.w600),
              weekendStyle: const TextStyle(color: AppColors.textSecondary, fontSize: 12, fontWeight: FontWeight.w600),
            ),
            calendarStyle: CalendarStyle(
              outsideDaysVisible: false,
              todayDecoration: BoxDecoration(color: AppColors.brandTeal.withAlpha(60), shape: BoxShape.circle),
              selectedDecoration: const BoxDecoration(color: AppColors.brandTeal, shape: BoxShape.circle),
              markerDecoration: const BoxDecoration(color: AppColors.secondary, shape: BoxShape.circle),
              markersMaxCount: 3,
            ),
          ),
        ),
        const SizedBox(height: 20),
        Text(
          '${_selectedDay.day.toString().padLeft(2, '0')}/${_selectedDay.month.toString().padLeft(2, '0')}/${_selectedDay.year} · ${dayEvents.length} tâche(s)',
          style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
        ),
        const SizedBox(height: 12),
        if (dayEvents.isEmpty)
          const Text('Rien de prévu ce jour-là.', style: TextStyle(color: AppColors.textSecondary, fontSize: 13))
        else
          for (final item in dayEvents) _buildTaskCard(item, _accentForDay(_selectedDay)),
      ],
    );
  }

  Widget _buildGroup(String title, List<Map<String, dynamic>> items, Color accent) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 20),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: Text('$title (${items.length})', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 15)),
          ),
          for (final item in items) _buildTaskCard(item, accent),
        ],
      ),
    );
  }

  Widget _buildTaskCard(Map<String, dynamic> item, Color accent) {
    final status = item['status'] as String?;
    final projectName = item['project_name'] as String?;
    final budgetLine = item['budget_line'] as Map<String, dynamic>?;

    return InkWell(
      onTap: item['source'] == 'activity' ? () => _showTaskDetail(item) : null,
      borderRadius: BorderRadius.circular(14),
      child: Container(
        margin: const EdgeInsets.only(bottom: 10),
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
        decoration: BoxDecoration(
          color: AppColors.surface,
          borderRadius: BorderRadius.circular(14),
          boxShadow: AppColors.cardShadow(opacity: 0.05),
          border: Border(left: BorderSide(color: accent, width: 3)),
        ),
        child: Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    item['title'] as String? ?? '',
                    style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14),
                    overflow: TextOverflow.ellipsis,
                  ),
                  const SizedBox(height: 2),
                  Text(
                    projectName != null ? '$projectName · ${_statusLabels[status] ?? status ?? ''}' : 'Tâche personnelle',
                    style: const TextStyle(color: AppColors.textSecondary, fontSize: 12),
                  ),
                  if (budgetLine != null) ...[
                    const SizedBox(height: 4),
                    Text(
                      '💰 ${budgetLine['category']} · ${budgetLine['balance']} FCFA disponible',
                      style: const TextStyle(color: AppColors.brandTeal, fontSize: 11, fontWeight: FontWeight.w600),
                      overflow: TextOverflow.ellipsis,
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(width: 8),
            Text(
              _dateLabel(item['due_date'] as String?),
              style: TextStyle(color: accent, fontSize: 12, fontWeight: FontWeight.bold),
            ),
          ],
        ),
      ),
    );
  }

  // Tapping an activity (personal tasks have no budget/expense concept, so
  // they never open this) shows what budget backs it and offers a shortcut
  // straight into a pre-filled expense submission — previously the only way
  // to submit an expense was the Finance FAB, with no link back to the
  // activity that motivated it.
  void _showTaskDetail(Map<String, dynamic> item) {
    final budgetLine = item['budget_line'] as Map<String, dynamic>?;
    showModalBottomSheet(
      context: context,
      shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(20))),
      builder: (context) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(item['title'] as String? ?? '', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16)),
              const SizedBox(height: 4),
              Text(item['project_name'] as String? ?? '', style: const TextStyle(color: AppColors.textSecondary, fontSize: 13)),
              const SizedBox(height: 16),
              if (budgetLine != null) ...[
                Container(
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(color: AppColors.background, borderRadius: BorderRadius.circular(12)),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('Budget alloué : ${budgetLine['category']}', style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13)),
                      const SizedBox(height: 4),
                      Text(
                        'Alloué : ${budgetLine['allocated']} FCFA · Disponible : ${budgetLine['balance']} FCFA',
                        style: const TextStyle(color: AppColors.textSecondary, fontSize: 12),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 16),
                SizedBox(
                  width: double.infinity,
                  child: ElevatedButton(
                    style: ElevatedButton.styleFrom(backgroundColor: AppColors.brandTeal, padding: const EdgeInsets.symmetric(vertical: 14)),
                    onPressed: () {
                      Navigator.of(context).pop();
                      Navigator.of(context).push(MaterialPageRoute(
                        builder: (_) => ExpenseSubmissionScreen(
                          initialProjectId: item['project_id'] as int?,
                          initialActivityId: item['id'] as int?,
                          initialBudgetLineId: budgetLine['id'] as int?,
                        ),
                      ));
                    },
                    child: const Text('Soumettre une dépense', style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold)),
                  ),
                ),
              ] else
                const Text(
                  "Aucun budget alloué à cette activité pour l'instant.",
                  style: TextStyle(color: AppColors.textSecondary, fontSize: 13),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
