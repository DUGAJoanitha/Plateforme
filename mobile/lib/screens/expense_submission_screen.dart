import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

import '../core/services/api_client.dart';
import '../core/services/finance_service.dart';
import '../core/theme/app_theme.dart';

/// "Soumettre une dépense" — mirrors Frontend/app/pages/finance.vue's own
/// submission form. Reachable from FinanceScreen's FAB for any role
/// ExpensePolicy::create allows (coordinator/se_manager/super_admin/
/// field_agent) — validation/rejection stays accountant-only and has no
/// mobile UI at all, this app's mobile surface being field-agent-first.
class ExpenseSubmissionScreen extends StatefulWidget {
  // Pre-fill when reached from a specific activity's own detail (e.g. "Mon
  // travail" → "Soumettre une dépense pour cette activité") instead of the
  // generic FAB — skips making the agent re-find the right project/budget
  // line/activity they were just looking at.
  final int? initialProjectId;
  final int? initialActivityId;
  final int? initialBudgetLineId;

  const ExpenseSubmissionScreen({
    super.key,
    this.initialProjectId,
    this.initialActivityId,
    this.initialBudgetLineId,
  });

  @override
  State<ExpenseSubmissionScreen> createState() =>
      _ExpenseSubmissionScreenState();
}

class _ExpenseSubmissionScreenState extends State<ExpenseSubmissionScreen> {
  final _picker = ImagePicker();
  final _amountController = TextEditingController();
  final _descriptionController = TextEditingController();

  List<Map<String, dynamic>> _projects = [];
  List<Map<String, dynamic>> _budgetLines = [];
  List<Map<String, dynamic>> _activities = [];
  int? _selectedProjectId;
  int? _selectedBudgetLineId;
  int? _selectedActivityId;
  String? _proofPath;
  // Tracks which picker set _proofPath — image_picker's web XFile.path is a
  // blob: URL with no real extension, so sniffing the path string can't
  // reliably tell a photo from a PDF the way it could on native.
  bool _proofIsImage = false;

  bool _loadingProjects = true;
  bool _loadingBudgetLines = false;
  bool _loadingActivities = false;
  bool _submitting = false;
  String? _error;

  // B/C — OCR de facture : lecture indicative du justificatif, jamais
  // auto-soumise — l'agent garde toujours la main pour corriger.
  bool _scanningInvoice = false;
  String? _scanNote;
  String? _scanError;

  @override
  void initState() {
    super.initState();
    _loadProjects();
  }

  @override
  void dispose() {
    _amountController.dispose();
    _descriptionController.dispose();
    super.dispose();
  }

  Future<void> _loadProjects() async {
    setState(() => _loadingProjects = true);
    try {
      final res =
          await ApiClient.instance.get('/v1/projects') as Map<String, dynamic>;
      final projects = ((res['data'] as List?) ?? [])
          .cast<Map<String, dynamic>>();
      if (!mounted) return;
      final preselected = widget.initialProjectId != null &&
              projects.any((p) => p['id'] == widget.initialProjectId)
          ? widget.initialProjectId
          : null;
      setState(() {
        _projects = projects;
        _selectedProjectId =
            preselected ?? (projects.isNotEmpty ? projects.first['id'] as int : null);
      });
      if (_selectedProjectId != null) {
        await _loadBudgetLines(_selectedProjectId!);
        await _loadActivities(_selectedProjectId!);
      }
    } catch (_) {
      if (mounted) {
        setState(() => _error = 'Impossible de charger les projets.');
      }
    } finally {
      if (mounted) setState(() => _loadingProjects = false);
    }
  }

  Future<void> _loadActivities(int projectId) async {
    setState(() {
      _loadingActivities = true;
      _activities = [];
      _selectedActivityId = -1;
    });
    try {
      final activities =
          await FinanceService.instance.listActivities(projectId);
      if (!mounted) return;
      final preselected = widget.initialActivityId != null &&
              activities.any((a) => a['id'] == widget.initialActivityId)
          ? widget.initialActivityId
          : null;
      setState(() {
        _activities = activities;
        if (preselected != null) _selectedActivityId = preselected;
      });
    } catch (_) {
      if (mounted) setState(() => _activities = []);
    } finally {
      if (mounted) setState(() => _loadingActivities = false);
    }
  }

