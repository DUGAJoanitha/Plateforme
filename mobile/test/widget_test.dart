import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:mobile/screens/login_screen.dart';
import 'package:mobile/screens/my_work_screen.dart';
import 'package:mobile/screens/notifications_screen.dart';

void main() {
  testWidgets('LoginScreen renders email and password fields', (WidgetTester tester) async {
    await tester.pumpWidget(const MaterialApp(home: LoginScreen()));

    expect(find.byType(TextFormField), findsNWidgets(2));
    expect(find.byKey(const Key('login_submit_button')), findsOneWidget);
  });

  testWidgets('LoginScreen shows a validation error on empty submit', (WidgetTester tester) async {
    await tester.pumpWidget(const MaterialApp(home: LoginScreen()));

    await tester.tap(find.byKey(const Key('login_submit_button')));
    await tester.pump();

    expect(find.textContaining('email'), findsWidgets);
  });

  testWidgets('MyWorkScreen renders its title and a loading state before the API responds', (WidgetTester tester) async {
    await tester.pumpWidget(const MaterialApp(home: MyWorkScreen()));

    expect(find.text('Mon travail'), findsOneWidget);
    expect(find.byType(CircularProgressIndicator), findsOneWidget);
  });

  testWidgets('NotificationsScreen renders its title, filter chips, and a loading state before the API responds', (WidgetTester tester) async {
    await tester.pumpWidget(const MaterialApp(home: NotificationsScreen()));

    expect(find.text('Notifications'), findsOneWidget);
    expect(find.text('Toutes'), findsOneWidget);
    expect(find.text('Non lues'), findsOneWidget);
    expect(find.byType(CircularProgressIndicator), findsOneWidget);
  });
}
