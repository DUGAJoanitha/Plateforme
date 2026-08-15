import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';

import '../services/api_client.dart';
import '../services/field_service.dart';
import '../theme/app_theme.dart';
import 'app_ui.dart';

/// Full-detail bottom sheet for one field submission — answers, photos,
/// signature, GPS. Shared by the manager review screen (FieldReviewScreen,
/// [canReview]: true → Valider/Rejeter shown for a pending submission) and
/// the field agent's own "view what I submitted" flow from the dashboard
/// ([canReview]: false → read-only, just the status badge).
class SubmissionDetailSheet extends StatefulWidget {
  final int projectId;
  final int submissionId;
  final bool canReview;

  const SubmissionDetailSheet({
    super.key,
    required this.projectId,
    required this.submissionId,
    this.canReview = true,
  });

  @override
  State<SubmissionDetailSheet> createState() => _SubmissionDetailSheetState();
}

class _SubmissionDetailSheetState extends State<SubmissionDetailSheet> {
  static const _statusMeta = {
    'pending': ('En attente', AppColors.textSecondary),
    'synced': ('Synchronisée', AppColors.brandTeal),
    'validated': ('Validée', Color(0xFF2E7D32)),
    'rejected': ('Rejetée', AppColors.error),
    'flagged_fraud': ('Suspicion de fraude', AppColors.error),
  };

