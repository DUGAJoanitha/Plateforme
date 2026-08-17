import 'dart:math' as math;

import 'package:flutter/material.dart';
import '../core/services/api_client.dart';
import '../core/services/auth_service.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/blob_background.dart';
import '../core/widgets/nexova_logo.dart';
import '../core/widgets/scale_button.dart';
import 'change_password_screen.dart';
import 'main_navigation.dart';
import 'otp_screen.dart';

const double _kLoginHeaderHeight = 210;
const double _kLoginCardOverlap = 34;

/// Restyled after a "soft pill" sign-in card reference (rounded inputs with
/// a colored glow instead of borders, gradient CTA, social row) — same
/// login/2FA business logic as before, only the visual language changed,
/// plus a floating logo/wordmark and richer entrance/interaction animations.
class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen>
    with TickerProviderStateMixin {
  final _emailController = TextEditingController();
  final _passwordController = TextEditingController();
  bool _obscurePassword = true;
  bool _rememberMe = true;
  bool _loading = false;
  String? _error;

  late final AnimationController _revealController;
  late final AnimationController _floatController;

  Animation<double> _reveal(double start, double end) => CurvedAnimation(
        parent: _revealController,
        curve: Interval(start, end, curve: Curves.easeOutCubic),
      );

  Widget _fadeSlide(Widget child, Animation<double> anim, {double offset = 18}) {
    return FadeTransition(
      opacity: anim,
      child: AnimatedBuilder(
        animation: anim,
        builder: (context, c) => Transform.translate(offset: Offset(0, (1 - anim.value) * offset), child: c),
        child: child,
      ),
    );
  }

  @override
  void initState() {
    super.initState();
    _revealController = AnimationController(vsync: this, duration: const Duration(milliseconds: 900))..forward();
    _floatController = AnimationController(vsync: this, duration: const Duration(milliseconds: 2600))..repeat();
  }

  @override
  void dispose() {
    _emailController.dispose();
    _passwordController.dispose();
    _revealController.dispose();
    _floatController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_loading) return;

    final email = _emailController.text.trim();
    final password = _passwordController.text;
    if (email.isEmpty || password.isEmpty) {
      setState(() => _error = 'Veuillez renseigner votre email et votre mot de passe.');
      return;
    }

    setState(() {
      _loading = true;
      _error = null;
    });

    try {
      final result = await AuthService.instance.login(email, password);
      if (!mounted) return;

      if (result.mustChangePassword) {
        Navigator.of(context).push(MaterialPageRoute(builder: (_) => ChangePasswordScreen(temporaryPassword: password)));
      } else if (result.requires2fa) {
        Navigator.of(context).push(MaterialPageRoute(builder: (_) => const OtpScreen()));
      } else {
        Navigator.of(context).pushAndRemoveUntil(
          MaterialPageRoute(builder: (_) => const MainNavigation()),
          (route) => false,
        );
      }
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Impossible de contacter le serveur. Vérifiez votre connexion.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Widget _pillField({
    required String hint,
    required TextEditingController controller,
    bool obscureText = false,
    TextInputType? keyboardType,
    Widget? suffixIcon,
    void Function(String)? onFieldSubmitted,
  }) {
    return Container(
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(20),
        boxShadow: [BoxShadow(color: AppColors.secondary.withValues(alpha: 0.16), blurRadius: 14, offset: const Offset(0, 8))],
      ),
      child: TextFormField(
        controller: controller,
        obscureText: obscureText,
        keyboardType: keyboardType,
        enabled: !_loading,
        onFieldSubmitted: onFieldSubmitted,
        style: const TextStyle(fontSize: 14, color: AppColors.textPrimary),
        decoration: InputDecoration(
          hintText: hint,
          hintStyle: const TextStyle(color: AppColors.textSecondary),
          filled: true,
          fillColor: Colors.white,
          contentPadding: const EdgeInsets.symmetric(horizontal: 20, vertical: 16),
          suffixIcon: suffixIcon,
          border: OutlineInputBorder(borderRadius: BorderRadius.circular(20), borderSide: BorderSide.none),
          enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(20), borderSide: BorderSide.none),
          focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(20), borderSide: const BorderSide(color: AppColors.secondary, width: 2)),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.brandTeal,
      body: Stack(
        children: [
          Positioned(
            top: 0,
            left: 0,
            right: 0,
            height: _kLoginHeaderHeight,
            child: BlobBackground(
              height: _kLoginHeaderHeight,
              child: SafeArea(
                bottom: false,
                child: Center(
                  child: _fadeSlide(
                    AnimatedBuilder(
                      animation: _floatController,
                      builder: (context, child) {
                        final dy = math.sin(_floatController.value * 2 * math.pi) * 5;
                        return Transform.translate(offset: Offset(0, dy), child: child);
                      },
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          const NexovaLogo(size: 52),
                          const SizedBox(height: 10),
                          const Text(
                            'NEXOVA',
                            style: TextStyle(fontSize: 22, fontWeight: FontWeight.bold, color: Colors.white, letterSpacing: 2),
                          ),
                        ],
                      ),
                    ),
                    _reveal(0.0, 0.5),
                  ),
                ),
              ),
            ),
          ),
          Positioned(
            top: _kLoginHeaderHeight - _kLoginCardOverlap,
            left: 0,
            right: 0,
            bottom: 0,
            child: SingleChildScrollView(
              padding: const EdgeInsets.fromLTRB(20, 0, 20, 24),
              child: _fadeSlide(
                Container(
                  padding: const EdgeInsets.fromLTRB(28, 30, 28, 26),
                  decoration: BoxDecoration(
                    gradient: const LinearGradient(begin: Alignment.topCenter, end: Alignment.bottomCenter, colors: [Colors.white, Color(0xFFF4F7FB)]),
                    borderRadius: BorderRadius.circular(40),
                    border: Border.all(color: Colors.white, width: 5),
                    boxShadow: [BoxShadow(color: AppColors.secondary.withValues(alpha: 0.3), blurRadius: 30, offset: const Offset(0, 18))],
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      const Text(
                        'Sign In',
                        textAlign: TextAlign.center,
                        style: TextStyle(fontSize: 26, fontWeight: FontWeight.w900, color: AppColors.brandTeal),
                      ),
                      const SizedBox(height: 20),
                      if (_error != null) ...[
                        Container(
                          padding: const EdgeInsets.all(12),
                          decoration: BoxDecoration(color: AppColors.errorContainer, borderRadius: BorderRadius.circular(16)),
                          child: Text(_error!, style: const TextStyle(color: AppColors.error, fontSize: 13)),
                        ),
                        const SizedBox(height: 16),
                      ],
                      _pillField(hint: 'E-mail', controller: _emailController, keyboardType: TextInputType.emailAddress),
                      const SizedBox(height: 15),
                      _pillField(
                        hint: 'Mot de passe',
                        controller: _passwordController,
                        obscureText: _obscurePassword,
                        onFieldSubmitted: (_) => _submit(),
                        suffixIcon: IconButton(
                          icon: Icon(_obscurePassword ? Icons.visibility_outlined : Icons.visibility_off_outlined, size: 20, color: AppColors.textSecondary),
                          onPressed: () => setState(() => _obscurePassword = !_obscurePassword),
                        ),
                      ),
                      Padding(
                        padding: const EdgeInsets.only(top: 10, left: 6),
                        child: Row(
                          children: [
                            SizedBox(
                              width: 18,
                              height: 18,
                              child: Checkbox(
                                value: _rememberMe,
                                onChanged: (v) => setState(() => _rememberMe = v ?? true),
                                activeColor: AppColors.secondary,
                                materialTapTargetSize: MaterialTapTargetSize.shrinkWrap,
                                visualDensity: VisualDensity.compact,
                              ),
                            ),
                            const SizedBox(width: 8),
                            const Text('Se souvenir de moi', style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w500, color: AppColors.textPrimary)),
                            const Spacer(),
                            const Text('Mot de passe oublié ?', style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: AppColors.secondary)),
                          ],
                        ),
                      ),
                      const SizedBox(height: 22),
                      ScaleButton(
                        key: const Key('login_submit_button'),
                        onTap: _submit,
                        child: Container(
                          padding: const EdgeInsets.symmetric(vertical: 16),
                          decoration: BoxDecoration(
                            gradient: const LinearGradient(colors: [AppColors.brandTeal, AppColors.secondary]),
                            borderRadius: BorderRadius.circular(20),
                            boxShadow: [BoxShadow(color: AppColors.secondary.withValues(alpha: 0.4), blurRadius: 20, offset: const Offset(0, 12))],
                          ),
                          child: Center(
                            child: _loading
                                ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                                : const Text('Sign In', style: TextStyle(color: Colors.white, fontSize: 15, fontWeight: FontWeight.bold)),
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
                _reveal(0.15, 0.65),
                offset: 30,
              ),
            ),
          ),
        ],
      ),
    );
  }
}
