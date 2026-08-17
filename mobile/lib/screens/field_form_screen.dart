import 'dart:convert';
import 'dart:io';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:geolocator/geolocator.dart';
import 'package:image_picker/image_picker.dart';
import 'package:signature/signature.dart';
import 'package:uuid/uuid.dart';

import '../core/services/api_client.dart';
import '../core/services/field_queue_service.dart';
import '../core/services/field_service.dart';
import '../core/theme/app_theme.dart';

/// Dynamic form filler for a single field form's schema_json.fields, with
/// GPS auto-capture and photo evidence — the flagship mobile feature for the
/// field-agent role. Submits live when possible, otherwise queues locally
/// (see FieldQueueService) so the agent can keep collecting offline.
class FieldFormScreen extends StatefulWidget {
  final int projectId;
  final Map<String, dynamic> form;
  final int activityId;
  final String activityName;

  const FieldFormScreen({
    super.key,
    required this.projectId,
    required this.form,
    required this.activityId,
    required this.activityName,
  });

  @override
  State<FieldFormScreen> createState() => _FieldFormScreenState();
}

class _FieldFormScreenState extends State<FieldFormScreen> {
  late final List<Map<String, dynamic>> _fields;
  final Map<String, dynamic> _answers = {};
  final List<String> _photoPaths = [];
  final List<String> _documentPaths = [];
  final _picker = ImagePicker();
  final _signatureController = SignatureController(penStrokeWidth: 3, penColor: Colors.black, exportBackgroundColor: Colors.white);

  double? _gpsLat;
  double? _gpsLng;
  bool _locating = false;
  String? _locationError;
  bool _submitting = false;
  String? _error;

  bool get _requiresPhoto => widget.form['requires_photo'] == true;
  bool get _requiresGps => widget.form['requires_gps'] == true;
  bool get _requiresSignature => widget.form['requires_signature'] == true;

  @override
  void initState() {
    super.initState();
    // schema_json normally arrives already decoded (FieldForm's Eloquent
    // 'json' cast makes it a genuine nested object in the API response), but
    // parse it defensively if it ever shows up pre-stringified instead of
    // silently dropping every field.
    final schema = widget.form['schema_json'];
    final schemaMap = schema is String
        ? (jsonDecode(schema) as Map<String, dynamic>? ?? {})
        : (schema as Map<String, dynamic>? ?? {});
    _fields = ((schemaMap['fields'] as List?) ?? []).cast<Map<String, dynamic>>();
    _captureLocation();
  }

  @override
  void dispose() {
    _signatureController.dispose();
    super.dispose();
  }

  /// Exports the signature pad to a "path" ApiClient.postMultipart can send
  /// the same way as photos. Directory.systemTemp is part of dart:io and
  /// throws on web, so that branch goes through XFile.fromData instead —
  /// its .path is a blob: URL there, which postMultipart's web branch
  /// already knows how to turn back into bytes via XFile.readAsBytes().
  /// Native keeps a real temp file: the offline queue (FieldQueueService)
  /// persists this path and re-reads it from disk later, which a blob URL
  /// couldn't survive.
  Future<String?> _exportSignature() async {
    if (_signatureController.isEmpty) return null;
    final bytes = await _signatureController.toPngBytes();
    if (bytes == null) return null;

    if (kIsWeb) {
      return XFile.fromData(bytes, mimeType: 'image/png', name: 'signature.png').path;
    }

    final file = File('${Directory.systemTemp.path}/signature_${DateTime.now().millisecondsSinceEpoch}.png');
    await file.writeAsBytes(bytes);
    return file.path;
  }

  Future<void> _captureLocation() async {
    setState(() {
      _locating = true;
      _locationError = null;
    });

    try {
      if (!await Geolocator.isLocationServiceEnabled()) {
        throw Exception('Le service de localisation est désactivé.');
      }
      var permission = await Geolocator.checkPermission();
      if (permission == LocationPermission.denied) {
        permission = await Geolocator.requestPermission();
      }
      if (permission == LocationPermission.denied || permission == LocationPermission.deniedForever) {
        throw Exception('Permission de localisation refusée.');
      }

      final position = await Geolocator.getCurrentPosition();
      if (!mounted) return;
      setState(() {
        _gpsLat = position.latitude;
        _gpsLng = position.longitude;
      });
    } catch (e) {
      if (mounted) setState(() => _locationError = 'Position indisponible : ${e.toString().replaceFirst('Exception: ', '')}');
    } finally {
      if (mounted) setState(() => _locating = false);
    }
  }

