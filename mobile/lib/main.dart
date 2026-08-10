import 'package:flutter/material.dart';
import 'package:hive_flutter/hive_flutter.dart';
import 'core/services/api_client.dart';
import 'core/services/auth_service.dart';
import 'core/services/background_sync_service.dart';
import 'core/services/field_queue_service.dart';
import 'core/theme/app_theme.dart';
import 'screens/landing_screen.dart';
import 'screens/main_navigation.dart';
import 'screens/splash_screen.dart';

void main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await Hive.initFlutter();
  await FieldQueueService.instance.init();
  // Best-effort OS-level retry for the offline queue even when the app
  // isn't open — see BackgroundSyncService for the real platform
  // limitations (Android floors periodic runs at 15 minutes; iOS grants
  // background time opportunistically, with no guaranteed interval).
  await BackgroundSyncService.initialize();
  runApp(const MyApp());
}

class MyApp extends StatelessWidget {
  const MyApp({super.key});

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: 'NEXOVA',
      theme: AppTheme.lightTheme,
      home: const SplashScreen(),
      debugShowCheckedModeBanner: false,
    );
  }
}

/// Startup gate: routes to the dashboard if a session token is already
/// stored AND still valid against the backend, otherwise to the marketing
/// landing page (which leads to login). A stored-but-dead token (expired,
/// or pointing at a backend that's since been reset) is treated the same as
/// no token at all — without this check the app would silently skip
/// landing/login and land on a dashboard that can never load its data.
/// Mirrors the web app's app/middleware/auth.global.ts cookie check.
class SessionGate extends StatelessWidget {
  const SessionGate({super.key});

  Future<bool> _hasValidSession() async {
    if (await ApiClient.instance.token == null) return false;
    try {
      await AuthService.instance.me();
      return true;
    } catch (_) {
      await ApiClient.instance.clearSession();
      return false;
    }
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<bool>(
      future: _hasValidSession(),
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const Scaffold(
            backgroundColor: AppColors.background,
            body: Center(child: CircularProgressIndicator(color: AppColors.brandTeal)),
          );
        }

        return snapshot.data == true ? const MainNavigation() : const LandingScreen();
      },
    );
  }
}
