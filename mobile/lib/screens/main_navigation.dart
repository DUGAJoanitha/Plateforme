import 'package:flutter/material.dart';
import '../core/services/auth_service.dart';
import '../core/services/realtime_notification_service.dart';
import '../core/theme/app_theme.dart';
import 'dashboard_screen.dart';
import 'projects_screen.dart';
import 'field_collection_screen.dart';
import 'field_review_screen.dart';
import 'finance_screen.dart';
import 'my_work_screen.dart';
import 'settings_screen.dart';

class MainNavigation extends StatefulWidget {
  const MainNavigation({super.key});

  @override
  State<MainNavigation> createState() => _MainNavigationState();
}

class _MainNavigationState extends State<MainNavigation> {
  static const _reviewerRoles = ['coordinator', 'se_manager', 'super_admin'];

  int _currentIndex = 0;
  // Matches FieldSubmissionPolicy::viewFlagged — a reviewer gets the
  // validation screen in the 4th tab slot, a field_agent keeps the
  // submission screen there. Defaults to the agent-side screen until the
  // role is known, since that was this tab's only behavior before.
  bool _isReviewer = false;

  List<Widget> get _screens => [
        const DashboardScreen(),
        const ProjectsScreen(),
        const MyWorkScreen(),
        _isReviewer ? const FieldReviewScreen() : const FieldCollectionScreen(),
        const FinanceScreen(),
        const SettingsScreen(),
      ];

  @override
  void initState() {
    super.initState();
    // Single entry point reached from every successful auth path (fresh
    // login, OTP verification, or an already-valid stored session via
    // SessionGate) — starts the Reverb socket and does the initial missed-
    // notifications catch-up.
    _startRealtimeNotifications();
  }

  Future<void> _startRealtimeNotifications() async {
    final user = await AuthService.instance.me();
    final userId = user['id'] as int?;
    if (mounted) setState(() => _isReviewer = _reviewerRoles.contains(user['role']));
    if (userId != null) {
      await RealtimeNotificationService.instance.start(userId);
    }
  }

  @override
  void dispose() {
    RealtimeNotificationService.instance.stop();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: AnimatedSwitcher(
        duration: const Duration(milliseconds: 220),
        switchInCurve: Curves.easeOut,
        switchOutCurve: Curves.easeIn,
        transitionBuilder: (child, animation) => FadeTransition(opacity: animation, child: child),
        child: KeyedSubtree(key: ValueKey(_currentIndex), child: _screens[_currentIndex]),
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _currentIndex,
        onDestinationSelected: (index) {
          setState(() {
            _currentIndex = index;
          });
        },
        backgroundColor: AppColors.surface,
        indicatorColor: AppColors.brandTeal.withAlpha(31),
        labelTextStyle: WidgetStateProperty.resolveWith((states) => TextStyle(
              fontSize: 11,
              fontWeight: FontWeight.w600,
              color: states.contains(WidgetState.selected) ? AppColors.brandTeal : AppColors.textSecondary,
            )),
        destinations: [
          const NavigationDestination(
            icon: Icon(Icons.dashboard_outlined, color: AppColors.textSecondary),
            selectedIcon: Icon(Icons.dashboard, color: AppColors.brandTeal),
            label: 'Tableau',
          ),
          const NavigationDestination(
            icon: Icon(Icons.folder_outlined, color: AppColors.textSecondary),
            selectedIcon: Icon(Icons.folder, color: AppColors.brandTeal),
            label: 'Projets',
          ),
          const NavigationDestination(
            icon: Icon(Icons.checklist_outlined, color: AppColors.textSecondary),
            selectedIcon: Icon(Icons.checklist, color: AppColors.brandTeal),
            label: 'Mon travail',
          ),
          _isReviewer
              ? const NavigationDestination(
                  icon: Icon(Icons.fact_check_outlined, color: AppColors.textSecondary),
                  selectedIcon: Icon(Icons.fact_check, color: AppColors.brandTeal),
                  label: 'Validation',
                )
              : const NavigationDestination(
                  icon: Icon(Icons.add_location_alt_outlined, color: AppColors.textSecondary),
                  selectedIcon: Icon(Icons.add_location_alt, color: AppColors.brandTeal),
                  label: 'Collecte',
                ),
          const NavigationDestination(
            icon: Icon(Icons.account_balance_wallet_outlined, color: AppColors.textSecondary),
            selectedIcon: Icon(Icons.account_balance_wallet, color: AppColors.brandTeal),
            label: 'Finance',
          ),
          const NavigationDestination(
            icon: Icon(Icons.settings_outlined, color: AppColors.textSecondary),
            selectedIcon: Icon(Icons.settings, color: AppColors.brandTeal),
            label: 'Paramètres',
          ),
        ],
      ),
    );
  }
}
