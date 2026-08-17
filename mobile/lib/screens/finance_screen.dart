import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/services/auth_service.dart';
import '../core/services/finance_service.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';
import 'expense_submission_screen.dart';

class FinanceScreen extends StatefulWidget {
  const FinanceScreen({super.key});

  @override
  State<FinanceScreen> createState() => _FinanceScreenState();
}

class _FinanceScreenState extends State<FinanceScreen> {
  // Matches ExpensePolicy::create exactly (Frontend/app/pages/finance.vue's
  // own canSubmitExpense) — le comptable valide/rejette, il ne soumet jamais.
  static const _canSubmitRoles = [
    'coordinator',
    'se_manager',
    'super_admin',
    'field_agent',
  ];

  List<Map<String, dynamic>> _projectBudgets = [];
  List<Map<String, dynamic>> _myExpenses = [];
  String? _role;
  bool _loading = true;
  String? _error;

  bool get _canSubmitExpense => _canSubmitRoles.contains(_role);
  // "Mes dépenses" is only meaningful for field_agent — the endpoint scopes
  // results to the caller's own submissions for that role specifically (see
  // FinanceController::expenses()); for a manager it would return the whole
  // project ledger, which isn't "mine" and would be misleading to label as such.
  bool get _showMyExpenses => _role == 'field_agent';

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
      final me = await AuthService.instance.me();
      final res =
          await ApiClient.instance.get('/v1/projects') as Map<String, dynamic>;
      final projects = ((res['data'] as List?) ?? [])
          .cast<Map<String, dynamic>>();

      final summaries = await Future.wait(
        projects.map((p) async {
          try {
            final s =
                await ApiClient.instance.get(
                      '/v1/projects/${p['id']}/finance/summary',
                    )
                    as Map<String, dynamic>;
            return s['summary'] as Map<String, dynamic>?;
          } catch (_) {
            return null;
          }
        }),
      );

      final merged = <Map<String, dynamic>>[];
      for (var i = 0; i < projects.length; i++) {
        final summary = summaries[i];
        if (summary == null) continue;
        merged.add({
          'name': projects[i]['name'],
          'allocated': num.tryParse('${summary['total_budget']}') ?? 0,
          'spent': num.tryParse('${summary['total_spent']}') ?? 0,
        });
      }

      var myExpenses = <Map<String, dynamic>>[];
      if (me['role'] == 'field_agent') {
        final lists = await Future.wait(
          projects.map((p) async {
            try {
              return await FinanceService.instance.myExpenses(p['id'] as int);
            } catch (_) {
              return <Map<String, dynamic>>[];
            }
          }),
        );
        myExpenses = lists.expand((l) => l).toList();
      }

