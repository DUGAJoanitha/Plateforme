import 'package:flutter/material.dart';
import '../core/services/auth_service.dart';
import '../core/theme/app_theme.dart';
import '../core/widgets/app_ui.dart';
import '../core/widgets/scale_button.dart';
import 'login_screen.dart';

class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> {
  Map<String, dynamic>? _user;
  bool _loading = true;
  bool _loggingOut = false;

  static const _roleLabels = {
    'super_admin': 'Super administrateur',
    'coordinator': 'Coordinateur',
    'se_manager': 'Responsable S&E',
    'field_agent': 'Agent terrain',
    'accountant': 'Comptable',
    'partner': 'Bailleur/Partenaire',
  };

  @override
  void initState() {
    super.initState();
    _loadUser();
  }

  Future<void> _loadUser() async {
    try {
      final user = await AuthService.instance.me();
      if (mounted) setState(() => _user = user);
    } catch (_) {
      // Leave _user null — the tile below falls back to a generic label.
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _logout() async {
    if (_loggingOut) return;
    setState(() => _loggingOut = true);
    await AuthService.instance.logout();
    if (!mounted) return;
    Navigator.of(context).pushAndRemoveUntil(
      MaterialPageRoute(builder: (_) => const LoginScreen()),
      (route) => false,
    );
  }

  Widget _buildSettingsTile(IconData icon, String title, VoidCallback onTap, {bool isDestructive = false, bool loading = false}) {
    final color = isDestructive ? AppColors.error : AppColors.textPrimary;
    return ScaleButton(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 14, horizontal: 4),
        child: Row(
          children: [
            IconChip(icon: icon, color: isDestructive ? AppColors.error : AppColors.brandTeal, size: 36, iconSize: 18),
            const SizedBox(width: 14),
            Expanded(
              child: Text(
                title,
                style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14, color: color),
              ),
            ),
            if (loading)
              const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: AppColors.error))
            else
              Icon(Icons.chevron_right, color: isDestructive ? AppColors.error : AppColors.textSecondary, size: 20),
          ],
        ),
      ),
    );
  }

  Widget _divider() => const Padding(
        padding: EdgeInsets.symmetric(horizontal: 4),
        child: Divider(height: 1, color: AppColors.outline),
      );

  @override
  Widget build(BuildContext context) {
    final name = _user?['name'] as String? ?? (_loading ? '...' : 'Utilisateur');
    final email = _user?['email'] as String? ?? '';
    final role = _roleLabels[_user?['role']] ?? '';
    final initials = name.isNotEmpty && name != '...'
        ? name.trim().split(RegExp(r'\s+')).map((p) => p[0]).take(2).join().toUpperCase()
        : 'NX';

    return Scaffold(
      appBar: AppBar(
        title: const Text('Paramètres', style: TextStyle(fontWeight: FontWeight.bold)),
        backgroundColor: AppColors.surface,
        scrolledUnderElevation: 0,
      ),
      body: SingleChildScrollView(
        padding: const EdgeInsets.all(16.0),
        child: Column(
          children: [
            Container(
              width: double.infinity,
              padding: const EdgeInsets.symmetric(vertical: 28, horizontal: 20),
              decoration: BoxDecoration(
                color: AppColors.brandTeal,
                borderRadius: BorderRadius.circular(24),
                boxShadow: AppColors.cardShadow(opacity: 0.18, blur: 20),
              ),
              child: Column(
                children: [
                  CircleAvatar(
                    radius: 38,
                    backgroundColor: Colors.white,
                    child: CircleAvatar(
                      radius: 35,
                      backgroundColor: AppColors.secondary,
                      child: Text(initials, style: const TextStyle(color: Colors.white, fontSize: 22, fontWeight: FontWeight.bold)),
                    ),
                  ),
                  const SizedBox(height: 14),
                  Text(name, style: const TextStyle(fontSize: 19, fontWeight: FontWeight.bold, color: Colors.white)),
                  if (email.isNotEmpty) ...[
                    const SizedBox(height: 2),
                    Text(email, style: TextStyle(color: Colors.white.withValues(alpha: 0.75), fontSize: 12.5)),
                  ],
                  if (role.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 10),
                      child: Container(
                        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 5),
                        decoration: BoxDecoration(
                          color: Colors.white.withValues(alpha: 0.14),
                          borderRadius: BorderRadius.circular(999),
                        ),
                        child: Text(role, style: const TextStyle(color: Colors.white, fontSize: 11.5, fontWeight: FontWeight.w700)),
                      ),
                    ),
                ],
              ),
            ),
            const SizedBox(height: 24),
            AppCard(
              margin: EdgeInsets.zero,
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
              child: Column(
                children: [
                  _buildSettingsTile(Icons.person_outline, 'Mon profil', () {}),
                  _divider(),
                  _buildSettingsTile(Icons.notifications_none, 'Notifications', () {}),
                  _divider(),
                  _buildSettingsTile(Icons.security, 'Sécurité', () {}),
                  _divider(),
                  _buildSettingsTile(Icons.help_outline, 'Aide et support', () {}),
                ],
              ),
            ),
            const SizedBox(height: 20),
            AppCard(
              margin: EdgeInsets.zero,
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
              child: _buildSettingsTile(Icons.logout, 'Se déconnecter', _logout, isDestructive: true, loading: _loggingOut),
            ),
          ],
        ),
      ),
    );
  }
}
