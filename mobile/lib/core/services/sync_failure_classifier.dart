import 'dart:async';
import 'dart:io';

import 'package:http/http.dart' as http;

import 'api_client.dart';

/// Why a queued submission's sync attempt failed — the previous behaviour
/// lumped every failure into a single silent "leave it queued" catch block,
/// so an agent could never tell offline vs. rejected vs. a purged photo file
/// apart, and a permanently rejected submission retried forever right next to
/// one that just needed the network back.
enum SyncFailureReason {
  /// No connectivity, timeout, DNS failure, etc. — worth auto-retrying.
  network,

  /// The server reached a decision and said no (4xx) — retrying the exact
  /// same payload will never succeed; needs an explicit user action.
  rejected,

  /// A photo/signature path queued locally no longer exists (e.g. the OS
  /// purged the app's cache) — no amount of retrying will find the file.
  missingFile,

  /// Anything else — treated conservatively like a network failure so a
  /// transient/unexpected error still gets retried rather than stuck.
  unknown,
}

class SyncFailureClassifier {
  static SyncFailureReason classify(Object error) {
    if (error is PathNotFoundException || error is FileSystemException) {
      return SyncFailureReason.missingFile;
    }
    if (error is ApiException) {
      return SyncFailureReason.rejected;
    }
    if (error is SocketException || error is TimeoutException || error is http.ClientException) {
      return SyncFailureReason.network;
    }
    return SyncFailureReason.unknown;
  }

  static String messageFor(SyncFailureReason reason, Object error) {
    switch (reason) {
      case SyncFailureReason.network:
        return 'Pas de connexion : nouvelle tentative automatique dès que le réseau revient.';
      case SyncFailureReason.rejected:
        return error is ApiException ? error.message : 'Le serveur a refusé cette collecte.';
      case SyncFailureReason.missingFile:
        return 'Une photo ou une signature de cette collecte est introuvable sur l\'appareil : reprenez la collecte avec de nouveaux fichiers.';
      case SyncFailureReason.unknown:
        return 'Erreur inattendue lors de la synchronisation.';
    }
  }

  /// Whether this failure kind is worth the app retrying by itself at all.
  /// 'rejected' and 'missingFile' are definitive — only an explicit,
  /// manual user action (edit and resubmit, or a forced manual retry) makes
  /// sense; auto-retrying would just repeat the same failure forever.
  static bool isAutoRetryable(SyncFailureReason reason) =>
      reason == SyncFailureReason.network || reason == SyncFailureReason.unknown;
}