      if (!mounted) return;
      setState(() {
        _projectBudgets = merged;
        _myExpenses = myExpenses;
        _role = me['role'] as String?;
      });
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de charger les données financières.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _openSubmitExpense() async {
    final result = await Navigator.of(context).push<bool>(
      MaterialPageRoute(builder: (_) => const ExpenseSubmissionScreen()),
    );
    if (result == true) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Dépense soumise — en attente de validation.'),
          ),
        );
      }
      await _load();
    }
  }

  num get _totalAllocated =>
      _projectBudgets.fold(0, (sum, p) => sum + (p['allocated'] as num));
  num get _totalSpent =>
      _projectBudgets.fold(0, (sum, p) => sum + (p['spent'] as num));

  String _formatMoney(num value) {
    if (value == 0) return '0 FCFA';
    return '${(value / 1000000).toStringAsFixed(1)}M FCFA';
  }

  @override
  Widget build(BuildContext context) {
    final remaining = _totalAllocated - _totalSpent;

    return Scaffold(
      appBar: AppBar(
        title: const Text(
          'Finances',
          style: TextStyle(fontWeight: FontWeight.bold),
        ),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        color: AppColors.brandTeal,
        child: _loading
            ? const Center(
                child: CircularProgressIndicator(color: AppColors.brandTeal),
              )
            : SingleChildScrollView(
                physics: const AlwaysScrollableScrollPhysics(),
                padding: const EdgeInsets.all(16.0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    if (_error != null)
                      ErrorBanner(_error!)
                    else ...[
                      Container(
                        width: double.infinity,
                        padding: const EdgeInsets.all(24),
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
                                  'Solde disponible',
                                  style: TextStyle(
                                    color: Colors.white70,
                                    fontSize: 14,
                                    fontWeight: FontWeight.w600,
                                  ),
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
                              _formatMoney(remaining),
                              style: const TextStyle(
                                color: Colors.white,
                                fontSize: 28,
                                fontWeight: FontWeight.bold,
                                fontFeatures: [FontFeature.tabularFigures()],
                              ),
                            ),
                            const SizedBox(height: 16),
                            Row(
                              mainAxisAlignment: MainAxisAlignment.spaceBetween,
                              children: [
                                Flexible(
                                  child: Text(
                                    'Alloué : ${_formatMoney(_totalAllocated)}',
                                    overflow: TextOverflow.ellipsis,
                                    maxLines: 1,
                                    style: const TextStyle(
                                      color: Colors.white,
                                      fontSize: 12,
                                      fontFeatures: [
                                        FontFeature.tabularFigures(),
                                      ],
                                    ),
                                  ),
                                ),
                                const SizedBox(width: 8),
                                Flexible(
                                  child: Text(
                                    'Dépensé : ${_formatMoney(_totalSpent)}',
                                    textAlign: TextAlign.right,
                                    overflow: TextOverflow.ellipsis,
                                    maxLines: 1,
                                    style: const TextStyle(
                                      color: Colors.white,
                                      fontSize: 12,
                                      fontFeatures: [
                                        FontFeature.tabularFigures(),
                                      ],
                                    ),
                                  ),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 24),
                      const SectionHeader('Budgets par projet'),
                      if (_projectBudgets.isEmpty)
                        const EmptyState(icon: Icons.account_balance_wallet_outlined, message: 'Aucune donnée budgétaire disponible.')
                      else
                        for (final p in _projectBudgets) _buildBudgetItem(p),
                      if (_showMyExpenses) ...[
                        const SizedBox(height: 24),
                        const SectionHeader('Mes dépenses soumises'),
                        if (_myExpenses.isEmpty)
                          const EmptyState(icon: Icons.receipt_long_outlined, message: "Vous n'avez soumis aucune dépense.")
                        else
                          for (final e in _myExpenses) _buildExpenseItem(e),
                      ],
                    ],
                  ],
                ),
              ),
      ),
      floatingActionButton: _canSubmitExpense
          ? FloatingActionButton.extended(
              onPressed: _openSubmitExpense,
              backgroundColor: AppColors.brandTeal,
              icon: const Icon(Icons.add, color: Colors.white),
              label: const Text(
                'Dépense',
                style: TextStyle(
                  color: Colors.white,
                  fontWeight: FontWeight.bold,
                ),
              ),
            )
          : null,
    );
  }

  Widget _buildExpenseItem(Map<String, dynamic> e) {
    final status = e['status'] as String? ?? 'pending';
    final Color color;
    final String label;
    switch (status) {
      case 'validated':
        color = AppColors.brandTeal;
        label = 'Payée';
        break;
      case 'coordinator_approved':
        color = AppColors.secondary;
        label = 'Approuvée — en attente de paiement';
        break;
      case 'rejected':
        color = AppColors.error;
        label = 'Rejetée';
        break;
      default:
        color = AppColors.textSecondary;
        label = 'En attente d\'approbation';
    }

    return AppCard(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.all(12),
      child: Row(
        children: [
          IconChip(icon: Icons.receipt_long_outlined, color: color, size: 34, iconSize: 16),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  '${e['description'] ?? ''}',
                  style: const TextStyle(
                    fontWeight: FontWeight.w600,
                    fontSize: 13,
                  ),
                  overflow: TextOverflow.ellipsis,
                ),
                const SizedBox(height: 2),
                Text(
                  '${e['budget_line']?['category'] ?? ''} · ${e['amount']} FCFA',
                  style: const TextStyle(
                    fontSize: 11,
                    color: AppColors.textSecondary,
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          StatusPill(label: label, color: color),
        ],
      ),
    );
  }

  Widget _buildBudgetItem(Map<String, dynamic> p) {
    final allocated = p['allocated'] as num;
    final spent = p['spent'] as num;
    final overBudget = spent > allocated;
    final pct = allocated > 0
        ? (spent / allocated).clamp(0, 1).toDouble()
        : 0.0;

    return AppCard(
      margin: const EdgeInsets.only(bottom: 12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Expanded(
                child: Text(
                  p['name'] as String? ?? '',
                  style: const TextStyle(
                    fontWeight: FontWeight.bold,
                    fontSize: 14,
                  ),
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              Text(
                '${_formatMoney(spent)} / ${_formatMoney(allocated)}',
                style: TextStyle(
                  fontWeight: FontWeight.bold,
                  fontSize: 12,
                  color: overBudget ? AppColors.error : AppColors.brandTeal,
                  fontFeatures: const [FontFeature.tabularFigures()],
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          ClipRRect(
            borderRadius: BorderRadius.circular(4),
            child: LinearProgressIndicator(
              value: pct,
              backgroundColor: AppColors.background,
              color: overBudget ? AppColors.error : AppColors.brandTeal,
              minHeight: 6,
            ),
          ),
          if (overBudget) ...[
            const SizedBox(height: 6),
            const Text(
              'Dépassement budgétaire',
              style: TextStyle(
                color: AppColors.error,
                fontSize: 11,
                fontWeight: FontWeight.w600,
              ),
            ),
          ],
        ],
      ),
    );
  }
}
