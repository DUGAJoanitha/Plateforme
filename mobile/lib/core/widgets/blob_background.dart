import 'package:flutter/material.dart';
import '../theme/app_theme.dart';

/// Decorative organic blob shapes over a brand-gradient background —
/// mirrors Frontend/app/pages/login.vue's `.hero-panel`/`.blob`/`.ring-shape`
/// (dot-grid + blobs + ring), reused here for both the login header and the
/// dashboard header so the two bookend screens share the same visual motif.
class BlobBackground extends StatelessWidget {
  final double height;
  final Widget? child;
  final BorderRadius? borderRadius;

  const BlobBackground({super.key, required this.height, this.child, this.borderRadius});

  @override
  Widget build(BuildContext context) {
    return ClipRRect(
      borderRadius: borderRadius ?? BorderRadius.zero,
      child: SizedBox(
        height: height,
        width: double.infinity,
        child: Stack(
          fit: StackFit.expand,
          children: [
            Container(
              decoration: const BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topLeft,
                  end: Alignment.bottomRight,
                  colors: [AppColors.brandTeal, AppColors.brandTealVariant],
                ),
              ),
            ),
            // Ring shape (bottom-right), matches the web's .ring-shape.
            Positioned(
              right: -70,
              bottom: -90,
              child: Container(
                width: 220,
                height: 220,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  border: Border.all(color: Colors.white.withValues(alpha: 0.12), width: 18),
                ),
              ),
            ),
            // Soft blob (top-right area), matches .blob-1.
            Positioned(
              top: height * 0.1,
              left: 0,
              right: 40,
              child: Align(
                alignment: Alignment.topRight,
                child: Container(
                  width: 90,
                  height: 90,
                  decoration: BoxDecoration(shape: BoxShape.circle, color: Colors.white.withValues(alpha: 0.12)),
                ),
              ),
            ),
            // Small accent dots, matches .blob-2 / .blob-3.
            Positioned(
              top: height * 0.22,
              right: 46,
              child: Container(width: 14, height: 14, decoration: const BoxDecoration(shape: BoxShape.circle, color: Color(0xFF1FB6C9))),
            ),
            Positioned(
              bottom: height * 0.16,
              left: 24,
              child: Container(width: 18, height: 18, decoration: BoxDecoration(shape: BoxShape.circle, color: Colors.white.withValues(alpha: 0.35))),
            ),
            ?child,
          ],
        ),
      ),
    );
  }
}
