<?php

namespace App\Jobs;

use App\Models\FieldSubmission;
use App\Services\EvidenceValidationService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ValidateFieldSubmissionEvidenceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $submissionId)
    {
    }

    public function handle(EvidenceValidationService $validator, NotificationService $notifications): void
    {
        $submission = FieldSubmission::with('form.project', 'agent')->find($this->submissionId);

        if (!$submission) {
            return;
        }

        $results = $validator->evaluate($submission);

        foreach ($results as $result) {
            $submission->fraudCheckResults()->create([
                'check_type' => $result['check_type'],
                'result' => $result['result'],
                'details_json' => $result['details'],
            ]);
        }

        $flaggedResults = array_filter($results, fn ($r) => $r['result'] === 'flagged');

        if (!empty($flaggedResults)) {
            $submission->update(['status' => 'flagged_fraud']);

            $project = $submission->form->project;
            $messages = implode(' ', array_column(array_column($flaggedResults, 'details'), 'message'));

            // Deep-links straight to the flagged submission on the dedicated
            // review screen (Frontend/app/pages/field/review.vue), which
            // highlights/scrolls to it — same convention as the kpi/budget/
            // risk notification links.
            $notifications->notifyOrgRoles(
                $project,
                ['coordinator', 'se_manager'],
                'system_message',
                'Anomalie détectée sur une soumission terrain',
                "Soumission #{$submission->id} par {$submission->agent->name} ({$project->name}) : {$messages}",
                "/field/review?project={$project->id}&submission={$submission->id}",
                ['submission_id' => $submission->id, 'project_id' => $project->id]
            );

            return;
        }

        $submission->markLinkedActivityAwaitingValidation();
    }
}