  Future<void> _addPhoto(ImageSource source) async {
    try {
      final photo = await _picker.pickImage(source: source, maxWidth: 1600, imageQuality: 85);
      if (photo != null) setState(() => _photoPaths.add(photo.path));
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text("Impossible d'accéder à la caméra/galerie.")));
      }
    }
  }

  /// Plan §8.1 — joindre un document (PDF) en plus des photos, sans modifier
  /// le flux photo existant. Le chemin est envoyé via le champ multipart
  /// photos[] (le backend accepte désormais pdf aux côtés des images).
  Future<void> _addDocument() async {
    try {
      final result = await FilePicker.pickFiles(
        type: FileType.custom,
        allowedExtensions: ['pdf'],
        allowMultiple: true,
      );
      if (result != null) {
        setState(() {
          for (final file in result.files) {
            if (file.path != null) _documentPaths.add(file.path!);
          }
        });
      }
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text("Impossible de joindre le document.")));
      }
    }
  }

  Future<void> _submit() async {
    if (_submitting) return;

    final missing = _fields.where((f) => f['required'] == true && (_answers[f['name']] == null || '${_answers[f['name']]}'.isEmpty));
    if (missing.isNotEmpty) {
      setState(() => _error = 'Veuillez remplir tous les champs obligatoires.');
      return;
    }
    if (_requiresPhoto && _photoPaths.isEmpty) {
      setState(() => _error = 'Ce formulaire exige au moins une photo.');
      return;
    }
    if (_requiresGps && (_gpsLat == null || _gpsLng == null)) {
      setState(() => _error = 'Ce formulaire exige une position GPS.');
      return;
    }
    if (_requiresSignature && _signatureController.isEmpty) {
      setState(() => _error = 'Ce formulaire exige une signature.');
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    final capturedAt = DateTime.now();
    final signaturePath = _requiresSignature ? await _exportSignature() : null;

    try {
      await FieldService.instance.submit(
        projectId: widget.projectId,
        formId: widget.form['id'] as int,
        activityId: widget.activityId,
        dataJson: _answers,
        gpsLat: _gpsLat,
        gpsLng: _gpsLng,
        capturedAt: capturedAt,
        photoPaths: _photoPaths,
        documentPaths: _documentPaths,
        signaturePath: signaturePath,
      );
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Collecte envoyée avec succès.')));
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      // Likely a connectivity failure (not a rejection from the server) — queue locally.
      await FieldQueueService.instance.add(QueuedSubmission(
        localId: const Uuid().v4(),
        projectId: widget.projectId,
        formId: widget.form['id'] as int,
        activityId: widget.activityId,
        dataJson: _answers,
        gpsLat: _gpsLat,
        gpsLng: _gpsLng,
        photoPaths: _photoPaths,
        documentPaths: _documentPaths,
        signaturePath: signaturePath,
        formName: widget.form['name'] as String? ?? '',
        createdAt: capturedAt,
      ));
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Pas de connexion : collecte enregistrée localement, elle sera envoyée plus tard.')),
      );
      Navigator.of(context).pop(true);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.form['name'] as String? ?? 'Collecte', style: const TextStyle(fontWeight: FontWeight.bold)),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
        bottom: PreferredSize(
          preferredSize: const Size.fromHeight(28),
          child: Padding(
            padding: const EdgeInsets.only(left: 16, right: 16, bottom: 8),
            child: Align(
              alignment: Alignment.centerLeft,
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  const Icon(Icons.link, size: 14, color: AppColors.brandTeal),
                  const SizedBox(width: 4),
                  Flexible(
                    child: Text(
                      'Lié à : ${widget.activityName}',
                      style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: AppColors.brandTeal),
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
      body: SingleChildScrollView(
        padding: const EdgeInsets.all(16.0),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (_error != null) ...[
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(color: AppColors.errorContainer, borderRadius: BorderRadius.circular(12)),
                child: Text(_error!, style: const TextStyle(color: AppColors.error, fontSize: 13)),
              ),
              const SizedBox(height: 16),
            ],
            _buildLocationCard(),
            const SizedBox(height: 20),
            if (_fields.isEmpty)
              const Text('Ce formulaire ne contient aucun champ.', style: TextStyle(color: AppColors.textSecondary))
            else
              for (final field in _fields) ...[_buildField(field), const SizedBox(height: 16)],
            _buildPhotosSection(),
            if (_requiresSignature) ...[const SizedBox(height: 20), _buildSignatureSection()],
            const SizedBox(height: 24),
            SizedBox(
              width: double.infinity,
              child: ElevatedButton(
                onPressed: _submitting ? null : _submit,
                child: _submitting
                    ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                    : const Text('Envoyer la collecte'),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildLocationCard() {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(color: AppColors.surface, borderRadius: BorderRadius.circular(16), border: Border.all(color: AppColors.outline, width: 0.5)),
      child: Row(
        children: [
          const Icon(Icons.location_on_outlined, color: AppColors.brandTeal),
          const SizedBox(width: 12),
          Expanded(
            child: _locating
                ? const Text('Localisation en cours...', style: TextStyle(color: AppColors.textSecondary, fontSize: 13))
                : _locationError != null
                    ? Text(_locationError!, style: const TextStyle(color: AppColors.error, fontSize: 13))
                    : Text(
                        _gpsLat != null ? '${_gpsLat!.toStringAsFixed(5)}, ${_gpsLng!.toStringAsFixed(5)}' : 'Position non capturée',
                        style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600),
                      ),
          ),
          IconButton(icon: const Icon(Icons.refresh, color: AppColors.textSecondary), onPressed: _locating ? null : _captureLocation),
        ],
      ),
    );
  }

  Widget _buildPhotosSection() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const Text('Photos', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
        const SizedBox(height: 8),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            for (final path in _photoPaths)
              Stack(
                children: [
                  ClipRRect(
                    borderRadius: BorderRadius.circular(12),
                    // image_picker returns a blob: URL for XFile.path on web —
                    // dart:io's File (and therefore Image.file) can't read
                    // that, but Image.network loads it fine since it's a
                    // real, fetchable URL in that context.
                    child: kIsWeb
                        ? Image.network(path, width: 80, height: 80, fit: BoxFit.cover)
                        : Image.file(File(path), width: 80, height: 80, fit: BoxFit.cover),
                  ),
                  Positioned(
                    top: 2,
                    right: 2,
                    child: GestureDetector(
                      onTap: () => setState(() => _photoPaths.remove(path)),
                      child: Container(
                        padding: const EdgeInsets.all(2),
                        decoration: const BoxDecoration(color: Colors.black54, shape: BoxShape.circle),
                        child: const Icon(Icons.close, size: 14, color: Colors.white),
                      ),
                    ),
                  ),
                ],
              ),
            InkWell(
              onTap: () => _showPhotoSourceSheet(),
              borderRadius: BorderRadius.circular(12),
              child: Container(
                width: 80,
                height: 80,
                decoration: BoxDecoration(
                  color: AppColors.background,
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: AppColors.outline),
                ),
                child: const Icon(Icons.add_a_photo_outlined, color: AppColors.textSecondary),
              ),
            ),
          ],
        ),
        // Plan §8.1 — documents (PDF) en complément des photos.
        if (_documentPaths.isNotEmpty) ...[
          const SizedBox(height: 12),
          for (final path in _documentPaths)
            Container(
              margin: const EdgeInsets.only(bottom: 6),
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
              decoration: BoxDecoration(
                color: AppColors.background,
                borderRadius: BorderRadius.circular(10),
                border: Border.all(color: AppColors.outline),
              ),
              child: Row(
                children: [
                  const Icon(Icons.picture_as_pdf_outlined, size: 18, color: AppColors.brandTeal),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      path.replaceAll('\\', '/').split('/').last,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontSize: 12, color: AppColors.textPrimary),
                    ),
                  ),
                  GestureDetector(
                    onTap: () => setState(() => _documentPaths.remove(path)),
                    child: const Icon(Icons.close, size: 16, color: AppColors.textSecondary),
                  ),
                ],
              ),
            ),
        ],
        const SizedBox(height: 8),
        Align(
          alignment: Alignment.centerLeft,
          child: OutlinedButton.icon(
            onPressed: _addDocument,
            icon: const Icon(Icons.attach_file_outlined, size: 18),
            label: const Text('Joindre un document (PDF)'),
          ),
        ),
      ],
    );
  }

  Widget _buildSignatureSection() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            const Text('Signature', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
            TextButton(
              onPressed: () => setState(() => _signatureController.clear()),
              child: const Text('Effacer'),
            ),
          ],
        ),
        Container(
          height: 160,
          decoration: BoxDecoration(
            color: AppColors.inputBackground,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: AppColors.inputBorder),
          ),
          child: Signature(controller: _signatureController, backgroundColor: Colors.transparent),
        ),
      ],
    );
  }

  void _showPhotoSourceSheet() {
    showModalBottomSheet(
      context: context,
      builder: (context) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            ListTile(
              leading: const Icon(Icons.camera_alt_outlined),
              title: const Text('Prendre une photo'),
              onTap: () {
                Navigator.pop(context);
                _addPhoto(ImageSource.camera);
              },
            ),
            ListTile(
              leading: const Icon(Icons.photo_library_outlined),
              title: const Text('Choisir depuis la galerie'),
              onTap: () {
                Navigator.pop(context);
                _addPhoto(ImageSource.gallery);
              },
            ),
          ],
        ),
      ),
    );
  }

  InputDecoration _fieldDecoration() => InputDecoration(
        filled: true,
        fillColor: AppColors.inputBackground,
        contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(12), borderSide: const BorderSide(color: AppColors.inputBorder)),
        enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(12), borderSide: const BorderSide(color: AppColors.inputBorder)),
        focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(12), borderSide: const BorderSide(color: AppColors.brandTeal, width: 1.4)),
      );

  Widget _fieldLabel(String label) => Padding(
        padding: const EdgeInsets.only(bottom: 6),
        child: Text(label, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: AppColors.textPrimary)),
      );

  Widget _buildField(Map<String, dynamic> field) {
    final name = field['name'] as String;
    final label = field['label'] as String? ?? name;
    final type = field['type'] as String? ?? 'text';

    switch (type) {
      case 'number':
        return Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            _fieldLabel(label),
            TextFormField(
              keyboardType: TextInputType.number,
              style: const TextStyle(fontSize: 14, color: AppColors.textPrimary),
              decoration: _fieldDecoration(),
              onChanged: (v) => _answers[name] = num.tryParse(v),
            ),
          ],
        );
      case 'boolean':
        return StatefulBuilder(
          builder: (context, setFieldState) => Container(
            padding: const EdgeInsets.symmetric(horizontal: 4),
            decoration: BoxDecoration(color: AppColors.inputBackground, borderRadius: BorderRadius.circular(12), border: Border.all(color: AppColors.inputBorder)),
            child: SwitchListTile(
              contentPadding: const EdgeInsets.symmetric(horizontal: 10),
              title: Text(label, style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: AppColors.textPrimary)),
              value: _answers[name] == true,
              activeThumbColor: AppColors.brandTeal,
              onChanged: (v) => setFieldState(() => _answers[name] = v),
            ),
          ),
        );
      case 'select':
        final options = ((field['options'] as List?) ?? []).cast<String>();
        return StatefulBuilder(
          builder: (context, setFieldState) => Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              _fieldLabel(label),
              DropdownButtonFormField<String>(
                initialValue: _answers[name] as String?,
                decoration: _fieldDecoration(),
                items: options.map((o) => DropdownMenuItem(value: o, child: Text(o, style: const TextStyle(fontSize: 14)))).toList(),
                onChanged: (v) => setFieldState(() => _answers[name] = v),
              ),
            ],
          ),
        );
      case 'date':
        return StatefulBuilder(
          builder: (context, setFieldState) => Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              _fieldLabel(label),
              InkWell(
                borderRadius: BorderRadius.circular(12),
                onTap: () async {
                  final picked = await showDatePicker(
                    context: context,
                    initialDate: DateTime.now(),
                    firstDate: DateTime(2020),
                    lastDate: DateTime(2100),
                  );
                  if (picked != null) setFieldState(() => _answers[name] = picked.toIso8601String().split('T').first);
                },
                child: InputDecorator(
                  decoration: _fieldDecoration(),
                  child: Text(_answers[name] as String? ?? 'Choisir une date', style: const TextStyle(fontSize: 14, color: AppColors.textPrimary)),
                ),
              ),
            ],
          ),
        );
      default:
        return Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            _fieldLabel(label),
            TextFormField(
              style: const TextStyle(fontSize: 14, color: AppColors.textPrimary),
              decoration: _fieldDecoration(),
              onChanged: (v) => _answers[name] = v,
            ),
          ],
        );
    }
  }
}
