import 'api_client.dart';

/// "Mon travail" — mirrors Frontend/app/pages/my-work.vue's "Tâches" tab and
/// the backend's MyWorkController::tasks(). Activities assigned via either
/// responsible_id or the activity_user pivot, grouped by due date.
class MyWorkService {
  MyWorkService._();
  static final MyWorkService instance = MyWorkService._();

  final _client = ApiClient.instance;

  Future<Map<String, dynamic>> tasks() async {
    final res = await _client.get('/v1/my-work/tasks') as Map<String, dynamic>;
    return res;
  }
}
