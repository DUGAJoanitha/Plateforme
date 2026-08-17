import 'api_client.dart';

/// Budget lines & expense submission — mirrors Frontend/app/pages/finance.vue
/// and the backend's FinanceController. Submission is allowed for
/// coordinator/se_manager/super_admin/field_agent (see ExpensePolicy::create)
/// — validation/rejection stays accountant-only and isn't exposed here at
/// all, since this app's mobile surface is field-agent-first.
class FinanceService {
  FinanceService._();
  static final FinanceService instance = FinanceService._();

  final _client = ApiClient.instance;

  /// Budget line categories for a project (BudgetLinePolicy::viewCategories) —
  /// enough to pick which one an expense belongs to, without the fuller
  /// manager-level summary/monthly-series a field agent doesn't need.
  Future<List<Map<String, dynamic>>> listBudgetLines(int projectId) async {
    final res =
        await _client.get('/v1/projects/$projectId/finance/budgets')
            as Map<String, dynamic>;
    return ((res['data'] as List?) ?? []).cast<Map<String, dynamic>>();
  }

  /// A field agent only ever sees their own submissions here — the backend
  /// scopes the list server-side (FinanceController::expenses()).
  Future<List<Map<String, dynamic>>> myExpenses(int projectId) async {
    final res =
        await _client.get('/v1/projects/$projectId/finance/expenses')
            as Map<String, dynamic>;
    return ((res['data'] as List?) ?? []).cast<Map<String, dynamic>>();
  }

  /// Activities of a project — for the optional activity link on an expense
  /// submission (Plan §6.1), mirroring FinanceController's activity_id field.
  Future<List<Map<String, dynamic>>> listActivities(int projectId) async {
    final res =
        await _client.get('/v1/projects/$projectId/activities')
            as Map<String, dynamic>;
    return ((res['data'] as List?) ?? []).cast<Map<String, dynamic>>();
  }

  /// B/C — OCR de facture : lit la photo, renvoie {amount, vendor, date,
  /// suggested_budget_line_id, confidence} SANS rien enregistrer côté
  /// serveur — l'agent reste maître de corriger avant de soumettre
  /// réellement via submitExpense(). Retourne null en mode démo (aucune
  /// clé IA configurée) ou si la lecture échoue — jamais un montant inventé.
  Future<Map<String, dynamic>?> scanInvoice(int projectId, String photoPath) async {
    final res = await _client.postMultipart(
      '/v1/projects/$projectId/finance/invoices/extract',
      fields: const {},
      files: {'photo': [photoPath]},
    ) as Map<String, dynamic>;
    return res['data'] as Map<String, dynamic>?;
  }

  Future<Map<String, dynamic>> submitExpense({
    required int projectId,
    required int budgetLineId,
    required double amount,
    required String description,
    String? proofFilePath,
    int? activityId,
  }) async {
    final fields = <String, String>{
      'amount': '$amount',
      'description': description,
      if (activityId != null) 'activity_id': '$activityId',
    };
    final files = <String, List<String>>{
      if (proofFilePath != null) 'proof_file': [proofFilePath],
    };

    return await _client.postMultipart(
          '/v1/projects/$projectId/finance/budgets/$budgetLineId/expenses',
          fields: fields,
          files: files,
        )
        as Map<String, dynamic>;
  }
}
