import 'package:flutter/material.dart';

import '../core/theme/app_theme.dart';
import '../main.dart' show SessionGate;

/// Startup animation, shown once before SessionGate resolves to Landing or
/// the dashboard. Not a literal port of a CSS/React loader (Flutter has no
/// CSS transforms/keyframes) — a from-scratch Flutter reconstruction of the
/// same idea: small cubes flying in from every direction and assembling
/// into a bigger 2×2×2 cube, in the app's own navy/turquoise palette,
/// finishing with a settle bounce and a fade into the app.
class SplashScreen extends StatefulWidget {
  const SplashScreen({super.key});

  @override
  State<SplashScreen> createState() => _SplashScreenState();
}

/// One sub-cube's isometric grid coordinate — (i, j) are the two horizontal
/// axes, k is the vertical layer (0 = bottom, 1 = top). Screen position is
/// derived from these in _isoOffset() below.
class _CubeSpec {
  final int i;
  final int j;
  final int k;
  final Offset flyFrom;
  final bool accent;

  const _CubeSpec({required this.i, required this.j, required this.k, required this.flyFrom, this.accent = false});
}

class _SplashScreenState extends State<SplashScreen> with SingleTickerProviderStateMixin {
  late final AnimationController _controller;

  // Eight sub-cubes forming a 2×2×2 cube, each arriving from a different
  // off-screen direction so the assembly reads clearly from every side.
  // Only the top-front cube accents in turquoise — a single highlight, not
  // a rainbow of boxes.
  static const _cubes = [
    _CubeSpec(i: 0, j: 0, k: 0, flyFrom: Offset(-420, 260)),
    _CubeSpec(i: 1, j: 0, k: 0, flyFrom: Offset(420, 260)),
    _CubeSpec(i: 0, j: 1, k: 0, flyFrom: Offset(-420, -260)),
    _CubeSpec(i: 1, j: 1, k: 0, flyFrom: Offset(420, -260)),
    _CubeSpec(i: 0, j: 0, k: 1, flyFrom: Offset(-260, -380)),
    _CubeSpec(i: 1, j: 0, k: 1, flyFrom: Offset(0, -420)),
    _CubeSpec(i: 0, j: 1, k: 1, flyFrom: Offset(0, 420)),
    _CubeSpec(i: 1, j: 1, k: 1, flyFrom: Offset(260, -380), accent: true),
  ];

  static const _cubeSize = 34.0;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(vsync: this, duration: const Duration(milliseconds: 3000))
      ..addStatusListener((status) {
        if (status == AnimationStatus.completed) {
          Navigator.of(context).pushReplacement(MaterialPageRoute(builder: (_) => const SessionGate()));
        }
      })
      ..forward();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  /// Isometric projection of a (i, j, k) grid coordinate to a 2D screen
  /// offset — the same simple formula for every cube, so stacking eight of
  /// them at their own (i, j, k) automatically composes into one bigger cube.
  Offset _isoOffset(_CubeSpec c) {
    const s = _cubeSize * 0.62;
    const h = _cubeSize * 0.62;
    final x = (c.i - c.j) * s;
    final y = (c.i + c.j) * (s / 2) - c.k * h;
    return Offset(x, y);
  }

  /// Painter's-algorithm draw order: further-back cubes first.
  List<_CubeSpec> get _paintOrder => [..._cubes]..sort((a, b) => (a.i + a.j - a.k).compareTo(b.i + b.j - b.k));

