import 'dart:math' as math;
import 'package:flutter/material.dart';
import '../theme/app_theme.dart';

/// Traffic-light thresholds shared by the gauge and its legend — a KPI/
/// project performance percentage reads as "on track", "à surveiller" or
/// "critique" at a glance, the same convention as ProjectStatusStyle uses
/// for text pills, just expressed as a colored ring instead.
Color kpiLevelColor(num percent) {
  if (percent >= 75) return AppColors.brandTeal;
  if (percent >= 40) return AppColors.secondary;
  return AppColors.error;
}

String kpiLevelLabel(num percent) {
  if (percent >= 75) return 'Bon';
  if (percent >= 40) return 'À surveiller';
  return 'Critique';
}

/// A single percentage as a ring (donut) with the value centered — the
/// circular alternative to a linear progress bar, used wherever a KPI or
/// project performance percentage needs to read at a glance rather than be
/// scanned as a number in a list row.
class CircularKpiGauge extends StatelessWidget {
  final num percent;
  final double size;
  final double strokeWidth;
  final String? label;
  final Color? color;

  const CircularKpiGauge({
    super.key,
    required this.percent,
    this.size = 72,
    this.strokeWidth = 8,
    this.label,
    this.color,
  });

  @override
  Widget build(BuildContext context) {
    final ringColor = color ?? kpiLevelColor(percent);
    final clamped = percent.clamp(0, 100) / 100;

    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        SizedBox(
          width: size,
          height: size,
          child: CustomPaint(
            painter: _RingPainter(progress: clamped.toDouble(), color: ringColor, strokeWidth: strokeWidth),
            child: Center(
              child: Text(
                '${percent.round()}%',
                style: TextStyle(
                  fontSize: size * 0.24,
                  fontWeight: FontWeight.w800,
                  color: AppColors.textPrimary,
                  fontFeatures: const [FontFeature.tabularFigures()],
                ),
              ),
            ),
          ),
        ),
        if (label != null) ...[
          const SizedBox(height: 8),
          SizedBox(
            width: size + 16,
            child: Text(
              label!,
              textAlign: TextAlign.center,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(fontSize: 11, fontWeight: FontWeight.w600, color: AppColors.textSecondary),
            ),
          ),
        ],
      ],
    );
  }
}

class _RingPainter extends CustomPainter {
  final double progress;
  final Color color;
  final double strokeWidth;

  _RingPainter({required this.progress, required this.color, required this.strokeWidth});

  @override
  void paint(Canvas canvas, Size size) {
    final center = Offset(size.width / 2, size.height / 2);
    final radius = (math.min(size.width, size.height) - strokeWidth) / 2;

    final track = Paint()
      ..color = AppColors.outline
      ..style = PaintingStyle.stroke
      ..strokeWidth = strokeWidth
      ..strokeCap = StrokeCap.round;
    canvas.drawCircle(center, radius, track);

    if (progress <= 0) return;
    final arc = Paint()
      ..color = color
      ..style = PaintingStyle.stroke
      ..strokeWidth = strokeWidth
      ..strokeCap = StrokeCap.round;
    canvas.drawArc(
      Rect.fromCircle(center: center, radius: radius),
      -math.pi / 2,
      2 * math.pi * progress,
      false,
      arc,
    );
  }

  @override
  bool shouldRepaint(covariant _RingPainter oldDelegate) =>
      oldDelegate.progress != progress || oldDelegate.color != color || oldDelegate.strokeWidth != strokeWidth;
}

/// Legend explaining the ring colors — Bon / À surveiller / Critique, the
/// same three thresholds kpiLevelColor() uses to pick a ring's color.
class KpiLegend extends StatelessWidget {
  const KpiLegend({super.key});

  @override
  Widget build(BuildContext context) {
    Widget item(Color color, String label) => Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(width: 8, height: 8, decoration: BoxDecoration(color: color, shape: BoxShape.circle)),
            const SizedBox(width: 6),
            Text(label, style: const TextStyle(fontSize: 11, fontWeight: FontWeight.w600, color: AppColors.textSecondary)),
          ],
        );

    return Wrap(
      spacing: 16,
      runSpacing: 6,
      children: [
        item(AppColors.brandTeal, 'Bon (≥ 75%)'),
        item(AppColors.secondary, 'À surveiller (40-74%)'),
        item(AppColors.error, 'Critique (< 40%)'),
      ],
    );
  }
}
