import 'package:flutter/material.dart';

/// Single source of truth for how a project's `status` renders — label,
/// pill color and pill background — matching the imported "Nexova App
/// Mobile" design's status-pill language. Used by every screen that lists
/// projects (dashboard, projects list) so the mapping only lives once.
class ProjectStatusStyle {
  final String label;
  final Color color;
  final Color background;

  const ProjectStatusStyle(this.label, this.color, this.background);

  static const _styles = {
    'planning': ProjectStatusStyle('Démarrage', Color(0xFF8A9099), Color(0xFFEAECEF)),
    'active': ProjectStatusStyle('En cours', Color(0xFF0B1A2B), Color(0xFFDADDDF)),
    'on_hold': ProjectStatusStyle('En pause', Color(0xFF9A6A1F), Color(0xFFECDFB8)),
    'completed': ProjectStatusStyle('Terminé', Color(0xFF35573F), Color(0xFFDBE6DD)),
    'cancelled': ProjectStatusStyle('Annulé', Color(0xFFA33B3B), Color(0xFFF3DEDE)),
  };

  static ProjectStatusStyle of(String? status) =>
      _styles[status] ?? ProjectStatusStyle(status ?? '', const Color(0xFF8A9099), const Color(0xFFEAECEF));
}
