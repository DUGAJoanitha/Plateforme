import 'dart:async';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:mobile/core/services/api_client.dart';
import 'package:mobile/core/services/sync_failure_classifier.dart';

/// Priority 6 coverage: a sync failure must be classified into exactly the
/// case it is — a definitive server rejection must never be retried forever
/// next to a plain network blip, and a purged local file must never look
/// like either of those.
void main() {
  group('SyncFailureClassifier.classify', () {
    test('an ApiException (server responded, refused the request) is rejected', () {
      final reason = SyncFailureClassifier.classify(ApiException(422, 'Champs invalides'));
      expect(reason, SyncFailureReason.rejected);
    });

    test('a missing local file is classified as missingFile', () {
      expect(
        SyncFailureClassifier.classify(const FileSystemException('No such file')),
        SyncFailureReason.missingFile,
      );
    });

    test('a socket failure (no connectivity) is classified as network', () {
      expect(
        SyncFailureClassifier.classify(const SocketException('Failed host lookup')),
        SyncFailureReason.network,
      );
    });

    test('a timeout is classified as network', () {
      expect(SyncFailureClassifier.classify(TimeoutException('timed out')), SyncFailureReason.network);
    });

    test('an http.ClientException is classified as network', () {
      expect(SyncFailureClassifier.classify(http.ClientException('Connection reset')), SyncFailureReason.network);
    });

    test('an unrecognized error falls back to unknown', () {
      expect(SyncFailureClassifier.classify(Exception('mystery')), SyncFailureReason.unknown);
    });
  });

  group('SyncFailureClassifier.isAutoRetryable', () {
    test('network and unknown failures are auto-retryable', () {
      expect(SyncFailureClassifier.isAutoRetryable(SyncFailureReason.network), isTrue);
      expect(SyncFailureClassifier.isAutoRetryable(SyncFailureReason.unknown), isTrue);
    });

    test('rejected and missingFile failures are never auto-retried', () {
      expect(SyncFailureClassifier.isAutoRetryable(SyncFailureReason.rejected), isFalse);
      expect(SyncFailureClassifier.isAutoRetryable(SyncFailureReason.missingFile), isFalse);
    });
  });

  group('SyncFailureClassifier.messageFor', () {
    test('surfaces the server message for a rejected submission', () {
      final message = SyncFailureClassifier.messageFor(
        SyncFailureReason.rejected,
        ApiException(422, 'Ce formulaire exige une photo.'),
      );
      expect(message, 'Ce formulaire exige une photo.');
    });

    test('gives an actionable message for a missing file, distinct from a generic error', () {
      final message = SyncFailureClassifier.messageFor(SyncFailureReason.missingFile, const FileSystemException('x'));
      expect(message, contains('reprenez la collecte'));
    });

    test('gives a waiting-for-network message, not a dead-end error, for network failures', () {
      final message = SyncFailureClassifier.messageFor(SyncFailureReason.network, const SocketException('x'));
      expect(message, contains('automatique'));
    });
  });
}
