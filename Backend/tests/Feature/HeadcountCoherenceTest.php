<?php

namespace Tests\Feature;

use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\EvidenceValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Module 4, point 3 — algorithme de cohérence entre le nombre de
 * bénéficiaires déclaré par l'agent et le comptage IA sur la photo.
 *
 * L'asymétrie voulue (sur-déclarer = signalement, sous-déclarer =
 * avertissement) et les deux tolérances (relative ET absolue) sont ce qui
 * empêche ce contrôle de transformer du bruit de comptage en accusation de
 * fraude — c'est donc précisément ce que ces tests verrouillent.
 */
class HeadcountCoherenceTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create([
            'org_id' => $org->id,
            // Le contrôle GPS n'a rien à voir ici : géorepérage désactivé
            // pour que seul le contrôle de cohérence soit sous test.
            'reference_lat_min' => null,
            'reference_lat_max' => null,
            'reference_lng_min' => null,
            'reference_lng_max' => null,
        ]);
    }

    private function makeForm(?string $kpiValueField = null): FieldForm
    {
        return FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Fiche de formation',
            'schema_json' => json_encode(['fields' => []]),
            'kpi_value_field' => $kpiValueField,
        ]);
    }

    private function makeSubmission(array $data, ?int $estimate, ?string $confidence, ?FieldForm $form = null): FieldSubmission
    {
        $agent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);

        return FieldSubmission::factory()->create([
            'form_id' => ($form ?? $this->makeForm())->id,
            'agent_id' => $agent->id,
            'data_json' => $data,
            'photos_json' => ['field-submissions/atelier.jpg'],
            'photo_headcount_estimate' => $estimate,
            'photo_headcount_confidence' => $confidence,
        ]);
    }

    private function coherenceResult(FieldSubmission $submission): array
    {
        Storage::fake('public');

        $results = app(EvidenceValidationService::class)->evaluate($submission);

        return collect($results)->firstWhere('check_type', 'headcount_coherence');
    }

    public function test_declaring_far_more_beneficiaries_than_the_photo_shows_is_flagged(): void
    {
        $submission = $this->makeSubmission(['participants' => 40], 12, 'high');

        $result = $this->coherenceResult($submission);

        $this->assertSame('flagged', $result['result']);
        $this->assertSame(40, $result['details']['declared']);
        $this->assertSame(12, $result['details']['estimated']);
    }

    public function test_a_declared_count_close_to_the_photo_count_passes(): void
    {
        $submission = $this->makeSubmission(['participants' => 12], 11, 'high');

        $this->assertSame('pass', $this->coherenceResult($submission)['result']);
    }

    /**
     * Sans le plancher absolu de 2 personnes, « 3 déclarés / 4 comptés »
     * dépasserait la tolérance relative de 25 % et remonterait comme un
     * écart — alors que c'est du bruit de comptage pur.
     */
    public function test_a_one_person_gap_on_a_small_group_stays_a_pass(): void
    {
        $submission = $this->makeSubmission(['participants' => 4], 3, 'high');

        $this->assertSame('pass', $this->coherenceResult($submission)['result']);
    }

    /**
     * Plus de monde sur la photo que déclaré n'a aucun intérêt frauduleux
     * (passants, familles, personnes non éligibles) : avertissement, jamais
     * signalement.
     */
    public function test_more_people_on_the_photo_than_declared_is_only_a_warning(): void
    {
        $submission = $this->makeSubmission(['participants' => 5], 20, 'high');

        $this->assertSame('warning', $this->coherenceResult($submission)['result']);
    }

    public function test_a_low_confidence_count_never_flags_anyone(): void
    {
        $submission = $this->makeSubmission(['participants' => 40], 12, 'low');

        $this->assertSame('warning', $this->coherenceResult($submission)['result']);
    }

    public function test_a_submission_without_any_declared_count_is_not_checked(): void
    {
        $submission = $this->makeSubmission(['note' => 'RAS'], 12, 'high');

        $result = $this->coherenceResult($submission);

        $this->assertSame('pass', $result['result']);
        $this->assertSame('no_declared_count', $result['details']['reason']);
    }

    /**
     * Mode démo : aucun comptage disponible. Le contrôle doit dire
     * honnêtement qu'il n'a pas pu vérifier, et surtout ne jamais bloquer.
     */
    public function test_an_unavailable_estimate_warns_instead_of_flagging(): void
    {
        $submission = $this->makeSubmission(['participants' => 40], null, null);

        $result = $this->coherenceResult($submission);

        $this->assertSame('warning', $result['result']);
        $this->assertSame('estimate_unavailable', $result['details']['reason']);
    }

    /**
     * Le champ numérique explicitement désigné par le formulaire prime sur
     * la reconnaissance par intitulé — c'est la seule source configurée,
     * donc la seule certaine.
     */
    public function test_the_forms_configured_value_field_is_used_first(): void
    {
        $form = $this->makeForm('nb_forme');
        $submission = $this->makeSubmission(['nb_forme' => 40, 'participants' => 12], 12, 'high', $form);

        $result = $this->coherenceResult($submission);

        $this->assertSame('flagged', $result['result']);
        $this->assertSame(40, $result['details']['declared']);
    }

    public function test_a_beneficiary_named_field_is_recognised_without_configuration(): void
    {
        $submission = $this->makeSubmission(['nombre_beneficiaires' => 40], 10, 'high');

        $result = $this->coherenceResult($submission);

        $this->assertSame('flagged', $result['result']);
        $this->assertSame(40, $result['details']['declared']);
    }

    /**
     * data_json est parfois stocké doublement encodé (quirk historique de
     * submitData()/syncBatch()) — le contrôle doit s'en accommoder comme le
     * fait déjà l'extraction de KPI.
     */
    public function test_a_double_encoded_payload_is_still_read(): void
    {
        $submission = $this->makeSubmission([], null, null);
        $submission->forceFill(['data_json' => json_encode(['participants' => 40])])->save();

        $submission = FieldSubmission::find($submission->id);
        $submission->photo_headcount_estimate = 12;
        $submission->photo_headcount_confidence = 'high';
        $submission->save();

        $this->assertSame('flagged', $this->coherenceResult($submission)['result']);
    }
}