  @override
  Widget build(BuildContext context) {
    // Whole-scene fade-out at the very end, and a small overshoot "settle"
    // bounce right after the cluster finishes assembling.
    final sceneOpacity = CurvedAnimation(parent: _controller, curve: const Interval(0.88, 1.0, curve: Curves.easeIn));
    final settleBounce = TweenSequence<double>([
      TweenSequenceItem(tween: Tween(begin: 1.0, end: 1.1).chain(CurveTween(curve: Curves.easeOut)), weight: 1),
      TweenSequenceItem(tween: Tween(begin: 1.1, end: 1.0).chain(CurveTween(curve: Curves.easeIn)), weight: 1),
    ]).animate(CurvedAnimation(parent: _controller, curve: const Interval(0.72, 0.85)));
    final wordmarkOpacity = CurvedAnimation(parent: _controller, curve: const Interval(0.6, 0.78, curve: Curves.easeOut));
    final groundOpacity = CurvedAnimation(parent: _controller, curve: const Interval(0.5, 0.68, curve: Curves.easeOut));

    return Scaffold(
      backgroundColor: AppColors.background,
      body: AnimatedBuilder(
        animation: _controller,
        builder: (context, _) {
          return Opacity(
            opacity: 1 - sceneOpacity.value,
            child: Center(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  SizedBox(
                    width: 220,
                    height: 220,
                    child: Stack(
                      alignment: Alignment.center,
                      children: [
                        // Soft ground ellipse beneath the cube.
                        Positioned(
                          bottom: 46,
                          child: Opacity(
                            opacity: groundOpacity.value * 0.5,
                            child: Container(
                              width: 120,
                              height: 26,
                              decoration: BoxDecoration(
                                color: AppColors.brandTeal.withValues(alpha: 0.25),
                                borderRadius: BorderRadius.circular(100),
                              ),
                            ),
                          ),
                        ),
                        Transform.scale(
                          scale: settleBounce.value,
                          child: Stack(
                            alignment: Alignment.center,
                            children: [
                              for (final cube in _paintOrder) _buildCube(cube),
                            ],
                          ),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 8),
                  Opacity(
                    opacity: wordmarkOpacity.value,
                    child: const Text(
                      'NEXOVA',
                      style: TextStyle(
                        fontFamily: 'Hanken Grotesk',
                        fontSize: 20,
                        fontWeight: FontWeight.bold,
                        letterSpacing: 4,
                        color: AppColors.brandTeal,
                      ),
                    ),
                  ),
                ],
              ),
            ),
          );
        },
      ),
    );
  }

  Widget _buildCube(_CubeSpec cube) {
    final index = _cubes.indexOf(cube);
    // Staggered fly-in: each cube starts a little after the previous one,
    // travelling from its own off-screen direction to its assembled iso
    // position, with a matching scale/opacity ramp.
    final start = index * 0.055;
    final end = start + 0.35;
    final interval = Interval(start, end, curve: Curves.easeOutCubic);
    final progress = CurvedAnimation(parent: _controller, curve: interval);

    final target = _isoOffset(cube);
    final position = Offset.lerp(cube.flyFrom, target, progress.value)!;
    final scale = progress.value;

    return Transform.translate(
      offset: position,
      child: Opacity(
        opacity: scale.clamp(0.0, 1.0),
        child: Transform.scale(
          scale: 0.4 + 0.6 * scale,
          child: CustomPaint(
            size: const Size(_cubeSize, _cubeSize * 1.15),
            painter: _IsoCubePainter(color: cube.accent ? AppColors.secondary : AppColors.brandTeal),
          ),
        ),
      ),
    );
  }
}

/// Draws one small isometric cube as three shaded faces (top/left/right) —
/// plain 2D geometry, not a real 3D transform, which is what makes this
/// reliable to render correctly without a live browser-style preview loop.
class _IsoCubePainter extends CustomPainter {
  final Color color;

  const _IsoCubePainter({required this.color});

  @override
  void paint(Canvas canvas, Size size) {
    final s = size.width / 2;
    final h = size.height - s;
    final cx = size.width / 2;
    const topY = 0.0;

    final top = Offset(cx, topY);
    final right = Offset(cx + s, topY + s / 2);
    final bottom = Offset(cx, topY + s);
    final left = Offset(cx - s, topY + s / 2);

    final topFace = Path()
      ..moveTo(top.dx, top.dy)
      ..lineTo(right.dx, right.dy)
      ..lineTo(bottom.dx, bottom.dy)
      ..lineTo(left.dx, left.dy)
      ..close();

    final leftFace = Path()
      ..moveTo(left.dx, left.dy)
      ..lineTo(bottom.dx, bottom.dy)
      ..lineTo(bottom.dx, bottom.dy + h)
      ..lineTo(left.dx, left.dy + h)
      ..close();

    final rightFace = Path()
      ..moveTo(bottom.dx, bottom.dy)
      ..lineTo(right.dx, right.dy)
      ..lineTo(right.dx, right.dy + h)
      ..lineTo(bottom.dx, bottom.dy + h)
      ..close();

    canvas.drawPath(topFace, Paint()..color = color);
    canvas.drawPath(leftFace, Paint()..color = _shade(color, 0.78));
    canvas.drawPath(rightFace, Paint()..color = _shade(color, 0.6));
  }

  Color _shade(Color c, double factor) => Color.fromARGB(
        (c.a * 255).round(),
        ((c.r * 255) * factor).round().clamp(0, 255),
        ((c.g * 255) * factor).round().clamp(0, 255),
        ((c.b * 255) * factor).round().clamp(0, 255),
      );

  @override
  bool shouldRepaint(covariant _IsoCubePainter oldDelegate) => oldDelegate.color != color;
}
