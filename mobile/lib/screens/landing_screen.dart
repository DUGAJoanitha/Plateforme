import 'package:flutter/material.dart';
import 'dart:math' as math;
import '../core/theme/app_theme.dart';
import '../core/widgets/scale_button.dart';
import 'login_screen.dart';

/// Landing page — a single full-bleed showcase image ("Landig page.png",
/// supplied at full resolution, displayed with FilterQuality.high and
/// BoxFit.cover so it's never downsampled or recompressed) with the NEXOVA
/// wordmark floating over it and an animated "Sign up" CTA, shown right
/// after the startup splash animation.
///
/// Both "Sign up" and "Se connecter" open LoginScreen — there is no
/// self-service account-creation form; accounts are provisioned by an
/// administrator.
class LandingScreen extends StatefulWidget {
  const LandingScreen({super.key});

  @override
  State<LandingScreen> createState() => _LandingScreenState();
}

class _LandingScreenState extends State<LandingScreen> with TickerProviderStateMixin {
  late final AnimationController _revealController;
  late final AnimationController _floatController;
  late final AnimationController _pulseController;

  @override
  void initState() {
    super.initState();
    _revealController = AnimationController(vsync: this, duration: const Duration(milliseconds: 1000))..forward();
    // Continuous gentle bob for the floating wordmark.
    _floatController = AnimationController(vsync: this, duration: const Duration(milliseconds: 2600))..repeat();
    // Slow breathing pulse for the Sign up button.
    _pulseController = AnimationController(vsync: this, duration: const Duration(milliseconds: 1800))..repeat(reverse: true);
  }

  @override
  void dispose() {
    _revealController.dispose();
    _floatController.dispose();
    _pulseController.dispose();
    super.dispose();
  }

  Animation<double> _reveal(double start, double end) => CurvedAnimation(
        parent: _revealController,
        curve: Interval(start, end, curve: Curves.easeOutCubic),
      );

  Widget _fadeSlide(Widget child, Animation<double> anim, {double offset = 18}) {
    return AnimatedBuilder(
      animation: anim,
      builder: (context, c) => Opacity(
        opacity: anim.value,
        child: Transform.translate(offset: Offset(0, (1 - anim.value) * offset), child: c),
      ),
      child: child,
    );
  }

  void _openLogin() => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const LoginScreen()));

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.brandTeal,
      body: Stack(
        fit: StackFit.expand,
        children: [
          // Full-bleed showcase image — never resized down or filtered low,
          // BoxFit.cover only crops to fill the screen, it doesn't recompress.
          Image.asset(
            'assets/images/Landig page.png',
            fit: BoxFit.cover,
            filterQuality: FilterQuality.high,
            alignment: Alignment.topCenter,
          ),

          // Light scrim at the very top, just enough to keep the floating
          // wordmark legible over a bright sky/window in the photo.
          const Positioned(
            top: 0,
            left: 0,
            right: 0,
            height: 220,
            child: DecoratedBox(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topCenter,
                  end: Alignment.bottomCenter,
                  colors: [Color(0x99000000), Color(0x00000000)],
                ),
              ),
            ),
          ),

          // Bottom scrim so the tagline/CTA read clearly over the image
          // regardless of what's behind them.
          const Positioned(
            left: 0,
            right: 0,
            bottom: 0,
            height: 380,
            child: DecoratedBox(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topCenter,
                  end: Alignment.bottomCenter,
                  colors: [Color(0x00000000), Color(0xCC0B1A2B), Color(0xF20B1A2B)],
                ),
              ),
            ),
          ),

          // Floating NEXOVA wordmark.
          SafeArea(
            child: Align(
              alignment: Alignment.topCenter,
              child: Padding(
                padding: const EdgeInsets.only(top: 28),
                child: _fadeSlide(
                  AnimatedBuilder(
                    animation: _floatController,
                    builder: (context, child) {
                      final dy = math.sin(_floatController.value * 2 * math.pi) * 6;
                      return Transform.translate(offset: Offset(0, dy), child: child);
                    },
                    child: const Text(
                      'NEXOVA',
                      style: TextStyle(
                        fontFamily: 'Hanken Grotesk',
                        fontSize: 26,
                        fontWeight: FontWeight.bold,
                        letterSpacing: 6,
                        color: Colors.white,
                        shadows: [Shadow(color: Colors.black45, blurRadius: 16, offset: Offset(0, 2))],
                      ),
                    ),
                  ),
                  _reveal(0.0, 0.5),
                  offset: -14,
                ),
              ),
            ),
          ),

          // Tagline + CTAs, anchored to the bottom.
          SafeArea(
            child: Align(
              alignment: Alignment.bottomCenter,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(28, 0, 28, 28),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    _fadeSlide(_badge(), _reveal(0.15, 0.6)),
                    const SizedBox(height: 16),
                    _fadeSlide(_headline(), _reveal(0.25, 0.7)),
                    const SizedBox(height: 24),
                    _fadeSlide(_signUpButton(), _reveal(0.4, 0.85)),
                    const SizedBox(height: 14),
                    _fadeSlide(_loginLink(), _reveal(0.5, 0.9)),
                  ],
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _badge() {
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Container(width: 7, height: 7, decoration: const BoxDecoration(shape: BoxShape.circle, color: AppColors.secondary)),
        const SizedBox(width: 8),
        const Text(
          'Plateforme de suivi & évaluation',
          style: TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w600),
        ),
      ],
    );
  }

  Widget _headline() {
    return RichText(
      text: const TextSpan(
        style: TextStyle(fontSize: 28, fontWeight: FontWeight.bold, color: Colors.white, height: 1.18, letterSpacing: -0.5),
        children: [
          TextSpan(text: 'Pilotez vos projets avec des données qui '),
          TextSpan(text: 'comptent', style: TextStyle(color: AppColors.secondary)),
        ],
      ),
    );
  }

  Widget _signUpButton() {
    return AnimatedBuilder(
      animation: _pulseController,
      builder: (context, child) {
        final scale = 1.0 + _pulseController.value * 0.035;
        return Transform.scale(scale: scale, child: child);
      },
      child: ScaleButton(
        onTap: _openLogin,
        child: Container(
          padding: const EdgeInsets.symmetric(vertical: 16),
          alignment: Alignment.center,
          decoration: BoxDecoration(
            color: AppColors.secondary,
            borderRadius: BorderRadius.circular(14),
            boxShadow: [BoxShadow(color: AppColors.secondary.withValues(alpha: 0.45), blurRadius: 24, offset: const Offset(0, 10))],
          ),
          child: const Text(
            'Sign up',
            style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 16, letterSpacing: 0.3),
          ),
        ),
      ),
    );
  }

  Widget _loginLink() {
    return ScaleButton(
      onTap: _openLogin,
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 6),
        child: RichText(
          textAlign: TextAlign.center,
          text: const TextSpan(
            style: TextStyle(fontSize: 13, color: Colors.white70),
            children: [
              TextSpan(text: 'Déjà un compte ? '),
              TextSpan(text: 'Se connecter', style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold)),
            ],
          ),
        ),
      ),
    );
  }
}