  Map<String, dynamic>? _submission;
  bool _loading = true;
  bool _acting = false;
  String? _error;
  // Several OSM raster tiles failing in a row (network unreachable, tile
  // server rejecting the request) is a much stronger signal than a single
  // bad tile — fall back to a plain "unavailable" panel instead of leaving
  // the map stuck half-blank with only the marker/attribution floating on
  // empty gray.
  int _tileErrors = 0;
  bool _mapUnavailable = false;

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
      final data = await FieldService.instance.getSubmission(widget.projectId, widget.submissionId);
      if (!mounted) return;
      setState(() => _submission = data);
    } catch (_) {
      if (mounted) setState(() => _error = 'Impossible de charger le détail de cette soumission.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  List<MapEntry<String, dynamic>> get _answers {
    final sub = _submission;
    if (sub == null) return [];
    var data = sub['data_json'];
    if (data is String) {
      try {
        data = jsonDecode(data);
      } catch (_) {
        data = <String, dynamic>{};
      }
    }
    final map = (data is Map ? data : <String, dynamic>{}).cast<String, dynamic>();

    List schemaFields = const [];
    var schema = sub['form']?['schema_json'];
    if (schema is String) {
      try {
        schema = jsonDecode(schema);
      } catch (_) {
        schema = null;
      }
    }
    if (schema is Map && schema['fields'] is List) schemaFields = schema['fields'] as List;

    return map.entries.map((e) {
      Map? field;
      for (final f in schemaFields) {
        if (f is Map && f['name'] == e.key) {
          field = f;
          break;
        }
      }
      final label = field?['label'] as String? ?? e.key;
      final value = e.value == true ? 'Oui' : e.value == false ? 'Non' : (e.value?.toString() ?? '—');
      return MapEntry(label, value);
    }).toList();
  }

  Future<void> _validate() async {
    setState(() => _acting = true);
    try {
      await FieldService.instance.validateSubmission(widget.projectId, widget.submissionId);
      if (mounted) Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } catch (_) {
      if (mounted) setState(() => _error = 'Impossible de valider cette soumission.');
    } finally {
      if (mounted) setState(() => _acting = false);
    }
  }

  Future<void> _reject() async {
    final reason = await showDialog<String>(
      context: context,
      builder: (context) {
        final controller = TextEditingController();
        return AlertDialog(
          title: const Text('Motif du rejet'),
          content: TextField(controller: controller, autofocus: true, maxLines: 3, decoration: const InputDecoration(hintText: 'Expliquez pourquoi cette soumission est rejetée')),
          actions: [
            TextButton(onPressed: () => Navigator.of(context).pop(), child: const Text('Annuler')),
            TextButton(onPressed: () => Navigator.of(context).pop(controller.text.trim()), child: const Text('Confirmer')),
          ],
        );
      },
    );
    if (reason == null || reason.isEmpty) return;

    setState(() => _acting = true);
    try {
      await FieldService.instance.rejectSubmission(widget.projectId, widget.submissionId, reason);
      if (mounted) Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } catch (_) {
      if (mounted) setState(() => _error = 'Impossible de rejeter cette soumission.');
    } finally {
      if (mounted) setState(() => _acting = false);
    }
  }

  double? _asDouble(dynamic value) {
    if (value == null) return null;
    if (value is double) return value;
    if (value is num) return value.toDouble();
    return double.tryParse(value.toString());
  }

  @override
  Widget build(BuildContext context) {
    final sub = _submission;
    final photoUrls = ((sub?['photo_urls'] as List?) ?? []).cast<String>();
    final signatureUrl = sub?['signature_display_url'] as String?;
    final signatureVerified = sub?['signature_verified'] as bool?;
    final gpsLat = _asDouble(sub?['gps_lat']);
    final gpsLng = _asDouble(sub?['gps_lng']);
    final status = sub?['status'] as String?;
    var statusMeta = _statusMeta[status] ?? (status ?? '', AppColors.textSecondary);
    // Shared between the agent's own "what I submitted" view (canReview:
    // false) and the manager's review queue (canReview: true) — 'pending'
    // means opposite things to each: to the manager it's genuinely awaiting
    // their action ("En attente"); to the agent who already sent it, it
    // reads as "Soumis" (submitted), not stuck waiting.
    if (status == 'pending' && !widget.canReview) {
      statusMeta = ('Soumis', statusMeta.$2);
    }

    return DraggableScrollableSheet(
      initialChildSize: 0.85,
      maxChildSize: 0.95,
      minChildSize: 0.5,
      expand: false,
      builder: (context, scrollController) => Container(
        decoration: const BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
        ),
        child: _loading
            ? const Center(child: CircularProgressIndicator(color: AppColors.brandTeal))
            : sub == null
                ? Center(child: Text(_error ?? 'Soumission introuvable.', style: const TextStyle(color: AppColors.error)))
                : ListView(
                    controller: scrollController,
                    padding: const EdgeInsets.all(20),
                    children: [
                      Center(
                        child: Container(
                          width: 40,
                          height: 4,
                          margin: const EdgeInsets.only(bottom: 16),
                          decoration: BoxDecoration(color: AppColors.outline, borderRadius: BorderRadius.circular(2)),
                        ),
                      ),
                      Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(sub['agent']?['name'] as String? ?? 'Agent inconnu', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16)),
                                const SizedBox(height: 2),
                                Text(
                                  '${sub['form']?['name'] ?? 'Formulaire'} · ${sub['activity']?['name'] ?? 'Aucune activité liée'}',
                                  style: const TextStyle(color: AppColors.textSecondary, fontSize: 12),
                                ),
                              ],
                            ),
                          ),
                          const SizedBox(width: 8),
                          StatusPill(label: statusMeta.$1, color: statusMeta.$2),
                        ],
                      ),
                      const SizedBox(height: 20),

                      const Text('Réponses', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                      const SizedBox(height: 8),
                      if (_answers.isEmpty)
                        const Text('Aucune réponse enregistrée.', style: TextStyle(color: AppColors.textSecondary, fontSize: 12))
                      else
                        for (final a in _answers)
                          Padding(
                            padding: const EdgeInsets.symmetric(vertical: 4),
                            child: Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Expanded(child: Text(a.key, style: const TextStyle(color: AppColors.textSecondary, fontSize: 12))),
                                const SizedBox(width: 12),
                                Flexible(child: Text('${a.value}', textAlign: TextAlign.right, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 12))),
                              ],
                            ),
                          ),
                      const SizedBox(height: 20),

                      Text('Photos (${photoUrls.length})', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                      const SizedBox(height: 8),
                      if (photoUrls.isEmpty)
                        const Text('Aucune photo soumise.', style: TextStyle(color: AppColors.textSecondary, fontSize: 12))
                      else
                        Wrap(
                          spacing: 8,
                          runSpacing: 8,
                          children: [
                            for (final url in photoUrls)
                              ClipRRect(
                                borderRadius: BorderRadius.circular(12),
                                child: GestureDetector(
                                  onTap: () => _openFullscreenPhoto(context, url),
                                  child: Image.network(url, width: 90, height: 90, fit: BoxFit.cover),
                                ),
                              ),
                          ],
                        ),
                      const SizedBox(height: 20),

                      if (signatureUrl != null) ...[
                        Row(
                          children: [
                            const Text('Signature', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                            const SizedBox(width: 6),
                            if (signatureVerified == true)
                              const Text('✓ intégrité vérifiée', style: TextStyle(color: Color(0xFF2E7D32), fontSize: 10, fontWeight: FontWeight.w600)),
                            if (signatureVerified == false)
                              const Text('⚠ fichier modifié depuis la signature', style: TextStyle(color: AppColors.error, fontSize: 10, fontWeight: FontWeight.w600)),
                          ],
                        ),
                        const SizedBox(height: 8),
                        Container(
                          height: 70,
                          decoration: BoxDecoration(border: Border.all(color: AppColors.outline), borderRadius: BorderRadius.circular(12)),
                          child: Image.network(signatureUrl, fit: BoxFit.contain),
                        ),
                        const SizedBox(height: 20),
                      ],

                      const Text('Position GPS déclarée', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                      const SizedBox(height: 6),
                      if (gpsLat != null && gpsLng != null) ...[
                        ClipRRect(
                          borderRadius: BorderRadius.circular(12),
                          child: SizedBox(
                            height: 160,
                            width: double.infinity,
                            child: _mapUnavailable
                                ? Container(
                                    alignment: Alignment.center,
                                    decoration: BoxDecoration(color: AppColors.background, border: Border.all(color: AppColors.outline)),
                                    child: const Text('Carte indisponible', style: TextStyle(color: AppColors.textSecondary, fontSize: 12)),
                                  )
                                : IgnorePointer(
                                    // Read-only preview inside a ListView — real pan/zoom gestures
                                    // here would fight the sheet's own scroll.
                                    child: FlutterMap(
                                      options: MapOptions(
                                        initialCenter: LatLng(gpsLat, gpsLng),
                                        initialZoom: 15,
                                        interactionOptions: const InteractionOptions(flags: InteractiveFlag.none),
                                      ),
                                      children: [
                                        TileLayer(
                                          urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
                                          userAgentPackageName: 'com.nexova.mobile',
                                          errorTileCallback: (tile, error, stackTrace) {
                                            _tileErrors++;
                                            // 3+ failed tiles in the same view means the server/network
                                            // is unreachable, not a one-off bad tile — stop rendering the
                                            // half-blank grid and show a clear fallback instead.
                                            if (_tileErrors >= 3 && mounted) setState(() => _mapUnavailable = true);
                                          },
                                        ),
                                        MarkerLayer(
                                          markers: [
                                            Marker(
                                              point: LatLng(gpsLat, gpsLng),
                                              width: 36,
                                              height: 36,
                                              child: const Icon(Icons.location_on, color: AppColors.error, size: 36),
                                            ),
                                          ],
                                        ),
                                        const RichAttributionWidget(
                                          attributions: [TextSourceAttribution('© OpenStreetMap contributors')],
                                        ),
                                      ],
                                    ),
                                  ),
                          ),
                        ),
                        const SizedBox(height: 6),
                        Text('$gpsLat, $gpsLng', style: const TextStyle(color: AppColors.textSecondary, fontSize: 11)),
                      ] else
                        const Text('Aucune position GPS déclarée.', style: TextStyle(color: AppColors.textSecondary, fontSize: 12)),
                      const SizedBox(height: 24),

                      if (_error != null) ...[
                        Container(
                          width: double.infinity,
                          padding: const EdgeInsets.all(12),
                          decoration: BoxDecoration(color: AppColors.errorContainer, borderRadius: BorderRadius.circular(12)),
                          child: Text(_error!, style: const TextStyle(color: AppColors.error, fontSize: 12)),
                        ),
                        const SizedBox(height: 12),
                      ],

                      if (widget.canReview && status == 'pending')
                        Row(
                          children: [
                            Expanded(
                              child: OutlinedButton(
                                onPressed: _acting ? null : _reject,
                                style: OutlinedButton.styleFrom(foregroundColor: AppColors.error, side: const BorderSide(color: AppColors.error)),
                                child: const Text('Rejeter'),
                              ),
                            ),
                            const SizedBox(width: 12),
                            Expanded(
                              child: ElevatedButton(
                                onPressed: _acting ? null : _validate,
                                child: Text(_acting ? 'Envoi...' : 'Valider'),
                              ),
                            ),
                          ],
                        ),
                    ],
                  ),
      ),
    );
  }

  void _openFullscreenPhoto(BuildContext context, String url) {
    Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => Scaffold(
        backgroundColor: Colors.black,
        appBar: AppBar(backgroundColor: Colors.black, iconTheme: const IconThemeData(color: Colors.white)),
        body: Center(child: InteractiveViewer(child: Image.network(url))),
      ),
    ));
  }
}
