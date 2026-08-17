<?php

namespace App\Jobs;

use App\Models\AIRecommendation;
use App\Models\Risk;
use App\Services\AIService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Module 3 — moteur de recommandation. Dès qu'un risque passe orange (HIGH)
 * ou rouge (CRITICAL), on interroge la base de connaissances historique de
 * l'organisation et, si un risque similaire y a déjà été RÉELLEMENT résolu,
 * on injecte une carte de recommandation à l'écran du coordinateur :
 * « Lors du projet Y, ce risque a été résolu par [Action]. Souhaitez-vous
 * appliquer cette mesure ? »
 *
 * Distinct de GenerateRiskMitigationPlanJob, avec lequel il coexiste sans le
 * remplacer : celui-là remplit Risk::mitigation une fois pour toutes à la
 * création (tout risque, quel que soit son niveau), celui-ci propose au
 * coordinateur une mesure éprouvée sur laquelle il doit se prononcer, et
 * seulement pour les risques devenus graves. Les deux peuvent donc coexister
 * sur un même risque sans que l'un écrase l'autre — la carte n'écrit rien
 * dans Risk::mitigation tant que le coordinateur ne l'a pas acceptée
 * (RiskController::applyRecommendation()).
 *
 * Aucune carte n'est créée s'il n'existe pas de résolution passée : une
 * recommandation « historique » inventée serait pire qu'une absence de
 * recommandation.
 */
class GenerateRiskMitigationRecommendationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Marqueur de source partagé avec RiskController (clé de déduplication
     * de AIRecommendation::upsertFor, et de la levée de la carte quand le
     * risque redescend ou se clôt).
     */
    public const SOURCE_TYPE = 'risk_mitigation';

    public function __construct(private readonly int $riskId)
    {
    }

    public function handle(AIService $aiService, NotificationService $notifications): void
    {
        $risk = Risk::with('project')->find($this->riskId);

        // Le risque a pu être clôturé, atténué ou réévalué à la baisse entre
        // le dispatch et l'exécution : on revérifie la condition au lieu de
        // la tenir pour acquise.
        if (!$risk || !$risk->project || !$this->stillNeedsRecommendation($risk)) {
            return;
        }

        $suggestion = $aiService->recommendMitigationFromHistory($risk);

        if ($suggestion === null) {
            return;
        }

        $level = $risk->getRiskLevel();
        $description = $this->buildCardText($risk, $suggestion);

        $recommendation = AIRecommendation::upsertFor(
            $risk->project,
            'risk_alert',
            self::SOURCE_TYPE,
            $risk->id,
            'Mesure déjà éprouvée sur un risque similaire',
            $description,
            $level,
            $suggestion['confidence'],
            [
                'risk_id' => $risk->id,
                'risk_title' => $risk->title ?? $risk->description,
                'risk_level' => $level,
                'risk_category' => $risk->category,
                'recommended_action' => $suggestion['recommended_action'],
                'source_risk_id' => $suggestion['source_risk_id'],
                'source_risk_title' => $suggestion['source_risk_title'],
                'source_project_id' => $suggestion['source_project_id'],
                'source_project_name' => $suggestion['source_project_name'],
                'resolution_note' => $suggestion['resolution_note'],
            ]
        );

        // Même règle que ScanProjectPredictions::notifyIfNewAndSevere() : on
        // ne notifie que sur une carte réellement NOUVELLE. Une mise à jour
        // en place (le risque a encore bougé, la recommandation est
        // recalculée) ne doit pas renotifier tout le monde.
        if (!$recommendation->wasRecentlyCreated) {
            return;
        }

        $notifications->notifyOrgRoles(
            $risk->project,
            ['coordinator', 'se_manager'],
            'ai_suggestion',
            'Recommandation IA sur un risque',
            $description,
            "/risks?project={$risk->project_id}&risk={$risk->id}",
            ['risk_id' => $risk->id, 'project_id' => $risk->project_id, 'recommendation_id' => $recommendation->id]
        );
    }

    /**
     * Orange/rouge au sens du cahier des charges = HIGH ou CRITICAL, soit le
     * seuil HIGH_THRESHOLD du modèle Risk (source de vérité unique, jamais
     * un nombre recopié ici). Un risque déjà atténué ou clôturé n'a plus
     * besoin qu'on propose de le traiter.
     */
    private function stillNeedsRecommendation(Risk $risk): bool
    {
        return $risk->score >= Risk::HIGH_THRESHOLD
            && !in_array($risk->status, ['mitigated', 'closed'], true);
    }

    private function buildCardText(Risk $risk, array $suggestion): string
    {
        $subject = $risk->title ?: $risk->description;
        $pastProject = $suggestion['source_project_name']
            ? "Lors du projet « {$suggestion['source_project_name']} »"
            : 'Sur un projet précédent';

        // L'action vient soit d'une note saisie à la main, soit d'une
        // reformulation par le modèle : ni l'une ni l'autre ne garantit une
        // ponctuation finale, et sans elle la phrase se collerait à la
        // question qui suit.
        $action = rtrim(trim($suggestion['recommended_action']), '.');

        return "Risque {$risk->category} détecté sur « {$subject} ». "
            . "{$pastProject}, un risque similaire (« {$suggestion['source_risk_title']} ») a été résolu par : "
            . "{$action}. Souhaitez-vous appliquer cette mesure ?";
    }
}
