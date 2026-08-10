import 'package:flutter/material.dart';

/// NEXOVA palette — mirrors Frontend/tailwind.config.ts exactly (Marine/
/// Turquoise/Noir) so the mobile app reads as the same product as the web
/// app. Identifiers below (brandTeal, tertiary...) are kept from the
/// original "Organic Elegance" naming to avoid a 275-call-site rename across
/// every screen — only the underlying hex values changed to the current
/// palette.
class AppColors {
  static const Color brandTeal = Color(0xFF0B1A2B); // primary (Marine/noir-bleuté)
  static const Color brandTealVariant = Color(0xFF0B1A2B); // no distinct second shade in this palette — same as primary
  static const Color secondary = Color(0xFF1FB6C9); // Turquoise (accent)
  static const Color tertiary = Color(0xFF8A9099); // Gris moyen (texte secondaire)
  static const Color background = Color(0xFFFFFFFF); // Fond (blanc)
  static const Color surface = Color(0xFFFFFFFF);
  static const Color surfaceContainerLow = Color(0xFFFFFFFF);
  static const Color textPrimary = Color(0xFF0B1A2B); // Marine/noir-bleuté — pas de noir pur distinct dans cette palette
  static const Color textSecondary = Color(0xFF8A9099); // Gris moyen
  static const Color outline = Color(0xFFE7E8EA); // Gris clair
  static const Color error = Color(0xFFBA1A1A);
  static const Color errorContainer = Color(0xFFFFDAD6);

  // Input fields — fond blanc net, bordure gris clair (mêmes tokens que
  // .input-field côté web).
  static const Color inputBackground = Color(0xFFFFFFFF);
  static const Color inputBorder = Color(0xFFE7E8EA);

  /// Subtle brand-tinted card shadow used throughout the app instead of a
  /// plain black shadow — teinté Marine (au lieu de terracotta).
  static List<BoxShadow> cardShadow({double opacity = 0.06, double blur = 14}) => [
        BoxShadow(color: brandTeal.withValues(alpha: opacity), blurRadius: blur, offset: const Offset(0, 4)),
      ];
}

class AppTheme {
  static const String fontFamily = 'Hanken Grotesk';

  static ThemeData get lightTheme {
    final baseTextTheme = ThemeData.light().textTheme.apply(fontFamily: fontFamily);

    return ThemeData(
      useMaterial3: true,
      // Matches the imported designs' body background (#f5f3ef) rather than
      // the lighter card-surface tone.
      scaffoldBackgroundColor: AppColors.surfaceContainerLow,
      colorScheme: ColorScheme.fromSeed(
        seedColor: AppColors.brandTeal,
        primary: AppColors.brandTeal,
        secondary: AppColors.secondary,
        tertiary: AppColors.tertiary,
        surface: AppColors.surface,
        error: AppColors.error,
      ),
      fontFamily: fontFamily,
      textTheme: baseTextTheme.copyWith(
        displayLarge: baseTextTheme.displayLarge?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        displayMedium: baseTextTheme.displayMedium?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        displaySmall: baseTextTheme.displaySmall?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        headlineMedium: baseTextTheme.headlineMedium?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        headlineSmall: baseTextTheme.headlineSmall?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        titleLarge: baseTextTheme.titleLarge?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        titleMedium: baseTextTheme.titleMedium?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        titleSmall: baseTextTheme.titleSmall?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        bodyLarge: baseTextTheme.bodyLarge?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        bodyMedium: baseTextTheme.bodyMedium?.copyWith(color: AppColors.textPrimary, fontFeatures: const [FontFeature.tabularFigures()]),
        bodySmall: baseTextTheme.bodySmall?.copyWith(color: AppColors.textSecondary, fontFeatures: const [FontFeature.tabularFigures()]),
      ),
      elevatedButtonTheme: ElevatedButtonThemeData(
        style: ElevatedButton.styleFrom(
          backgroundColor: AppColors.brandTeal,
          foregroundColor: Colors.white,
          elevation: 0,
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(12),
          ),
          minimumSize: const Size(40, 40), // Hit area
        ),
      ),
    );
  }
}