  Future<void> _loadBudgetLines(int projectId) async {
    setState(() {
      _loadingBudgetLines = true;
      _budgetLines = [];
      _selectedBudgetLineId = null;
    });
    try {
      final lines = await FinanceService.instance.listBudgetLines(projectId);
      if (!mounted) return;
      final preselected = widget.initialBudgetLineId != null &&
              lines.any((l) => l['id'] == widget.initialBudgetLineId)
          ? widget.initialBudgetLineId
          : null;
      setState(() {
        _budgetLines = lines;
        _selectedBudgetLineId =
            preselected ?? (lines.isNotEmpty ? lines.first['id'] as int : null);
      });
    } catch (_) {
      if (mounted) setState(() => _budgetLines = []);
    } finally {
      if (mounted) setState(() => _loadingBudgetLines = false);
    }
  }

  Future<void> _pickProof(ImageSource source) async {
    try {
      final photo = await _picker.pickImage(
        source: source,
        maxWidth: 1600,
        imageQuality: 85,
      );
      if (photo != null) {
        setState(() {
          _proofPath = photo.path;
          _proofIsImage = true;
          _scanNote = null;
          _scanError = null;
        });
      }
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text("Impossible d'accéder à la caméra/galerie."),
          ),
        );
      }
    }
  }

  /// B/C — OCR de facture : lecture indicative, jamais auto-soumise —
  /// l'agent garde toujours la main pour corriger avant "Soumettre".
  Future<void> _scanInvoice() async {
    if (_proofPath == null || _selectedProjectId == null || _scanningInvoice) {
      return;
    }
    setState(() {
      _scanningInvoice = true;
      _scanNote = null;
      _scanError = null;
    });
    try {
      final extracted = await FinanceService.instance.scanInvoice(_selectedProjectId!, _proofPath!);
      if (!mounted) return;
      if (extracted == null) {
        setState(() => _scanError = 'Lecture indisponible pour cette facture — remplissez les champs manuellement.');
        return;
      }
      setState(() {
        final amount = extracted['amount'];
        if (amount != null) _amountController.text = '$amount';
        final vendor = extracted['vendor'] as String?;
        if (vendor != null && vendor.isNotEmpty && _descriptionController.text.trim().isEmpty) {
          _descriptionController.text = vendor;
        }
        final suggestedLineId = extracted['suggested_budget_line_id'];
        if (suggestedLineId is int && _budgetLines.any((b) => b['id'] == suggestedLineId)) {
          _selectedBudgetLineId = suggestedLineId;
        }
        _scanNote = 'Facture lue : ${extracted['amount']} FCFA'
            '${vendor != null && vendor.isNotEmpty ? ' — $vendor' : ''} — vérifiez avant de soumettre.';
      });
    } on ApiException catch (e) {
      if (mounted) setState(() => _scanError = e.message);
    } catch (_) {
      if (mounted) setState(() => _scanError = 'Impossible de lire cette facture.');
    } finally {
      if (mounted) setState(() => _scanningInvoice = false);
    }
  }

  /// Plan §8.1 — joindre un document (PDF) comme justificatif, en plus du
  /// flux photo existant. proof_file côté backend accepte déjà
  /// mimes:pdf,jpg,png,xlsx, donc aucun changement d'API n'est requis.
  Future<void> _pickProofDocument() async {
    try {
      final result = await FilePicker.pickFiles(
        type: FileType.custom,
        allowedExtensions: ['pdf'],
      );
      if (result != null && result.files.isNotEmpty && result.files.first.path != null) {
        setState(() {
          _proofPath = result.files.first.path;
          _proofIsImage = false;
          _scanNote = null;
          _scanError = null;
        });
      }
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text("Impossible de joindre le document."),
          ),
        );
      }
    }
  }

  Future<void> _submit() async {
    if (_submitting) return;

    final amount = double.tryParse(_amountController.text.replaceAll(',', '.'));
    if (_selectedProjectId == null || _selectedBudgetLineId == null) {
      setState(
        () => _error = 'Sélectionnez un projet et une ligne budgétaire.',
      );
      return;
    }
    if (amount == null || amount <= 0) {
      setState(() => _error = 'Indiquez un montant valide.');
      return;
    }
    if (_descriptionController.text.trim().isEmpty) {
      setState(() => _error = 'Décrivez la dépense.');
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      await FinanceService.instance.submitExpense(
        projectId: _selectedProjectId!,
        budgetLineId: _selectedBudgetLineId!,
        amount: amount,
        description: _descriptionController.text.trim(),
        proofFilePath: _proofPath,
        activityId: _selectedActivityId == null || _selectedActivityId == -1
            ? null
            : _selectedActivityId,
      );
      if (!mounted) return;
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(
        () => _error = "Impossible d'envoyer cette dépense — réessayez.",
      );
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text(
          'Nouvelle dépense',
          style: TextStyle(fontWeight: FontWeight.bold),
        ),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
      ),
      body: _loadingProjects
          ? const Center(
              child: CircularProgressIndicator(color: AppColors.brandTeal),
            )
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                if (_error != null)
                  Container(
                    margin: const EdgeInsets.only(bottom: 16),
                    padding: const EdgeInsets.all(16),
                    decoration: BoxDecoration(
                      color: AppColors.errorContainer,
                      borderRadius: BorderRadius.circular(16),
                    ),
                    child: Text(
                      _error!,
                      style: const TextStyle(color: AppColors.error),
                    ),
                  ),
                const Text(
                  'Projet',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                ),
                const SizedBox(height: 8),
                if (_projects.isEmpty)
                  const Text(
                    'Aucun projet disponible.',
                    style: TextStyle(color: AppColors.textSecondary),
                  )
                else
                  DropdownButtonFormField<int>(
                    initialValue: _selectedProjectId,
                    decoration: InputDecoration(
                      border: OutlineInputBorder(
                        borderRadius: BorderRadius.circular(12),
                      ),
                      filled: true,
                      fillColor: AppColors.surface,
                    ),
                    items: _projects
                        .map(
                          (p) => DropdownMenuItem(
                            value: p['id'] as int,
                            child: Text(p['name'] as String),
                          ),
                        )
                        .toList(),
                    onChanged: (id) {
                      if (id == null) return;
                      setState(() => _selectedProjectId = id);
                      _loadBudgetLines(id);
                      _loadActivities(id);
                    },
                  ),
                const SizedBox(height: 20),
                const Text(
                  'Ligne budgétaire',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                ),
                const SizedBox(height: 8),
                if (_loadingBudgetLines)
                  const Center(
                    child: CircularProgressIndicator(
                      color: AppColors.brandTeal,
                    ),
                  )
                else if (_budgetLines.isEmpty)
                  const Text(
                    'Aucune ligne budgétaire pour ce projet.',
                    style: TextStyle(color: AppColors.textSecondary),
                  )
                else
                  DropdownButtonFormField<int>(
                    initialValue: _selectedBudgetLineId,
                    decoration: InputDecoration(
                      border: OutlineInputBorder(
                        borderRadius: BorderRadius.circular(12),
                      ),
                      filled: true,
                      fillColor: AppColors.surface,
                    ),
                    items: _budgetLines
                        .map(
                          (b) => DropdownMenuItem(
                            value: b['id'] as int,
                            child: Text(
                              '${b['category']} · ${b['balance']} FCFA disponible',
                            ),
                          ),
                        )
                        .toList(),
                    onChanged: (id) =>
                        setState(() => _selectedBudgetLineId = id),
                  ),
                const SizedBox(height: 20),
                const Text(
                  'Activité liée (optionnel)',
                  style:
                      TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                ),
                const SizedBox(height: 8),
                if (_loadingActivities)
                  const Center(
                    child: CircularProgressIndicator(
                      color: AppColors.brandTeal,
                    ),
                  )
                else if (_activities.isEmpty)
                  const Text(
                    'Aucune activité pour ce projet.',
                    style: TextStyle(color: AppColors.textSecondary),
                  )
                else
                  DropdownButtonFormField<int>(
                    initialValue: _selectedActivityId,
                    decoration: InputDecoration(
                      border: OutlineInputBorder(
                        borderRadius: BorderRadius.circular(12),
                      ),
                      filled: true,
                      fillColor: AppColors.surface,
                    ),
                    items: [
                      const DropdownMenuItem<int>(
                        value: -1,
                        child: Text('Aucune activité'),
                      ),
                      ..._activities.map(
                        (a) => DropdownMenuItem<int>(
                          value: a['id'] as int,
                          child: Text(
                            a['name'] as String,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                      ),
                    ],
                    onChanged: (id) =>
                        setState(() => _selectedActivityId = id),
                  ),
                const SizedBox(height: 20),
                const Text(
                  'Montant (FCFA)',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                ),
                const SizedBox(height: 8),
                TextField(
                  controller: _amountController,
                  keyboardType: const TextInputType.numberWithOptions(
                    decimal: true,
                  ),
                  decoration: InputDecoration(
                    border: OutlineInputBorder(
                      borderRadius: BorderRadius.circular(12),
                    ),
                    filled: true,
                    fillColor: AppColors.surface,
                    hintText: 'ex: 15000',
                  ),
                ),
                const SizedBox(height: 20),
                const Text(
                  'Description',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                ),
                const SizedBox(height: 8),
                TextField(
                  controller: _descriptionController,
                  maxLines: 3,
                  decoration: InputDecoration(
                    border: OutlineInputBorder(
                      borderRadius: BorderRadius.circular(12),
                    ),
                    filled: true,
                    fillColor: AppColors.surface,
                    hintText: 'ex: Transport vers le site de collecte',
                  ),
                ),
                const SizedBox(height: 20),
                const Text(
                  'Justificatif (optionnel)',
                  style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                ),
                const SizedBox(height: 8),
                if (_proofPath != null)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 8),
                    child: Row(
                      children: [
                        Expanded(
                          child: Text(
                            _proofPath!.split('/').last,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(
                              fontSize: 12,
                              color: AppColors.textSecondary,
                            ),
                          ),
                        ),
                        IconButton(
                          icon: const Icon(Icons.close, size: 18),
                          onPressed: () => setState(() {
                            _proofPath = null;
                            _scanNote = null;
                            _scanError = null;
                          }),
                        ),
                      ],
                    ),
                  ),
                Row(
                  children: [
                    Expanded(
                      child: OutlinedButton.icon(
                        onPressed: () => _pickProof(ImageSource.camera),
                        icon: const Icon(Icons.camera_alt_outlined, size: 18),
                        label: const Text('Photo'),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: OutlinedButton.icon(
                        onPressed: () => _pickProof(ImageSource.gallery),
                        icon: const Icon(
                          Icons.photo_library_outlined,
                          size: 18,
                        ),
                        label: const Text('Galerie'),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 8),
                Align(
                  alignment: Alignment.centerLeft,
                  child: OutlinedButton.icon(
                    onPressed: _pickProofDocument,
                    icon: const Icon(Icons.picture_as_pdf_outlined, size: 18),
                    label: const Text('Joindre un document (PDF)'),
                  ),
                ),
                // B/C — OCR : uniquement pour une photo (le backend ne lit
                // que jpg/jpeg/png, jamais un PDF).
                if (_proofPath != null && _proofIsImage) ...[
                  const SizedBox(height: 8),
                  Align(
                    alignment: Alignment.centerLeft,
                    child: OutlinedButton.icon(
                      onPressed: _scanningInvoice ? null : _scanInvoice,
                      icon: const Icon(Icons.document_scanner_outlined, size: 18),
                      label: Text(_scanningInvoice ? 'Lecture...' : 'Scanner la facture'),
                    ),
                  ),
                ],
                if (_scanNote != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 6),
                    child: Text(_scanNote!, style: const TextStyle(fontSize: 12, color: Colors.green)),
                  ),
                if (_scanError != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 6),
                    child: Text(_scanError!, style: const TextStyle(fontSize: 12, color: AppColors.error)),
                  ),
                const SizedBox(height: 28),
                SizedBox(
                  width: double.infinity,
                  child: ElevatedButton(
                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.brandTeal,
                      padding: const EdgeInsets.symmetric(vertical: 16),
                    ),
                    onPressed: _submitting ? null : _submit,
                    child: Text(
                      _submitting ? 'Envoi...' : 'Soumettre la dépense',
                      style: const TextStyle(
                        color: Colors.white,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ),
                ),
              ],
            ),
    );
  }
}
