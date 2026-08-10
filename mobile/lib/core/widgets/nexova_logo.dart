import 'package:flutter/material.dart';

/// The NEXOVA brand mark — mirrors Frontend/public/logo.jpg, so mobile and
/// web read as the same brand. Kept as its own widget (rather than inlining
/// Image.asset at each call site) so the asset path only lives in one place.
class NexovaLogo extends StatelessWidget {
  final double size;

  const NexovaLogo({super.key, this.size = 40});

  @override
  Widget build(BuildContext context) {
    return ClipRRect(
      borderRadius: BorderRadius.circular(size / 2),
      child: Image.asset(
        'assets/images/logo.jpg',
        width: size,
        height: size,
        fit: BoxFit.cover,
      ),
    );
  }
}
