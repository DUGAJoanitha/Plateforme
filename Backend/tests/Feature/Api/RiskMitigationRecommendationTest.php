<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateRiskMitigationRecommendationJob;
use App\Models\AIRecommendation;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Module 3 — moteur de recommandation. Un risque qui passe orange (HIGH) ou
 * rouge (CRITICAL) fait consulter la base de connaissances historique de
 * l'organisation, et une carte de recommandation apparaît à l'écran du
 * coordinateur — mais UNIQUEMENT si un risque similaire y a réellement été
 * résolu. Ces tests verrouillent surtout les cas où la carte ne doit PAS
 * exister : c'est là que le module deviendrait dangereux (recommandation
 * inventée, ou tirée de l'expérience d'une autre organisation).
 */
class RiskMitigationRecommendationTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private User $coordinator;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
    }

    private function resolvedLogisticsRisk(?Project $project = null): Risk
    {
        return Risk::factory()->create([
            'project_id' => ($project ?? $this->project)->id,
            'category' => 'Logistique',
            'title' => 'Retard de livraison de kits sanitaires',
            'status' => 'closed',
            'closed_at' => now()->subDays(10),
            'resolution_note' => 'Commande passée trois semaines à l\'avance auprès d\'un fournisseur local.',
        ]);
    }

    private function declareRisk(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        return $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Retard de livraison de matériel médical',
            'description' => 'Le fournisseur annonce une rupture de stock.',
            'category' => 'Logistique',
            'probability' => 4,
            'impact' => 4,
            ...$overrides,
        ]);
    }

    private function pendingCards(): \Illuminate\Database\Eloquent\Collection
    {
        return AIRecommendation::where('source_type', GenerateRiskMitigationRecommendationJob::SOURCE_TYPE)
            ->whereNull('read_at')
            ->get();
    }

    public function test_a_high_risk_creates_a_recommendation_card_from_a_past_resolution(): void
    {
        $resolved = $this->resolvedLogisticsRisk();

        $this->declareRisk()->assertStatus(201);

        $cards = $this->pendingCards();
        $this->assertCount(1, $cards);

        $content = json_decode($cards->first()->content, true);
        $this->assertSame($resolved->id, $content['source_risk_id']);
        $this->assertSame($this->project->name, $content['source_project_name']);
        $this->assertStringContainsString('Souhaitez-vous appliquer cette mesure ?', $content['description']);
        $this->assertStringContainsString('Commande passée trois semaines à l\'avance', $content['recommended_action']);
    }

    public function test_no_card_is_created_without_any_past_resolution(): void
    {
        $this->declareRisk()->assertStatus(201);

        $this->assertCount(0, $this->pendingCards());
    }

    /**
     * Le cœur du module : une recommandation « historique » ne doit jamais
     * être fabriquée. Sans note de résolution renseignée, l'historique ne
     * dit rien d'exploitable, donc pas de carte.
     */
    public function test_a_closed_risk_without_a_resolution_note_produces_no_card(): void
    {
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'category' => 'Logistique',
            'status' => 'closed',
            'closed_at' => now()->subDay(),
            'resolution_note' => null,
        ]);

        $this->declareRisk()->assertStatus(201);

        $this->assertCount(0, $this->pendingCards());
    }

    public function test_a_resolution_from_another_organisation_is_never_used(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);
        $this->resolvedLogisticsRisk($otherProject);

        $this->declareRisk()->assertStatus(201);

        $this->assertCount(0, $this->pendingCards());
    }

    public function test_a_resolution_from_another_project_of_the_same_organisation_is_used(): void
    {
        $sibling = Project::factory()->create(['org_id' => $this->org->id, 'name' => 'Projet Santé Nord']);
        $this->resolvedLogisticsRisk($sibling);

        $this->declareRisk()->assertStatus(201);

        $content = json_decode($this->pendingCards()->first()->content, true);
        $this->assertSame('Projet Santé Nord', $content['source_project_name']);
    }

    /**
     * Le cahier des charges parle explicitement d'orange OU rouge : un
     * risque moyen (score 9 < HIGH_THRESHOLD) ne mobilise pas l'expérience
     * passée de toute l'organisation.
     */
    public function test_a_risk_below_the_orange_threshold_creates_no_card(): void
    {
        $this->resolvedLogisticsRisk();

        $this->declareRisk(['probability' => 3, 'impact' => 3])->assertStatus(201);

        $this->assertCount(0, $this->pendingCards());
    }

    public function test_a_risk_reevaluated_up_to_orange_creates_the_card(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk(['probability' => 2, 'impact' => 2])->assertStatus(201);
        $this->assertCount(0, $this->pendingCards());

        $risk = Risk::where('title', 'Retard de livraison de matériel médical')->firstOrFail();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/risks/{$risk->id}", ['probability' => 4, 'impact' => 4])->assertStatus(200);

        $this->assertCount(1, $this->pendingCards());
    }

    public function test_the_card_is_lifted_when_the_risk_is_mitigated(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk()->assertStatus(201);
        $this->assertCount(1, $this->pendingCards());

        $risk = Risk::where('title', 'Retard de livraison de matériel médical')->firstOrFail();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'mitigated'])->assertStatus(200);

        $this->assertCount(0, $this->pendingCards());
    }

    public function test_the_card_is_lifted_when_the_risk_drops_below_the_threshold(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk()->assertStatus(201);

        $risk = Risk::where('title', 'Retard de livraison de matériel médical')->firstOrFail();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/risks/{$risk->id}", ['probability' => 1, 'impact' => 2])->assertStatus(200);

        $this->assertCount(0, $this->pendingCards());
    }

    public function test_the_endpoint_lists_pending_cards_for_the_project(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk()->assertStatus(201);

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/risks/mitigation-recommendations");

        $response->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertStringContainsString('Souhaitez-vous appliquer cette mesure ?', $response->json('data.0.description'));
        $this->assertNotNull($response->json('data.0.risk_id'));
    }

    public function test_applying_the_recommendation_writes_it_into_the_mitigation_plan(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk()->assertStatus(201);

        $risk = Risk::where('title', 'Retard de livraison de matériel médical')->firstOrFail();
        $previousPlan = $risk->mitigation;

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/risks/{$risk->id}/apply-recommendation")->assertStatus(200);

        $mitigation = $risk->fresh()->mitigation;
        $this->assertStringContainsString('Commande passée trois semaines à l\'avance', $mitigation);
        // Le plan généré à la création n'est jamais perdu au passage.
        $this->assertStringContainsString($previousPlan, $mitigation);
        $this->assertCount(0, $this->pendingCards());
    }

    public function test_dismissing_the_recommendation_leaves_the_risk_untouched(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk()->assertStatus(201);

        $risk = Risk::where('title', 'Retard de livraison de matériel médical')->firstOrFail();
        $previousPlan = $risk->mitigation;

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/risks/{$risk->id}/dismiss-recommendation")->assertStatus(200);

        $this->assertSame($previousPlan, $risk->fresh()->mitigation);
        $this->assertCount(0, $this->pendingCards());
    }

    public function test_applying_twice_is_rejected_rather_than_duplicated(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk()->assertStatus(201);

        $risk = Risk::where('title', 'Retard de livraison de matériel médical')->firstOrFail();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/risks/{$risk->id}/apply-recommendation")->assertStatus(200);
        $this->postJson("/api/v1/risks/{$risk->id}/apply-recommendation")->assertStatus(404);
    }

    public function test_an_accountant_cannot_apply_a_recommendation(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk()->assertStatus(201);

        $risk = Risk::where('title', 'Retard de livraison de matériel médical')->firstOrFail();
        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);

        Sanctum::actingAs($accountant, ['*']);
        $this->postJson("/api/v1/risks/{$risk->id}/apply-recommendation")->assertStatus(403);
    }

    public function test_the_coordinator_is_notified_once_when_the_card_appears(): void
    {
        $this->resolvedLogisticsRisk();
        $this->declareRisk()->assertStatus(201);

        $this->assertSame(
            1,
            Notification::where('user_id', $this->coordinator->id)->where('type', 'ai_suggestion')->count()
        );
    }
}
