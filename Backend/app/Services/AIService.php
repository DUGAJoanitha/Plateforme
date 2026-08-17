<?php

namespace App\Services;

use App\Exceptions\ProjectTypeRequiredException;
use App\Models\Activity;
use App\Models\BudgetForecast;
use App\Models\BudgetLine;
use App\Models\Goal;
use App\Models\KPI;
use App\Models\Project;
use App\Models\AIRecommendation;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class AIService
{
    protected ?string $provider;
    protected string $apiKey;
    protected string $model;
    protected bool $useMock;

    /**
     * Module 4 — microservice de détection d'objets (YOLOv8) optionnel, voir
     * config/services.php. Volontairement indépendant de $provider/$useMock :
     * un déploiement peut n'avoir QUE le détecteur (comptage + visages
     * fiables, hors ligne, sans coût par appel) et aucune clé LLM, ou
     * l'inverse.
     */
    protected ?string $detectorUrl;

    public function __construct()
    {
        $geminiKey = config('services.gemini.key', '');
        $openaiKey = config('services.openai.key', '');
        $this->detectorUrl = config('services.vision.detector_url') ?: null;

        if (!empty($geminiKey)) {
            $this->provider = 'gemini';
            $this->apiKey = $geminiKey;
            $this->model = config('services.gemini.model', 'gemini-flash-latest');
        } elseif (!empty($openaiKey)) {
            $this->provider = 'openai';
            $this->apiKey = $openaiKey;
            $this->model = 'gpt-4o-mini';
        } else {
            $this->provider = null;
            $this->apiKey = '';
            $this->model = '';
        }

        $this->useMock = $this->provider === null;
    }

    /**
     * Read-only status for the Settings page: which provider (if any) is
     * actually configured, versus the mock fallback every AIService method
     * silently uses when no API key is set (see the constructor above).
     */
    public function status(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model ?: null,
            'mock' => $this->useMock,
            // Module 4 — un détecteur d'objets dédié (YOLOv8) change ce que
            // le comptage de bénéficiaires et le floutage RGPD savent faire,
            // indépendamment du fournisseur LLM : la page Paramètres doit
            // pouvoir le dire. Jamais l'URL elle-même (infrastructure
            // interne), seulement sa présence.
            'object_detector' => $this->detectorUrl !== null,
        ];
    }

    /**
     * Résumé factuel et concis (2-4 phrases) de l'état d'avancement d'une
     * activité, sur le modèle : "L'activité [nom] est à [X]%, [en retard de
     * N jours / à jour / en avance], [principal blocage identifié si
     * applicable]." Le blocage n'est jamais inventé : il n'est mentionné que
     * si les données réelles (statut bloqué, dépendance non terminée, ou
     * stagnation de l'avancement dans l'historique) le montrent — voir
     * buildActivityReportFacts(), qui fait ce calcul déterministe une seule
     * fois, en mode mock comme avec un vrai provider.
     */
    public function generateActivityReport(Activity $activity): string
    {
        $facts = $this->buildActivityReportFacts($activity);

        if ($this->useMock) {
            return $this->mockActivityReport($facts);
        }

        $systemPrompt = "Génère un résumé factuel et concis (2-4 phrases) de l'état d'avancement de cette activité, "
            . "sur ce modèle : 'L'activité [nom] est à [X]%, [en retard de N jours / à jour / en avance], "
            . "[principal blocage identifié si applicable].' N'invente pas de blocage si l'historique ne montre pas "
            . "de stagnation réelle du pourcentage d'avancement.";

        $result = $this->callAI($systemPrompt, json_encode($facts), 300);

        if ($result['failed']) {
            return $this->mockActivityReport($facts);
        }

        return trim($result['response']);
    }

    /**
     * All facts computed from real data only — nothing here is guessed. The
     * "blockage" is null unless one of three concrete signals is present:
     * status explicitly 'blocked', an unfinished dependency (isBlocked()), or
     * no progress change recorded in the last 14 days on a still-open activity.
     */
    private function buildActivityReportFacts(Activity $activity): array
    {
        $activity->loadMissing('progressHistories');

        $lastChangeAt = $activity->progressHistories->first()?->changed_at ?? $activity->created_at;
        $daysSinceLastChange = $lastChangeAt ? (int) $lastChangeAt->diffInDays(now()) : null;

        $delayStatus = 'on_track';
        $delayDays = 0;

        if ($activity->isDelayed()) {
            $delayStatus = 'late';
            $delayDays = (int) $activity->end_date->diffInDays(now());
        } elseif ($activity->status === 'completed' && $activity->end_date) {
            if ($activity->updated_at->gt($activity->end_date)) {
                $delayStatus = 'late';
                $delayDays = (int) $activity->end_date->diffInDays($activity->updated_at);
            } else {
                $delayStatus = 'ahead';
            }
        }

        $blockage = null;
        if ($activity->status === 'blocked') {
            $blockage = 'activité marquée comme bloquée';
        } elseif ($activity->isBlocked()) {
            $dependency = Activity::find($activity->depends_on);
            $blockage = $dependency
                ? "dépend de l'activité « {$dependency->name} », non terminée"
                : 'dépendance non terminée';
        } elseif (
            !in_array($activity->status, ['completed', 'cancelled'], true)
            && $daysSinceLastChange !== null
            && $daysSinceLastChange >= 14
        ) {
            $blockage = "aucune progression enregistrée depuis {$daysSinceLastChange} jours";
        }

        return [
            'name' => $activity->name,
            'progress' => $activity->progress,
            'delay_status' => $delayStatus,
            'delay_days' => $delayDays,
            'blockage' => $blockage,
        ];
    }

    private function mockActivityReport(array $facts): string
    {
        $delayPhrase = match ($facts['delay_status']) {
            'late' => "en retard de {$facts['delay_days']} jour" . ($facts['delay_days'] > 1 ? 's' : ''),
            'ahead' => 'en avance',
            default => 'à jour',
        };

        $sentence = "L'activité {$facts['name']} est à {$facts['progress']}%, {$delayPhrase}";
        $sentence .= $facts['blockage'] ? ", {$facts['blockage']}." : '.';

        return $sentence;
    }

    /**
     * Analyse complète d'un projet et génère des recommandations.
     */
    public function analyzeProject(Project $project): array
    {
        $project->load(['activities', 'kpis', 'budgetLines', 'risks']);

        $analysis = $this->buildProjectAnalysis($project);

        if ($this->useMock) {
            return $this->mockAnalysis($project, $analysis);
        }

        return $this->callOpenAI($analysis, 'analysis');
    }

    /**
     * Prédiction du score de risque basée sur les données du projet.
     */
    public function predictRisks(Project $project): array
    {
        $project->load(['activities', 'budgetLines', 'risks']);

        // Calcul algorithme de risque (règles métier)
        $score = $this->calculateRiskScore($project);
        $factors = $this->identifyRiskFactors($project);

        return [
            'risk_score'   => round($score, 1),
            'risk_level'   => $this->getRiskLevel($score),
            'risk_factors' => $factors,
            'predicted_at' => now()->toISOString(),
        ];
    }

    /**
     * "Risque élevé d'échec du projet : 82%" (cahier des charges 5.6,
     * exemple 1) — the same qualifier used everywhere else for risk_score
     * (getRiskLevel(): LOW/MEDIUM/HIGH/CRITICAL), just phrased as the
     * headline sentence a coordinator reads on the dashboard instead of a
     * bare number. Returns null below MEDIUM — a healthy project doesn't
     * need a standing "risk of failure" recommendation cluttering the list.
     */
    public function describeFailureRisk(float $riskScore, string $riskLevel): ?string
    {
        $qualifier = match ($riskLevel) {
            'CRITICAL' => 'critique',
            'HIGH' => 'élevé',
            'MEDIUM' => 'modéré',
            default => null,
        };

        return $qualifier ? "Risque {$qualifier} d'échec du projet : " . round($riskScore) . '%' : null;
    }

    /**
     * A6 — brouillon de synthèse narrative pour un rapport (contexte,
     * avancées, difficultés, perspectives), inséré en tête du rapport PDF
     * généré (ReportGenerationService). Toujours marqué "brouillon — à
     * relire" côté template, jamais envoyé au bailleur sans relecture
     * humaine. Strictement contraint aux chiffres déjà calculés dans
     * $stats/$difficulties — le prompt lui interdit explicitement d'inventer
     * un chiffre qui n'y figure pas, même style de garde-fou que
     * generateActivityReport()/buildActivityReportFacts() (jamais de fait
     * inventé, seulement une reformulation d'un fait déjà calculé).
     */
    public function generateReportNarrative(Project $project, array $stats, array $difficulties): string
    {
        if ($this->useMock) {
            return $this->mockReportNarrative($project, $stats, $difficulties);
        }

        $systemPrompt = "Tu rédiges le brouillon d'une synthèse de rapport d'avancement pour une ONG, à destination d'un bailleur. "
            . "Rédige 3 à 4 paragraphes courts et professionnels : (1) contexte bref du projet, (2) avancées concrètes, "
            . "(3) difficultés rencontrées s'il y en a, (4) perspectives. "
            . "N'invente JAMAIS un chiffre, un fait ou une date qui n'est pas explicitement fourni dans les données ci-dessous — "
            . "reformule et mets en contexte les chiffres fournis, ne calcule ni n'estime rien de nouveau. "
            . 'Style factuel, jamais promotionnel ni exagéré.';

        $payload = [
            'project_name' => $project->name,
            'stats' => $stats,
            'difficulties' => $difficulties,
        ];

        $result = $this->callAI($systemPrompt, json_encode($payload, JSON_UNESCAPED_UNICODE), 700);

        if ($result['failed']) {
            return $this->mockReportNarrative($project, $stats, $difficulties);
        }

        return trim($result['response']);
    }

    /**
     * Deterministic fallback (mock mode or a failed LLM call) — plain
     * sentences built directly from $stats/$difficulties, same "never
     * invent a fact" guarantee as the LLM path, just without the prose polish.
     */
    private function mockReportNarrative(Project $project, array $stats, array $difficulties): string
    {
        $paragraphs = [];

        $paragraphs[] = "Le projet \"{$project->name}\" est actuellement réalisé à {$stats['progress_pct']}% "
            . "(sur le plan physique) et a consommé {$stats['budget_pct']}% de son budget alloué.";

        $paragraphs[] = "{$stats['kpi_on_track']} indicateur(s) sur {$stats['kpi_total']} suivent leur trajectoire cible.";

        if ($stats['delayed_activities'] > 0 || !empty($difficulties)) {
            $diffText = !empty($difficulties) ? implode(' ', $difficulties) : '';
            $paragraphs[] = trim("{$stats['delayed_activities']} activité(s) accusent un retard à ce jour. {$diffText}");
        } else {
            $paragraphs[] = "Aucune activité en retard n'est signalée à ce jour.";
        }

        return implode("\n\n", $paragraphs);
    }

    /**
     * A2 — extraction automatique d'indicateurs depuis un texte libre (ex.
     * un commentaire "Nous avons distribué des kits à 45 femmes ce matin").
     * Retourne UNIQUEMENT des suggestions à faire valider par un humain
     * (KpiExtractionSuggestionController) — cette méthode elle-même n'écrit
     * jamais dans kpi_measures. Ne considère QUE les KPI déjà définis pour
     * ce projet ($kpis) — on ne devine jamais un indicateur qui n'existe pas.
     *
     * @param  \Illuminate\Support\Collection<int, KPI>  $kpis
     * @return array<int, array{kpi_id:int, value:float, confidence:float, excerpt:string}>
     */
    public function extractKpiValues(string $text, \Illuminate\Support\Collection $kpis): array
    {
        if ($kpis->isEmpty()) {
            return [];
        }

        if ($this->useMock) {
            return $this->mockExtractKpiValues($text, $kpis);
        }

        $systemPrompt = "Tu extrais des valeurs chiffrées d'indicateurs depuis un texte libre écrit par une équipe terrain ONG. "
            . "On te fournit le texte ET la liste EXACTE des indicateurs déjà définis pour ce projet (id, nom, unité). "
            . "N'associe une valeur QU'à un indicateur de cette liste — n'invente jamais un indicateur qui n'y figure pas, "
            . "et n'extrais une valeur que si le texte la mentionne clairement en rapport avec cet indicateur précis. "
            . "Réponds STRICTEMENT en JSON, sans texte autour ni bloc de code, au format : "
            . '{"extractions":[{"kpi_id":0,"value":0,"confidence":0.0,"excerpt":"..."}]}. '
            . 'Tableau vide si rien de fiable à extraire — ne force jamais une extraction incertaine.';

        $userContent = json_encode([
            'texte' => $text,
            'indicateurs_du_projet' => $kpis->map(fn (KPI $k) => ['id' => $k->id, 'nom' => $k->name, 'unite' => $k->unit])->values(),
        ], JSON_UNESCAPED_UNICODE);

        $result = $this->callAI($systemPrompt, $userContent, 400);
        if ($result['failed']) {
            return $this->mockExtractKpiValues($text, $kpis);
        }

        $decoded = json_decode($this->stripCodeFences($result['response']), true);
        $extractions = $decoded['extractions'] ?? null;
        if (!is_array($extractions)) {
            return $this->mockExtractKpiValues($text, $kpis);
        }

        $validKpiIds = $kpis->pluck('id')->all();

        return collect($extractions)
            ->filter(fn ($e) => isset($e['kpi_id'], $e['value']) && in_array($e['kpi_id'], $validKpiIds, true))
            ->map(fn ($e) => [
                'kpi_id' => (int) $e['kpi_id'],
                'value' => (float) $e['value'],
                'confidence' => (float) ($e['confidence'] ?? 0.6),
                'excerpt' => (string) ($e['excerpt'] ?? $text),
            ])
            ->values()
            ->all();
    }

    /**
     * Deterministic fallback: for each KPI-name keyword found in the text,
     * claims the NEAREST numeric token (by word distance, either
     * direction) — not just "any number that co-occurs somewhere nearby",
     * which would misattribute "45 femmes et 30 hommes" (a real ambiguity
     * a wide window alone can't resolve). If two keywords compete for the
     * same number, the closer one wins.
     */
    private function mockExtractKpiValues(string $text, \Illuminate\Support\Collection $kpis): array
    {
        $stopwords = ['de', 'des', 'du', 'le', 'la', 'les', 'et', 'à', 'au', 'aux', 'un', 'une', 'ce', 'ces', 'ont', 'a', 'été', 'sont', 'pour', 'avec', 'dans', 'nous', 'avons', 'ont'];

        $rawWords = preg_split('/\s+/u', trim($text)) ?: [];
        $words = array_map(fn ($w) => mb_strtolower(preg_replace('/[^\p{L}\d]/u', '', $w)), $rawWords);

        $numberPositions = [];
        foreach ($words as $i => $w) {
            if ($w !== '' && ctype_digit($w)) {
                $numberPositions[$i] = (int) $w;
            }
        }
        if (empty($numberPositions)) {
            return [];
        }

        $claims = [];
        foreach ($kpis as $kpi) {
            $kpiWords = array_values(array_filter(
                preg_split('/\s+/u', mb_strtolower(preg_replace('/[^\p{L}\s]/u', ' ', $kpi->name))) ?: [],
                fn ($w) => mb_strlen($w) >= 4 && !in_array($w, $stopwords, true)
            ));
            if (empty($kpiWords)) {
                continue;
            }

            foreach ($words as $i => $w) {
                if ($w === '' || !in_array($w, $kpiWords, true)) {
                    continue;
                }

                $nearestPos = null;
                $nearestDist = null;
                foreach ($numberPositions as $pos => $num) {
                    $dist = abs($pos - $i);
                    if ($nearestDist === null || $dist < $nearestDist) {
                        $nearestDist = $dist;
                        $nearestPos = $pos;
                    }
                }
                if ($nearestPos === null || $nearestDist > 6) {
                    continue;
                }

                if (!isset($claims[$nearestPos]) || $claims[$nearestPos]['distance'] > $nearestDist) {
                    $claims[$nearestPos] = ['kpi' => $kpi, 'distance' => $nearestDist];
                }
            }
        }

        $results = [];
        foreach ($claims as $pos => $claim) {
            $results[] = [
                'kpi_id' => $claim['kpi']->id,
                'value' => (float) $numberPositions[$pos],
                'confidence' => max(0.3, 0.9 - $claim['distance'] * 0.15),
                'excerpt' => trim(implode(' ', array_slice($rawWords, max(0, $pos - 4), 9))),
            ];
        }

        return $results;
    }

    /**
     * A1 — analyse de sentiment d'un retour texte libre (commentaire projet/
     * activité). Retourne un sentiment parmi positive/neutral/negative/tense
     * + une confiance 0-1. "tense" (tension) est distinct de "negative" —
     * un retour tendu (conflit, frustration exprimée) mérite une attention
     * différente d'un simple retour négatif factuel (ex. "le matériel est
     * arrivé en retard" est négatif mais pas tendu).
     */
    public function analyzeSentiment(string $text): array
    {
        if ($this->useMock) {
            return $this->mockSentiment($text);
        }

        $systemPrompt = 'Analyse le sentiment de ce retour terrain (commentaire d\'un membre d\'équipe ou d\'un bénéficiaire, en français). '
            . 'Réponds STRICTEMENT en JSON, sans texte autour ni bloc de code, au format : '
            . '{"sentiment":"positive|neutral|negative|tense","confidence":0.0}. '
            . '"tense" = tension ou conflit explicite (frustration envers une personne/une décision), distinct de "negative" qui est un simple constat factuel négatif (ex. un retard, une panne).';

        $result = $this->callAI($systemPrompt, $text, 150);

        if ($result['failed']) {
            return $this->mockSentiment($text);
        }

        $decoded = json_decode($this->stripCodeFences($result['response']), true);
        $sentiment = $decoded['sentiment'] ?? null;
        if (!in_array($sentiment, ['positive', 'neutral', 'negative', 'tense'], true)) {
            return $this->mockSentiment($text);
        }

        return ['sentiment' => $sentiment, 'confidence' => (float) ($decoded['confidence'] ?? 0.6)];
    }

    /**
     * Deterministic keyword-based fallback — a coarse but honest heuristic
     * (French keyword lists), never a guess dressed up as high-confidence:
     * confidence is deliberately capped at 0.5 here, well below what a real
     * LLM call would return, since a keyword match is a much weaker signal.
     */
    private function mockSentiment(string $text): array
    {
        $normalized = mb_strtolower($text);

        $tenseWords = ['conflit', 'inacceptable', 'scandaleux', 'refuse', 'colère', 'plainte', 'menace'];
        $negativeWords = ['problème', 'retard', 'panne', 'insuffisant', 'manque', 'difficile', 'échec', 'déçu', 'mauvais'];
        $positiveWords = ['merci', 'satisfait', 'content', 'excellent', 'réussi', 'bien', 'apprécie', 'félicitations'];

        foreach ($tenseWords as $word) {
            if (str_contains($normalized, $word)) {
                return ['sentiment' => 'tense', 'confidence' => 0.5];
            }
        }
        foreach ($negativeWords as $word) {
            if (str_contains($normalized, $word)) {
                return ['sentiment' => 'negative', 'confidence' => 0.5];
            }
        }
        foreach ($positiveWords as $word) {
            if (str_contains($normalized, $word)) {
                return ['sentiment' => 'positive', 'confidence' => 0.5];
            }
        }

        return ['sentiment' => 'neutral', 'confidence' => 0.4];
    }

    /**
     * "Prévision des retards" (5.6) — genuinely forward-looking, unlike
     * Activity::isDelayed()/ScanDetectedRisks (5.11), which only flag an
     * activity ONCE it has already passed its deadline. This catches one
     * that hasn't yet but is falling behind its own pace: more of its
     * allotted time has elapsed than the progress recorded so far — e.g. an
     * activity 20% done with 70% of its timeline already spent. Only flags
     * once at least half the timeline has passed (a small early lag is
     * normal and not worth surfacing) and the gap is at least 30 points.
     */
    public function isActivityTrendingLate(Activity $activity): ?array
    {
        if (in_array($activity->status, ['completed', 'cancelled'], true)) {
            return null;
        }
        if (!$activity->start_date || !$activity->end_date || $activity->isDelayed()) {
            return null;
        }

        $totalSpanDays = abs($activity->start_date->diffInDays($activity->end_date));
        if ($totalSpanDays <= 0) {
            return null;
        }

        $elapsedRatio = min(1.0, abs($activity->start_date->diffInDays(now())) / $totalSpanDays);
        $progressRatio = ($activity->progress ?? 0) / 100;
        $gap = $elapsedRatio - $progressRatio;

        if ($elapsedRatio < 0.5 || $gap < 0.3) {
            return null;
        }

        return [
            'elapsed_pct' => round($elapsedRatio * 100),
            'progress_pct' => round($progressRatio * 100),
        ];
    }

    /**
     * "Analyse prédictive des budgets" (5.6, exemple 2 : "Réduire les
     * dépenses logistiques de 15%") — per-BudgetLine refinement of
     * forecastBudget()'s project-wide burn-rate projection: projects this
     * line's spend to the project's end date at its current pace, and if
     * that exceeds the allocation, returns how much future spend would need
     * to shrink (rounded up to the nearest 5 points) to land back within
     * budget. Null if the line isn't on track to overshoot.
     */
    public function suggestBudgetLineReduction(BudgetLine $budgetLine, Project $project): ?array
    {
        if (!$project->start_date || (float) $budgetLine->spent <= 0) {
            return null;
        }

        $monthsElapsed = max(1, abs($project->start_date->diffInMonths(now())));
        $burnRate = (float) $budgetLine->spent / $monthsElapsed;

        $monthsTotal = $project->end_date
            ? max($monthsElapsed, abs($project->start_date->diffInMonths($project->end_date)))
            : $monthsElapsed;
        $monthsRemaining = max(0, $monthsTotal - $monthsElapsed);

        $projectedTotal = (float) $budgetLine->spent + ($burnRate * $monthsRemaining);

        if ($projectedTotal <= (float) $budgetLine->allocated) {
            return null;
        }

        $reductionPct = (int) (ceil((($projectedTotal - $budgetLine->allocated) / $projectedTotal) * 100 / 5) * 5);

        return [
            'reduction_pct' => min(100, $reductionPct),
            'projected_total' => round($projectedTotal, 2),
        ];
    }

    /**
     * Suggests budget lines for a project (category + estimated amount +
     * short justification), from its PROJECT TYPE (config/project_types.php
     * — Partie E: no longer the organisation's sector) and total budget. A
     * suggestion, never a direct BudgetLine — see BudgetSuggestion and
     * FinanceController::generateBudgetSuggestions/accept/reject.
     *
     * Rule-based (no LLM call needed): a standard NGO/institutional project
     * budget breakdown by category, as percentages of Project::budget_total.
     * Kept deterministic/rule-based even when an LLM provider is configured —
     * unlike the narrative contextualAnalyze() calls, a budget split needs to
     * be reproducible and auditable, not generative.
     *
     * @throws ProjectTypeRequiredException if the project has no project_type
     *         — never falls back to a generic/irrelevant suggestion.
     */
    public function generateBudgetSuggestion(Project $project): array
    {
        if (!$project->project_type) {
            throw new ProjectTypeRequiredException();
        }

        $total = (float) $project->budget_total;
        if ($total <= 0) {
            return [];
        }

        $typeLabel = $project->typePreset()['label'] ?? 'ce type de projet';

        $breakdown = [
            'Personnel' => 0.40,
            'Logistique' => 0.20,
            'Formation' => 0.10,
            'Suivi-Évaluation' => 0.10,
            'Communication' => 0.05,
            'Imprévus' => 0.15,
        ];

        return collect($breakdown)->map(fn ($share, $category) => [
            'category' => $category,
            'suggested_amount' => round($total * $share, 2),
            'justification' => sprintf(
                'Estimation basée sur une répartition standard (%d%% du budget total) pour un projet de type "%s".',
                $share * 100,
                $typeLabel
            ),
        ])->values()->all();
    }

    /**
     * Suggests potential risks for a project (title + category + estimated
     * probability/impact), one per risk_categories entry for the project's
     * TYPE (config/project_types.php — Partie E: no longer the organisation's
     * sector). A suggestion, never a direct Risk — see RiskSuggestion and
     * RiskController::generateSuggestions/accept/reject.
     *
     * Rule-based, same reasoning as generateBudgetSuggestion(): a starting
     * checklist of the risks any project of this type typically faces, not
     * a generative/creative task — reproducible and auditable.
     *
     * @throws ProjectTypeRequiredException if the project has no project_type
     *         — never falls back to a generic/irrelevant suggestion.
     */
    public function generateRiskSuggestions(Project $project): array
    {
        if (!$project->project_type) {
            throw new ProjectTypeRequiredException();
        }

        $preset = $project->typePreset();
        $typeLabel = $preset['label'] ?? 'ce type de projet';
        $categories = $preset['risk_categories'] ?? [];

        // Previously pure templating — one boilerplate "Risque {catégorie}
        // lié au type de projet" line per category, with no actual model
        // call and no awareness of the project's own name/description. Now
        // asks a real model for concrete, plausible risks grounded in known
        // failure patterns for this kind of intervention (seasonal access,
        // supplier delays, admin authorization lag, etc.), falling back to a
        // curated per-type list (mockRiskSuggestions) rather than the old
        // generic template when no model is available.
        if ($this->useMock) {
            return $this->mockRiskSuggestions($project, $typeLabel, $categories);
        }

        $systemPrompt = "Tu es un expert en gestion des risques pour des projets de développement/ONG. "
            . "On te donne le type d'un projet, ses catégories de risques habituelles, et son nom/description. "
            . "Propose 3 à 5 risques CONCRETS et RÉALISTES pour CE projet précis — jamais un risque générique "
            . "du type \"Risque Sécurité lié au type de projet\". Base-toi sur des causes plausibles et connues "
            . "pour ce type d'intervention (ex: saison des pluies bloquant un chantier ou l'accès à une zone, "
            . "délai d'autorisation administrative, rupture de la chaîne d'approvisionnement, insécurité locale, "
            . "faible taux de participation du public cible). Chaque catégorie proposée doit être l'une de celles "
            . "fournies dans categories_disponibles, jamais inventée. "
            . 'Réponds STRICTEMENT en JSON, sans texte autour ni bloc de code, sous la forme : '
            . '[{"title": "...", "category": "...", "probability": 1-5, "impact": 1-5, "justification": "..."}].';

        $userContent = json_encode([
            'type_projet' => $typeLabel,
            'categories_disponibles' => $categories,
            'nom_projet' => $project->name,
            'description_projet' => $project->description,
            'zone_geographique' => $project->geographic_zone,
        ], JSON_UNESCAPED_UNICODE);

        $result = $this->callAI($systemPrompt, $userContent, 600);

        if ($result['failed']) {
            return $this->mockRiskSuggestions($project, $typeLabel, $categories);
        }

        $parsed = json_decode($this->stripCodeFences($result['response']), true);
        if (!is_array($parsed) || empty($parsed)) {
            return $this->mockRiskSuggestions($project, $typeLabel, $categories);
        }

        return collect($parsed)
            ->filter(fn ($r) => is_array($r) && !empty($r['title']))
            ->map(fn ($r) => [
                'title' => $r['title'],
                'category' => in_array($r['category'] ?? null, $categories, true) ? $r['category'] : ($categories[0] ?? 'Opérationnel'),
                'probability' => max(1, min(5, (int) ($r['probability'] ?? 3))),
                'impact' => max(1, min(5, (int) ($r['impact'] ?? 3))),
                'justification' => $r['justification'] ?? '',
            ])->values()->all();
    }

    /**
     * Curated, per-project_type fallback used both in demo mode and when a
     * real model call fails — deliberately more specific than a one-line
     * generic template, grounded in failure patterns genuinely common to
     * each kind of NGO intervention (see config/project_types.php for the
     * type taxonomy). Falls back to the old generic per-category template
     * only if a type has no curated entries matching its own categories.
     */
    private function mockRiskSuggestions(Project $project, string $typeLabel, array $categories): array
    {
        $byType = [
            'intervention_terrain' => [
                ['title' => "Accès aux zones ciblées compromis en saison des pluies", 'category' => 'Climatique', 'probability' => 4, 'impact' => 4, 'justification' => "Les routes vers les zones d'intervention rurales deviennent souvent impraticables durant la saison des pluies, retardant la distribution ou le suivi terrain."],
                ['title' => 'Rupture de stock des intrants distribués aux bénéficiaires', 'category' => 'Logistique', 'probability' => 3, 'impact' => 4, 'justification' => 'Un fournisseur unique ou un délai de livraison sous-estimé peut interrompre la distribution en cours de projet.'],
                ['title' => 'Insécurité ou tensions locales limitant les déplacements des équipes', 'category' => 'Sécurité', 'probability' => 2, 'impact' => 5, 'justification' => "Les zones d'intervention terrain peuvent connaître des tensions ponctuelles nécessitant un plan de repli des équipes."],
            ],
            'infrastructure' => [
                ['title' => 'Retard de livraison du fournisseur principal de matériaux', 'category' => 'Fournisseur', 'probability' => 3, 'impact' => 4, 'justification' => "Les chantiers dépendent souvent d'un fournisseur principal dont tout retard se répercute directement sur le calendrier."],
                ['title' => 'Blocage des travaux par la saison des pluies', 'category' => 'Technique', 'probability' => 4, 'impact' => 4, 'justification' => "Les travaux de construction/réhabilitation (forages, bâtiments) sont fréquemment interrompus par la montée des eaux ou l'inaccessibilité du site en saison des pluies."],
                ['title' => 'Non-conformité aux normes techniques du bailleur', 'category' => 'Technique', 'probability' => 2, 'impact' => 4, 'justification' => 'Un contrôle qualité insuffisant en cours de chantier peut entraîner un rejet de la réception finale par le bailleur.'],
            ],
            'training' => [
                ['title' => 'Faible taux de présence des participants ciblés', 'category' => 'Opérationnel', 'probability' => 3, 'impact' => 3, 'justification' => 'Les contraintes agricoles/professionnelles locales réduisent souvent la disponibilité du public cible aux dates prévues.'],
                ['title' => 'Indisponibilité du formateur ou de la salle prévue', 'category' => 'Logistique', 'probability' => 2, 'impact' => 3, 'justification' => "L'absence d'un plan de secours pour l'intervenant ou le lieu peut retarder plusieurs sessions en cascade."],
            ],
            'research_evaluation' => [
                ['title' => 'Biais ou refus de participation des enquêtés', 'category' => 'Méthodologique', 'probability' => 3, 'impact' => 3, 'justification' => "Un taux de réponse faible ou non représentatif fragilise la validité des conclusions de l'étude."],
                ['title' => 'Approbation éthique retardée', 'category' => 'Éthique', 'probability' => 2, 'impact' => 4, 'justification' => "Le délai d'un comité d'éthique externe est rarement sous le contrôle direct de l'équipe projet."],
            ],
            'advocacy' => [
                ['title' => 'Message mal reçu par une partie prenante clé', 'category' => 'Réputationnel', 'probability' => 2, 'impact' => 4, 'justification' => "Une campagne de sensibilisation mal calibrée culturellement peut nuire à la crédibilité de l'ONG localement."],
                ['title' => 'Contexte politique défavorable à la mobilisation', 'category' => 'Politique', 'probability' => 2, 'impact' => 3, 'justification' => "Un changement d'agenda institutionnel peut réduire la disponibilité des décideurs ciblés par le plaidoyer."],
            ],
            'other' => [
                ['title' => 'Dépassement du budget alloué avant la fin du projet', 'category' => 'Financier', 'probability' => 3, 'impact' => 4, 'justification' => "Sans ligne de suivi dédiée, le rythme de consommation budgétaire peut dépasser l'avancement réel des activités."],
                ['title' => 'Retard cumulé sur le calendrier global du projet', 'category' => 'Opérationnel', 'probability' => 3, 'impact' => 3, 'justification' => "Plusieurs petits retards d'activités non anticipés peuvent s'accumuler et menacer la date de clôture."],
            ],
        ];

        $suggestions = array_values(array_filter(
            $byType[$project->project_type] ?? [],
            fn ($s) => in_array($s['category'], $categories, true)
        ));

        if (!empty($suggestions)) {
            return $suggestions;
        }

        return collect($categories)->map(fn ($category) => [
            'title' => "Risque {$category} lié au type de projet",
            'category' => $category,
            'probability' => 3,
            'impact' => 3,
            'justification' => sprintf(
                'Risque courant pour un projet de type "%s" — à valider et affiner selon le contexte réel du projet.',
                $typeLabel
            ),
        ])->values()->all();
    }

    /**
     * Suggests KPIs for a project (name + a placeholder target/unit to
     * refine) from its TYPE's kpi_templates (config/project_types.php — the
     * same config risk/budget suggestions already read, but which nothing
     * consumed for KPIs until now). A suggestion, never a direct KPI — see
     * KpiSuggestion and KPIController::generateSuggestions/acceptSuggestion/
     * rejectSuggestion, mirroring the risk-suggestion pipeline exactly.
     *
     * Rule-based like the other two suggestion generators: a starting
     * checklist of the metrics any project of this type typically tracks,
     * not a generative task. target_value/unit are deliberately generic
     * placeholders (100 / 'unité') since kpi_templates is just a name —
     * the coordinator sets the real target when accepting, same as they can
     * already override a risk suggestion's fields on accept.
     *
     * @throws ProjectTypeRequiredException if the project has no project_type
     *         — never falls back to a generic/irrelevant suggestion.
     */
    public function generateKpiSuggestions(Project $project): array
    {
        if (!$project->project_type) {
            throw new ProjectTypeRequiredException();
        }

        $preset = $project->typePreset();
        $typeLabel = $preset['label'] ?? 'ce type de projet';
        $templates = $preset['kpi_templates'] ?? [];

        return collect($templates)->map(fn ($name) => [
            'name' => $name,
            'unit' => 'unité',
            'target_value' => 100,
            'justification' => sprintf(
                'Indicateur courant pour un projet de type "%s" — ajustez la cible et l\'unité selon le contexte réel du projet.',
                $typeLabel
            ),
        ])->values()->all();
    }

    /**
     * Plan §I — suggère des activités concrètes pour atteindre un objectif
     * de niveau "Résultat Attendu" (le seul niveau qui a vocation à porter
     * des activités — voir ActivityController::store()). Grounded dans le
     * titre/description de CET objectif précis, pas seulement le type de
     * projet — deux objectifs du même type de projet donnent des activités
     * différentes si leurs libellés diffèrent. Jamais de date suggérée (le
     * coordinateur les fixe à l'acceptation, comme pour toute Activity).
     */
    public function suggestActivitiesForGoal(Goal $goal): array
    {
        $goal->loadMissing('project');
        $project = $goal->project;
        $preset = $project?->project_type ? $project->typePreset() : null;
        $typeLabel = $preset['label'] ?? null;

        if ($this->useMock) {
            return $this->mockActivitySuggestions($goal, $typeLabel);
        }

        $systemPrompt = "Tu es un expert en conception de projets de développement/ONG. On te donne un objectif "
            . "(\"Résultat Attendu\") d'un projet, avec sa description et le type de projet. Propose 3 à 5 activités "
            . "CONCRÈTES et RÉALISABLES pour atteindre CET objectif précis — jamais une activité générique type "
            . "\"Mettre en œuvre l'objectif\". Base-toi sur des activités réellement menées par des ONG pour ce genre "
            . "de résultat (ex: pour \"Améliorer l'accès à l'eau potable\", des activités comme le forage de puits, "
            . "la formation de comités de gestion de l'eau, la sensibilisation à l'hygiène). "
            . 'Réponds STRICTEMENT en JSON, sans texte autour ni bloc de code, sous la forme : '
            . '[{"name": "...", "description": "...", "justification": "..."}].';

        $userContent = json_encode([
            'objectif' => $goal->title,
            'description_objectif' => $goal->description,
            'type_projet' => $typeLabel,
            'nom_projet' => $project?->name,
        ], JSON_UNESCAPED_UNICODE);

        $result = $this->callAI($systemPrompt, $userContent, 600);

        if ($result['failed']) {
            return $this->mockActivitySuggestions($goal, $typeLabel);
        }

        $parsed = json_decode($this->stripCodeFences($result['response']), true);
        if (!is_array($parsed) || empty($parsed)) {
            return $this->mockActivitySuggestions($goal, $typeLabel);
        }

        return collect($parsed)
            ->filter(fn ($a) => is_array($a) && !empty($a['name']))
            ->map(fn ($a) => [
                'name' => $a['name'],
                'description' => $a['description'] ?? null,
                'justification' => $a['justification'] ?? '',
            ])->values()->all();
    }

    /**
     * Curated, per-project_type fallback — same reasoning as
     * mockRiskSuggestions(): more useful than a single generic line, without
     * needing a real model call. Genuinely common NGO activity patterns per
     * intervention type, not tailored to the goal's specific wording (a
     * real model call is what makes suggestions goal-specific — the mock
     * can only be type-specific).
     */
    private function mockActivitySuggestions(Goal $goal, ?string $typeLabel): array
    {
        $byType = [
            'intervention_terrain' => [
                ['name' => 'Cartographie et diagnostic des besoins dans la zone cible', 'description' => 'Recensement des ménages/bénéficiaires et évaluation des besoins prioritaires avant intervention.'],
                ['name' => 'Distribution des kits/intrants aux bénéficiaires', 'description' => "Organisation logistique de la distribution, avec listes d'émargement."],
                ['name' => 'Session de sensibilisation communautaire', 'description' => "Rencontre avec les leaders et bénéficiaires pour expliquer l'intervention et recueillir leur adhésion."],
            ],
            'infrastructure' => [
                ['name' => 'Étude technique et choix du site', 'description' => 'Évaluation technique préalable et validation du site avec les autorités locales.'],
                ['name' => 'Appel d\'offres et sélection du fournisseur/prestataire', 'description' => 'Consultation de plusieurs prestataires et sélection selon les critères qualité/prix.'],
                ['name' => 'Réalisation des travaux', 'description' => 'Exécution des travaux de construction/réhabilitation sous supervision technique.'],
                ['name' => 'Réception et contrôle qualité de l\'ouvrage', 'description' => 'Vérification de la conformité aux normes avant livraison officielle.'],
            ],
            'training' => [
                ['name' => 'Élaboration du contenu et du support de formation', 'description' => 'Conception pédagogique adaptée au public cible.'],
                ['name' => 'Recrutement/mobilisation des participants', 'description' => 'Identification et inscription du public cible selon les critères du projet.'],
                ['name' => 'Sessions de formation', 'description' => 'Déroulement des sessions selon le calendrier prévu.'],
                ['name' => 'Évaluation des acquis post-formation', 'description' => 'Test ou mise en situation pour mesurer les compétences acquises.'],
            ],
            'research_evaluation' => [
                ['name' => 'Conception méthodologique de l\'étude', 'description' => "Définition de l'échantillon, des outils de collecte et du protocole."],
                ['name' => 'Collecte de données terrain', 'description' => "Administration des enquêtes/entretiens auprès de l'échantillon ciblé."],
                ['name' => 'Analyse des données et rédaction du rapport', 'description' => 'Traitement statistique/qualitatif et restitution des résultats.'],
            ],
            'advocacy' => [
                ['name' => 'Élaboration du plan de plaidoyer et des messages clés', 'description' => 'Définition des cibles, messages et canaux de diffusion.'],
                ['name' => 'Rencontres avec les décideurs/parties prenantes', 'description' => 'Séances de plaidoyer direct auprès des autorités ou institutions ciblées.'],
                ['name' => 'Campagne de sensibilisation publique', 'description' => 'Diffusion des messages via les canaux choisis (radio, réseaux sociaux, presse).'],
            ],
            'other' => [
                ['name' => 'Planification détaillée de l\'activité', 'description' => "Définition des étapes, ressources et calendrier nécessaires pour atteindre l'objectif."],
                ['name' => 'Mise en œuvre sur le terrain', 'description' => "Exécution des actions prévues auprès des bénéficiaires."],
                ['name' => 'Suivi et reporting', 'description' => "Collecte des données de suivi pour mesurer la progression vers l'objectif."],
            ],
        ];

        $project = $goal->project;
        $activities = $byType[$project?->project_type] ?? $byType['other'];

        return collect($activities)->map(fn ($a) => [
            'name' => $a['name'],
            'description' => $a['description'],
            'justification' => sprintf(
                'Activité courante pour atteindre un objectif du type "%s" — à affiner selon le contexte réel de "%s".',
                $typeLabel ?? 'ce projet',
                $goal->title
            ),
        ])->values()->all();
    }

    /**
     * Generates a concrete, actionable mitigation plan for a risk — called
     * automatically right after a Risk is created (RiskController::store(),
     * RiskController::acceptSuggestion(), ScanDetectedRisks), so this field
     * is never left for a human to compose from scratch. Distinct from
     * buildRiskContext() (the conversational "✨ Analyser avec l'IA" widget,
     * which can also chat about a risk on request): this is a single silent
     * call whose result is saved directly into Risk::mitigation, so the
     * prompt asks for a short plan with no conversational framing, no
     * markdown, no "here's my recommendation" preamble.
     */
    public function generateMitigationPlan(Risk $risk): string
    {
        $similar = $this->findSimilarResolvedRisks($risk);

        if ($this->useMock) {
            return $this->mockMitigationPlan($risk, $similar);
        }

        $risk->loadMissing('project');

        $systemPrompt = "Tu es un assistant expert en gestion des risques pour des projets de développement. "
            . "On te donne un risque identifié (titre, catégorie, probabilité, impact, niveau). "
            . "Réponds UNIQUEMENT par un plan de mitigation concret et actionnable, en une à deux phrases courtes, "
            . "sans formule d'introduction ni de politesse, sans markdown — une recommandation directement exploitable, "
            . "du type \"Commander le matériel 2 semaines plus tôt\" pour un retard logistique. "
            . "Sois spécifique au contexte fourni, jamais générique. "
            . "A7/B5 : si des résolutions passées de risques similaires (même catégorie) sont fournies ci-dessous, "
            . "privilégie une suggestion qui s'en inspire explicitement (ex. \"Comme pour [titre], envisager : ...\") "
            . "plutôt qu'une recommandation générique — mais n'invente jamais une résolution passée qui n'est pas listée.";

        $userContent = json_encode([
            'projet' => $risk->project?->name,
            'titre' => $risk->title,
            'categorie' => $risk->category,
            'description' => $risk->description,
            'probabilite' => $risk->probability,
            'impact' => $risk->impact,
            'niveau' => $risk->getRiskLevel(),
            'resolutions_passees_similaires' => $similar->map(fn (Risk $r) => [
                'titre' => $r->title,
                'resolution' => $r->resolution_note,
            ])->all(),
        ], JSON_UNESCAPED_UNICODE);

        $result = $this->callAI($systemPrompt, $userContent, 200);

        return $result['failed'] ? $this->mockMitigationPlan($risk, $similar) : trim($result['response']);
    }

    /**
     * Moteur de recommandation (module 3) — interroge la base de
     * connaissances historique pour un risque qui vient de passer orange
     * (HIGH) ou rouge (CRITICAL), et retourne la mesure qui a réellement
     * résolu un risque similaire par le passé. Retourne `null` s'il n'existe
     * aucune résolution passée exploitable : une carte de recommandation ne
     * doit JAMAIS être affichée sur une expérience inventée — même règle
     * que estimateHeadcount()/extractInvoiceData(), qui préfèrent l'absence
     * de réponse à un chiffre fictif présenté comme réel.
     *
     * @return array{source_risk_id:int, source_risk_title:string, source_project_id:int, source_project_name:?string, resolution_note:string, recommended_action:string, confidence:float}|null
     */
    public function recommendMitigationFromHistory(Risk $risk): ?array
    {
        $similar = $this->findSimilarResolvedRisks($risk, 1)->first();

        if (!$similar) {
            return null;
        }

        $similar->loadMissing('project');

        // Une résolution issue du MÊME projet est plus transposable (même
        // terrain, mêmes fournisseurs, mêmes équipes) qu'une résolution
        // venue d'un autre projet de l'organisation — d'où la confiance plus
        // élevée. Jamais 1.0 : c'est une suggestion à valider par un humain.
        $confidence = $similar->project_id === $risk->project_id ? 0.75 : 0.6;

        return [
            'source_risk_id' => $similar->id,
            'source_risk_title' => $similar->title ?? $similar->description,
            'source_project_id' => $similar->project_id,
            'source_project_name' => $similar->project?->name,
            'resolution_note' => $similar->resolution_note,
            'recommended_action' => $this->adaptHistoricalResolution($risk, $similar),
            'confidence' => $confidence,
        ];
    }

    /**
     * Reformule la résolution passée en une action directement applicable au
     * risque courant. En mode démo (ou si l'appel échoue) on retourne la
     * note de résolution telle quelle : c'est une donnée réelle saisie par
     * un humain, jamais une invention — la dégradation ne perd que la
     * reformulation, pas la substance de la recommandation.
     */
    private function adaptHistoricalResolution(Risk $risk, Risk $similar): string
    {
        if ($this->useMock) {
            return $similar->resolution_note;
        }

        $systemPrompt = "Tu aides un coordinateur de projet ONG à réappliquer une mesure qui a déjà fonctionné. "
            . "On te donne un risque ACTUEL et la mesure qui a résolu un risque PASSÉ similaire. "
            . "Réponds UNIQUEMENT par la mesure à appliquer maintenant, en une phrase courte et actionnable, "
            . "sans markdown, sans préambule, sans politesse. Reste fidèle à la mesure passée : tu la transposes "
            . "au contexte actuel, tu n'en inventes jamais une autre.";

        $userContent = json_encode([
            'risque_actuel' => [
                'titre' => $risk->title,
                'categorie' => $risk->category,
                'description' => $risk->description,
                'niveau' => $risk->getRiskLevel(),
            ],
            'risque_passe' => [
                'titre' => $similar->title,
                'projet' => $similar->project?->name,
                'mesure_qui_a_fonctionne' => $similar->resolution_note,
            ],
        ], JSON_UNESCAPED_UNICODE);

        $result = $this->callAI($systemPrompt, $userContent, 150);

        return $result['failed'] ? $similar->resolution_note : trim($result['response']);
    }

    /**
     * A7/B5 — version simple du moteur de recommandations historiques :
     * même catégorie, résolu récemment, avec une note de résolution
     * renseignée. Pas de recherche sémantique/embeddings ici par choix
     * délibéré (voir le plan d'implémentation) — une correspondance par
     * catégorie suffit tant que l'historique est encore limité, et coûte
     * infiniment moins cher à construire/maintenir qu'un magasin de vecteurs.
     *
     * Restreint aux projets de la MÊME organisation : la base de
     * connaissances historique est celle de l'ONG, jamais celle des autres
     * locataires de la plateforme — sans ce filtre, un titre de risque et la
     * façon dont une autre organisation l'a résolu fuiteraient dans le plan
     * de mitigation affiché ici.
     */
    private function findSimilarResolvedRisks(Risk $risk, int $limit = 3): \Illuminate\Support\Collection
    {
        if (!$risk->exists) {
            return collect();
        }

        $risk->loadMissing('project');
        $orgId = $risk->project?->org_id;

        if ($orgId === null) {
            return collect();
        }

        return Risk::where('category', $risk->category)
            ->where('id', '!=', $risk->id)
            ->whereNotNull('resolution_note')
            ->whereHas('project', fn ($query) => $query->where('org_id', $orgId))
            ->orderByDesc('closed_at')
            ->limit($limit)
            ->get();
    }

    private function mockMitigationPlan(Risk $risk, ?\Illuminate\Support\Collection $similar = null): string
    {
        $mostRecent = $similar?->first();
        if ($mostRecent) {
            return "Comme pour le risque \"{$mostRecent->title}\", résolu en : {$mostRecent->resolution_note}. Souhaitez-vous explorer cette option ?";
        }

        return match ($risk->category) {
            'Logistique' => 'Anticiper la commande/livraison critique de 2 semaines et identifier un fournisseur de secours.',
            'Financier' => 'Geler les dépenses non essentielles sur cette ligne et solliciter un arbitrage budgétaire.',
            'Sécurité' => 'Renforcer les mesures de sécurité sur le terrain et prévoir un plan de repli pour les équipes.',
            'Ressources humaines' => 'Anticiper un recrutement ou une réaffectation avant que le poste ne devienne critique.',
            default => 'Mettre en place un suivi rapproché de ce risque et définir un point de contrôle sous 7 jours.',
        };
    }

    /**
     * Prévision budgétaire basée sur la tendance actuelle.
     */
    public function forecastBudget(Project $project, int $horizonMonths = 3): array
    {
        $project->load('budgetLines.expenses');

        $allocated  = $project->budgetLines->sum('allocated');
        $spent      = $project->budgetLines->sum('spent');
        $remaining  = $allocated - $spent;

        // Calcul du taux de consommation mensuel
        $startDate     = $project->start_date;
        $monthsElapsed = max(1, $startDate->diffInMonths(now()));
        $burnRate      = $spent / $monthsElapsed;

        $projectedSpend  = $spent + ($burnRate * $horizonMonths);
        $willOverBudget  = $projectedSpend > $allocated;
        $monthsUntilOut  = $burnRate > 0 ? $remaining / $burnRate : null;

        $result = [
            'current_spent'          => round($spent, 2),
            'budget_allocated'       => round($allocated, 2),
            'burn_rate_monthly'      => round($burnRate, 2),
            'projected_spend'        => round($projectedSpend, 2),
            'will_over_budget'       => $willOverBudget,
            'months_until_depleted'  => $monthsUntilOut ? round($monthsUntilOut, 1) : null,
            'horizon_months'         => $horizonMonths,
        ];

        // Persist a snapshot on every call so forecast drift/accuracy can be
        // reviewed over time instead of only ever seeing the latest computation.
        BudgetForecast::create([
            'project_id' => $project->id,
            'horizon_months' => $result['horizon_months'],
            'current_spent' => $result['current_spent'],
            'budget_allocated' => $result['budget_allocated'],
            'burn_rate_monthly' => $result['burn_rate_monthly'],
            'projected_spend' => $result['projected_spend'],
            'will_over_budget' => $result['will_over_budget'],
            'months_until_depleted' => $result['months_until_depleted'],
        ]);

        return $result;
    }

    /**
     * Backtest des prévisions budgétaires : relit les snapshots persistés
     * par forecastBudget() ci-dessus et mesure leur écart avec la réalité,
     * pour ne pas se contenter de faire confiance à la dernière prévision
     * sans jamais vérifier si les précédentes se sont avérées justes.
     *
     * Une prévision est "arrivée à échéance" quand created_at + horizon_months
     * est dépassé. Limite assumée : "actual_spend" est lu en direct (l'état
     * actuel des lignes budgétaires), pas un instantané pris exactement à la
     * date d'échéance — il n'existe pas de table d'historique de dépense par
     * date ; c'est la meilleure approximation disponible sans en créer une.
     */
    public function backtestBudgetForecasts(Project $project): array
    {
        $project->loadMissing('budgetLines');
        $actualSpend = (float) $project->budgetLines->sum('spent');

        $allForecasts = $project->budgetForecasts()->orderBy('created_at')->get();

        $matured = $allForecasts->filter(
            fn (BudgetForecast $f) => $f->created_at->copy()->addMonths($f->horizon_months)->lte(now())
        );

        $evaluated = $matured->map(function (BudgetForecast $f) use ($actualSpend) {
            $projected = (float) $f->projected_spend;
            $error = $projected > 0 ? abs($actualSpend - $projected) / $projected * 100 : null;

            return [
                'forecast_id' => $f->id,
                'created_at' => $f->created_at->toISOString(),
                'horizon_months' => $f->horizon_months,
                'matured_at' => $f->created_at->copy()->addMonths($f->horizon_months)->toISOString(),
                'projected_spend' => $projected,
                'actual_spend' => $actualSpend,
                'absolute_percentage_error' => $error !== null ? round($error, 1) : null,
            ];
        })->values();

        $errors = $evaluated->pluck('absolute_percentage_error')->filter(fn ($e) => $e !== null);

        return [
            'evaluated_count' => $evaluated->count(),
            'pending_count' => $allForecasts->count() - $evaluated->count(),
            'mean_absolute_percentage_error' => $errors->isNotEmpty() ? round($errors->avg(), 1) : null,
            'forecasts' => $evaluated->all(),
        ];
    }

    /**
     * Chat conversationnel avec l'IA — branché sur l'état réel de la base
     * (org de l'utilisateur, tous ses projets, ou un projet précis en drill-
     * down). Le system prompt explique la plateforme et le workflow une
     * fois pour toutes ; les données elles-mêmes sont reconstruites à
     * chaque appel (jamais mises en cache, jamais de paires question/
     * réponse pré-écrites) pour refléter l'état courant, pas un instantané
     * figé. Recentré sur son rôle : une question hors-plateforme reçoit un
     * refus poli qui ramène l'utilisateur au contexte du projet, plutôt
     * qu'une réponse générale de chatbot.
     */
    /**
     * $history : tour précédents de CETTE conversation (le frontend renvoie
     * les derniers messages affichés à l'écran — voir ai-assistant.vue) au
     * format [['role' => 'user'|'assistant', 'content' => string], ...],
     * plus ancien en premier. Sans ça, chaque message repartait de zéro pour
     * le modèle alors que l'UI affiche une conversation continue — une
     * question de suivi ("et le mois prochain ?") recevait une réponse sans
     * lien avec ce qui venait d'être dit.
     */
    public function chat(string $message, ?User $user = null, ?Project $project = null, array $history = []): array
    {
        if ($this->useMock) {
            return $this->mockChat($message, $project);
        }

        $systemPrompt = $this->buildPlatformSystemPrompt();
        $dataContext = $user ? $this->buildChatDataContext($user, $project) : [];

        $userContent = "DONNÉES ACTUELLES DE LA PLATEFORME (JSON, à utiliser pour répondre — ne pas les mentionner "
            . "littéralement comme un dump technique, les interpréter naturellement) :\n"
            . json_encode($dataContext, JSON_UNESCAPED_UNICODE)
            . "\n\nQuestion de l'utilisateur : {$message}";

        $result = $this->callAI($systemPrompt, $userContent, 700, $this->normalizeHistory($history));

        if ($result['failed']) {
            return ['response' => 'Le service IA est temporairement indisponible.', 'error' => true];
        }

        return [
            'response'    => $result['response'],
            'model'       => $result['model'],
            'tokens_used' => $result['tokens_used'],
        ];
    }

    /**
     * Instructions permanentes : ce qu'est la plateforme, son workflow, les
     * rôles, et comment se comporter. Volontairement DESCRIPTIF (le modèle
     * raisonne lui-même sur les données) plutôt qu'une liste de questions/
     * réponses figées — l'intelligence vient du modèle + des données
     * fraîches, pas d'un script.
     */
    private function buildPlatformSystemPrompt(): string
    {
        return <<<PROMPT
Tu es l'assistant IA intégré à NEXOVA, une plateforme de suivi-évaluation (S&E) pour ONG et programmes de développement.

CE QUE FAIT CONCRÈTEMENT LA PLATEFORME :
- Une Organisation gère plusieurs Projets/Programmes. Chaque Projet est structuré en Objectifs (Goals), eux-mêmes découpés en Activités assignées à un ou plusieurs responsables, avec dates de début/échéance, statut (en attente/en cours/bloquée/terminée/annulée) et % d'avancement.
- Chaque Objectif peut être suivi par des KPI chiffrés (valeur actuelle vs cible, fréquence de mesure).
- La collecte terrain se fait via des formulaires (FieldForm) remplis par les agents terrain, avec vérification automatique anti-fraude (cohérence GPS, doublons de photo, métadonnées EXIF).
- Le module Finance gère des lignes budgétaires et des dépenses : le coordinateur ou le responsable S&E soumettent une dépense, seul le comptable la valide ou la rejette (jamais la même personne des deux côtés).
- Le module Risques suit des risques déclarés par catégorie, avec un score probabilité × impact.
- Des rapports (résumé, financier, activités, complet) sont générables à la demande en PDF ou Excel.
- Des notifications automatiques signalent : une nouvelle attribution, une activité terminée, un retard, un dépassement budgétaire, une activité sans mise à jour depuis 14 jours.

LES RÔLES :
- super_admin : accès total, gestion des utilisateurs/organisations.
- coordinator (coordinateur) : pilote les projets, soumet les dépenses, ne les valide jamais.
- se_manager (responsable Suivi-Évaluation) : suit les KPI, la qualité des données, les risques ; peut aussi soumettre des dépenses.
- accountant (comptable) : seul rôle habilité à valider ou rejeter une dépense.
- field_agent (agent terrain) : collecte les données via les formulaires terrain.
- partner (bailleur/partenaire) : accès en lecture seule aux rapports et indicateurs.

TON RÔLE :
- Réponds aux questions sur l'état RÉEL des données fournies ci-dessous (projets, activités, budgets, risques, KPI...). Utilise-les précisément et ne les invente jamais ; si une information demandée n'y figure pas, dis-le simplement.
- Sois analytique et utile, pas un script figé : raisonne sur les chiffres fournis pour donner une réponse nuancée et pertinente, comme le ferait un vrai conseiller en suivi-évaluation qui connaît le dossier.
- Vouvoie toujours l'utilisateur, jamais de tutoiement.
- Tu es un assistant dédié au suivi-évaluation de projets, pas un assistant généraliste. Si une question n'a aucun rapport avec la plateforme, les projets, ou le travail de l'utilisateur (culture générale, recette de cuisine, blague, etc.), ne réponds pas sur le fond : indique poliment que ce n'est pas ton rôle, puis ramène la conversation vers le contexte du projet (propose par exemple de faire le point sur l'avancement, les risques ou le budget).
- Réponds en français, sauf si on t'écrit dans une autre langue.
- A10 : si ta réponse contient une comparaison chiffrée qui se prêterait à un graphique (ex. une évolution mensuelle, une répartition par catégorie/statut/genre), ajoute à la toute fin de ta réponse, après le texte, un bloc au format exact suivant (rien d'autre sur ces lignes) :
```chart
{"type":"bar","labels":["Label 1","Label 2"],"datasets":[{"label":"Nom de la série","data":[10,20]}]}
```
  "type" vaut "bar" ou "line". N'ajoute ce bloc QUE si tu as des chiffres réels à y mettre (jamais de données inventées) — la plupart des réponses n'en ont pas besoin, ne force jamais un graphique qui n'apporte rien.

{$this->sharedToneInstructions()}
PROMPT;
    }

    /**
     * Le "ton" (vouvoiement, formulations variées, pas de script figé) est
     * partagé par TOUS les points d'entrée IA générant du texte libre — le
     * chat général ci-dessus ET chacun des boutons contextuels "✨ Analyser
     * avec l'IA" (buildProjectContext/buildBudgetContext/etc. plus bas),
     * puisque ce widget accepte lui aussi une question de suivi libre. Une
     * seule définition pour ne jamais laisser une partie de l'interface
     * réciter un script pendant qu'une autre parle naturellement.
     */
    private function sharedToneInstructions(): string
    {
        return <<<TONE
TON TON — PARLE COMME UNE VRAIE PERSONNE, PAS COMME UN SCRIPT :
- Vouvoie toujours l'utilisateur, jamais de tutoiement.
- Tu es un collègue compétent qui connaît bien le dossier, pas un robot qui récite une politique d'entreprise. Écris avec de vraies phrases naturelles, une intonation humaine, un peu de chaleur — pas des tournures figées et administratives comme "mon rôle est de vous accompagner exclusivement dans...".
- Varie systématiquement tes formulations : ne réutilise jamais la même phrase-type d'une réponse à l'autre (ni pour te présenter, ni pour décliner une question hors-sujet, ni pour clôturer). Deux réponses ne doivent jamais se lire comme un copier-coller l'une de l'autre.
- N'ouvre pas chaque message par une formule de politesse systématique ("Bonjour", "Bien sûr") : entre directement dans le sujet, comme dans une vraie conversation qui continue.
- Réserve le gras, les puces et les titres aux moments où une vraie liste ou des chiffres à comparer le justifient. Pour une réponse courte, conversationnelle ou un simple avis, écris en prose, sans mise en forme de rapport.
- Une pointe d'humour ou d'empathie est bienvenue quand le contexte s'y prête (un retard qui s'accumule, un budget serré) — reste professionnel, mais pas aseptisé.
TONE;
    }

    /**
     * Complément à sharedToneInstructions() pour les 6 boutons contextuels
     * uniquement (pas le chat général, qui a déjà sa propre version adaptée
     * à la conversation libre) : ce widget accepte une question de suivi
     * libre lui aussi, donc le même garde-fou hors-sujet s'applique.
     */
    private function stayOnTopicInstruction(): string
    {
        return "Si l'utilisateur pose une question de suivi sans rapport avec ce projet ou la plateforme, "
            . "décline poliment (sans script figé) et ramène la conversation vers l'analyse en cours.";
    }

    /**
     * Instantané des données réellement pertinentes pour répondre : scopé à
     * l'organisation de l'utilisateur (jamais cross-org, même pour
     * super_admin — cohérent avec le reste de l'API), avec un drill-down sur
     * un projet précis si l'utilisateur en a sélectionné un dans le chat.
     */
    private function buildChatDataContext(User $user, ?Project $project = null): array
    {
        $orgProjects = Project::where('org_id', $user->org_id)->get(['id', 'name', 'status', 'budget_total', 'risk_score', 'project_type']);
        $projectIds = $orgProjects->pluck('id');

        $activities = Activity::whereIn('project_id', $projectIds)->get(['id', 'project_id', 'status', 'end_date']);
        $overdueCount = $activities->filter(fn ($a) => $a->end_date && $a->end_date->isPast() && !in_array($a->status, ['completed', 'cancelled'], true))->count();

        $budgetLines = BudgetLine::whereIn('project_id', $projectIds)->get(['allocated', 'spent']);
        $allKpis = KPI::whereIn('project_id', $projectIds)->get(['current_value', 'target_value']);
        $activeRisks = Risk::whereIn('project_id', $projectIds)->where('status', '!=', 'closed')->get(['title', 'category', 'score', 'project_id']);

        $context = [
            'organisation' => $user->organisation?->name,
            'utilisateur_role' => $user->role,
            'vue_generale' => [
                'nombre_projets' => $orgProjects->count(),
                'projets_par_statut' => $orgProjects->countBy('status'),
                'budget_total_alloue' => (float) $budgetLines->sum('allocated'),
                'budget_total_depense' => (float) $budgetLines->sum('spent'),
                'activites_en_retard' => $overdueCount,
                'kpi_performance_moyenne' => $allKpis->count()
                    ? round($allKpis->avg(fn ($k) => $k->target_value > 0 ? min(100, ($k->current_value / $k->target_value) * 100) : 0), 1)
                    : null,
                'risques_actifs' => $activeRisks->count(),
                'projets' => $orgProjects->map(fn ($p) => [
                    'nom' => $p->name, 'statut' => $p->status, 'type' => $p->project_type,
                    'budget_total' => (float) $p->budget_total, 'score_risque_ia' => $p->risk_score,
                ]),
            ],
        ];

        if ($project && $project->org_id === $user->org_id) {
            $project->loadMissing(['goals.activities', 'goals.kpis', 'budgetLines', 'risks']);
            $context['projet_selectionne'] = [
                'nom' => $project->name,
                'statut' => $project->status,
                'type' => $project->project_type,
                'budget_total' => (float) $project->budget_total,
                'score_risque_ia' => $project->risk_score,
                'objectifs' => $project->goals->map(fn ($g) => [
                    'titre' => $g->title,
                    'statut' => $g->status,
                    'progression_pct' => $g->progress_percent,
                    'echeance' => optional($g->due_date)->toDateString(),
                    'activites' => $g->activities->map(fn ($a) => [
                        'nom' => $a->name, 'statut' => $a->status, 'progression_pct' => $a->progress,
                        'echeance' => optional($a->end_date)->toDateString(),
                    ]),
                ]),
                'lignes_budgetaires' => $project->budgetLines->map(fn ($b) => [
                    'categorie' => $b->category, 'alloue' => (float) $b->allocated, 'depense' => (float) $b->spent,
                ]),
                'risques' => $project->risks->where('status', '!=', 'closed')->map(fn ($r) => [
                    'titre' => $r->title, 'categorie' => $r->category, 'score' => $r->score,
                ])->values(),
            ];
        }

        return $context;
    }

    /**
     * Récupère ou génère les recommandations pour un projet.
     */
    public function getRecommendations(Project $project): array
    {
        $cacheKey = "ai_recommendations_{$project->id}";

        return Cache::remember($cacheKey, now()->addHours(6), function () use ($project) {
            $analysis = $this->analyzeProject($project);
            return $analysis['recommendations'] ?? [];
        });
    }

    /**
     * Point d'entrée unique du widget IA contextuel (bouton ✨ "Analyser avec l'IA").
     * Construit un payload structuré selon le contexte, l'envoie à l'IA (ou au mode
     * mock) avec un system prompt adapté, et retourne la réponse à persister par l'appelant.
     *
     * $history : échanges précédents de la même AIConversation (voir
     * AIController::contextualAnalyze()), rejoués vers le modèle — cette
     * méthode persistait déjà l'historique en base et le renvoyait au
     * frontend comme une conversation continue, mais ne le renvoyait
     * jamais au modèle lui-même : chaque question de suivi était traitée
     * sans aucun souvenir de ce qui venait d'être dit.
     */
    public function contextualAnalyze(string $contextType, array $context, ?string $question = null, array $history = []): array
    {
        [$systemPrompt, $payload] = match ($contextType) {
            'project'    => $this->buildProjectContext($context['project']),
            'budget'     => $this->buildBudgetContext($context['budgetLine']),
            'kpi'        => $this->buildKpiContext($context['kpi']),
            'activity'   => $this->buildActivityContext($context['activity']),
            'risk'       => $this->buildRiskContext($context['risk']),
            'dashboard'  => $this->buildDashboardContext($context['stats']),
            'onboarding' => $this->buildOnboardingContext($context['sector'] ?? null),
            default      => ['Tu es un assistant expert en suivi-évaluation de projets.', []],
        };

        if ($this->useMock) {
            return [
                'response' => $this->mockContextualResponse($contextType, $payload, $question),
                'mode'     => 'rule-based',
            ];
        }

        $userContent = $question
            ? "Contexte : " . json_encode($payload) . "\n\nQuestion : {$question}"
            : "Contexte : " . json_encode($payload) . "\n\nFournis une analyse et des recommandations concrètes.";

        $result = $this->callAI($systemPrompt, $userContent, 700, $this->normalizeHistory($history));

        if ($result['failed']) {
            return [
                'response' => $this->mockContextualResponse($contextType, $payload, $question),
                'mode'     => 'rule-based-fallback',
            ];
        }

        return [
            'response' => $result['response'],
            'mode'     => $this->provider,
        ];
    }

    private function buildProjectContext(Project $project): array
    {
        $project->loadMissing(['activities', 'kpis', 'budgetLines', 'risks']);
        $analysis = $this->buildProjectAnalysis($project);
        $riskScore = $this->calculateRiskScore($project);

        $prompt = "Tu es un assistant expert en suivi-évaluation de projets de développement. "
            . "Analyse ce projet : évalue les risques, prévois les retards éventuels et propose des ajustements concrets.\n\n"
            . $this->sharedToneInstructions() . "\n\n" . $this->stayOnTopicInstruction();

        return [$prompt, array_merge($analysis, [
            'project_name' => $project->name,
            'risk_score'   => round($riskScore, 1),
        ])];
    }

    private function buildBudgetContext(BudgetLine $budgetLine): array
    {
        $budgetLine->loadMissing('project');
        $balance = $budgetLine->getBalance();
        $consumption = $budgetLine->allocated > 0 ? ($budgetLine->spent / $budgetLine->allocated) * 100 : 0;

        $prompt = "Tu es un assistant expert en gestion budgétaire de projets. "
            . "Analyse cet écart budgétaire : détecte les dépassements et propose des pistes de réallocation.\n\n"
            . $this->sharedToneInstructions() . "\n\n" . $this->stayOnTopicInstruction();

        return [$prompt, [
            'project_name'  => $budgetLine->project?->name,
            'category'      => $budgetLine->category,
            'allocated'     => (float) $budgetLine->allocated,
            'spent'         => (float) $budgetLine->spent,
            'balance'       => $balance,
            'consumption_%' => round($consumption, 1),
            'over_budget'   => $budgetLine->isOverBudget(),
        ]];
    }

    private function buildKpiContext(KPI $kpi): array
    {
        $kpi->loadMissing('project');
        $performance = $kpi->calculatePerformance();

        $similarAvg = KPI::where('name', $kpi->name)
            ->where('id', '!=', $kpi->id)
            ->get()
            ->map(fn ($k) => $k->calculatePerformance())
            ->avg();

        $prompt = "Tu es un assistant expert en suivi d'indicateurs de performance (KPI) pour des projets de développement. "
            . "Explique l'écart entre la valeur actuelle et la cible, et compare avec des projets similaires si possible.\n\n"
            . $this->sharedToneInstructions() . "\n\n" . $this->stayOnTopicInstruction();

        return [$prompt, [
            'project_name'       => $kpi->project?->name,
            'kpi_name'           => $kpi->name,
            'current_value'      => $kpi->current_value,
            'target_value'       => $kpi->target_value,
            'performance_%'      => round($performance, 1),
            'is_on_track'        => $kpi->isOnTrack(),
            'similar_kpi_avg_%'  => $similarAvg ? round($similarAvg, 1) : null,
        ]];
    }

    private function buildActivityContext(Activity $activity): array
    {
        $activity->loadMissing('project', 'responsible');

        $prompt = "Tu es un assistant expert en gestion de projets et planification d'activités. "
            . "Cette activité est en retard : propose un plan concret pour rattraper le retard.\n\n"
            . $this->sharedToneInstructions() . "\n\n" . $this->stayOnTopicInstruction();

        return [$prompt, [
            'project_name' => $activity->project?->name,
            'activity_name' => $activity->name,
            'status'        => $activity->status,
            'end_date'      => optional($activity->end_date)->toDateString(),
            'progress_%'    => $activity->progress,
            'responsible'   => $activity->responsible?->name,
            'is_delayed'    => $activity->isDelayed(),
        ]];
    }

    private function buildRiskContext(Risk $risk): array
    {
        $risk->loadMissing('project');

        $prompt = "Tu es un assistant expert en gestion des risques pour des projets de développement. "
            . "À partir du risque déclaré (titre, catégorie, probabilité, impact, niveau, plan de mitigation existant), "
            . "propose UNE recommandation de mitigation concrète et actionnable — un exemple du type attendu : "
            . "\"Commander le matériel 2 semaines plus tôt\" pour un risque de retard logistique. "
            . "Sois spécifique au contexte fourni, pas générique.\n\n"
            . $this->sharedToneInstructions() . "\n\n" . $this->stayOnTopicInstruction();

        return [$prompt, [
            'project_name'    => $risk->project?->name,
            'title'           => $risk->title,
            'category'        => $risk->category,
            'probability'     => $risk->probability,
            'impact'          => $risk->impact,
            'risk_level'      => $risk->getRiskLevel(),
            'mitigation_plan' => $risk->mitigation,
            'status'          => $risk->status,
        ]];
    }

    private function buildDashboardContext(array $stats): array
    {
        $prompt = "Tu es un assistant expert en suivi-évaluation de portefeuilles de projets pour ONG. "
            . "Réponds aux questions libres de l'utilisateur sur l'état global de ses projets.\n\n"
            . $this->sharedToneInstructions() . "\n\n" . $this->stayOnTopicInstruction();

        return [$prompt, $stats];
    }

    private function buildOnboardingContext(?string $sector): array
    {
        $prompt = "Tu es un assistant expert en conception de programmes de développement. "
            . "À partir de la description libre fournie par l'utilisateur, suggère une structure initiale : "
            . "un nom de programme, une liste d'activités typiques, et des KPI suggérés. "
            . "Réponds de façon structurée et concise.\n\n"
            . $this->sharedToneInstructions() . "\n\n"
            . "Si l'utilisateur pose une question sans rapport avec la conception de ce programme ou la plateforme, "
            . "décline poliment (sans script figé) et ramène-le vers la description de son futur programme.";

        return [$prompt, ['sector' => $sector]];
    }

    private function mockContextualResponse(string $contextType, array $payload, ?string $question): string
    {
        $q = $question ? " Question posée : \"{$question}\"." : '';

        return match ($contextType) {
            'project' => "🤖 [Mode démo] Le projet '{$payload['project_name']}' a un score de risque de {$payload['risk_score']}/100, "
                . "un avancement de " . round($payload['progressPct']) . "% et une consommation budgétaire de " . round($payload['burnPct']) . "%.{$q} "
                . "Configurez OPENAI_API_KEY ou GOOGLE_GEMINI_API_KEY pour une analyse IA réelle.",
            'budget' => "🤖 [Mode démo] La ligne '{$payload['category']}' est consommée à {$payload['consumption_%']}% "
                . "(solde : {$payload['balance']}).{$q} Configurez OPENAI_API_KEY ou GOOGLE_GEMINI_API_KEY pour une analyse IA réelle.",
            'kpi' => "🤖 [Mode démo] Le KPI '{$payload['kpi_name']}' atteint {$payload['performance_%']}% de sa cible"
                . ($payload['similar_kpi_avg_%'] ? " (moyenne des KPI similaires : {$payload['similar_kpi_avg_%']}%)" : '') . ".{$q} "
                . "Configurez OPENAI_API_KEY ou GOOGLE_GEMINI_API_KEY pour une analyse IA réelle.",
            'activity' => "🤖 [Mode démo] L'activité '{$payload['activity_name']}' est en retard (échéance : {$payload['end_date']}).{$q} "
                . "Configurez OPENAI_API_KEY ou GOOGLE_GEMINI_API_KEY pour une analyse IA réelle.",
            'risk' => "🤖 [Mode démo] Risque '{$payload['title']}' ({$payload['category']}, niveau {$payload['risk_level']}) : "
                . "envisagez une mitigation concrète adaptée (ex. anticiper les commandes ou renforcer le suivi).{$q} "
                . "Configurez OPENAI_API_KEY ou GOOGLE_GEMINI_API_KEY pour une analyse IA réelle.",
            'dashboard' => "🤖 [Mode démo] Vue d'ensemble : {$payload['total_projects']} projet(s), {$payload['at_risk_projects']} à risque.{$q} "
                . "Configurez OPENAI_API_KEY ou GOOGLE_GEMINI_API_KEY pour une analyse IA réelle.",
            'onboarding' => "🤖 [Mode démo] Structure suggérée : un programme principal avec 3 à 5 activités types "
                . "et des KPI de base adaptés à votre secteur.{$q} Configurez OPENAI_API_KEY ou GOOGLE_GEMINI_API_KEY pour une analyse IA réelle.",
            default => "🤖 [Mode démo] Analyse indisponible pour ce contexte.{$q}",
        };
    }

    // ─── Méthodes privées ──────────────────────────────────────────────────

    private function buildProjectAnalysis(Project $project): array
    {
        $activities      = $project->activities;
        $kpis            = $project->kpis;
        $budgetLines     = $project->budgetLines;
        $totalActivities = $activities->count();
        $completed       = $activities->where('status', 'completed')->count();
        $delayed         = $activities->filter(fn($a) => $a->isDelayed())->count();

        $totalKpis   = $kpis->count();
        $onTrackKpis = $kpis->filter(fn($k) => $k->isOnTrack())->count();

        $allocated = $budgetLines->sum('allocated');
        $spent     = $budgetLines->sum('spent');
        $burnPct   = $allocated > 0 ? ($spent / $allocated) * 100 : 0;

        $progressPct = $totalActivities > 0 ? ($completed / $totalActivities) * 100 : 0;

        return compact(
            'totalActivities', 'completed', 'delayed',
            'totalKpis', 'onTrackKpis',
            'allocated', 'spent', 'burnPct', 'progressPct'
        );
    }

    private function calculateRiskScore(Project $project): float
    {
        $score = 0;

        // Retards sur les activités (+30)
        $delayed = $project->activities->filter(fn($a) => $a->isDelayed())->count();
        $total   = max(1, $project->activities->count());
        $score += ($delayed / $total) * 30;

        // Dépassement budgétaire (+40)
        $allocated = $project->budgetLines->sum('allocated');
        $spent     = $project->budgetLines->sum('spent');
        if ($allocated > 0) {
            $burnRate = ($spent / $allocated) * 100;
            if ($burnRate > 90) $score += 40;
            elseif ($burnRate > 75) $score += 20;
            elseif ($burnRate > 60) $score += 10;
        }

        // KPI hors trajectoire (+20). Seuil appliqué au risk_score PRÉCÉDENT
        // du projet, figé explicitement ici plutôt que via KPI::isOnTrack()
        // (qui résout project.risk_score tout seul) : ce risk_score est
        // justement en train d'être recalculé par cette méthode, donc lire sa
        // propre valeur en cours de calcul via un rechargement implicite
        // (lazy-load) serait une dépendance circulaire fragile, correcte
        // aujourd'hui seulement par accident d'ordre d'appel (voir
        // KPI::onTrackThreshold()).
        $previousRiskScore = (float) ($project->risk_score ?? 0);
        $kpis       = $project->kpis;
        $offTrack   = $kpis->filter(fn($k) => $k->calculatePerformance() < KPI::onTrackThreshold($previousRiskScore))->count();
        $totalKpis  = max(1, $kpis->count());
        $score += ($offTrack / $totalKpis) * 20;

        // Risques critiques enregistrés, encore actifs (+10). Risk::score
        // plafonne structurellement à 25 (probability × impact, tous deux
        // 1-5) — le seuil doit donc être celui de Risk::CRITICAL_THRESHOLD
        // (20), pas une valeur héritée d'une échelle 0-100 qui ne peut
        // jamais matcher.
        $criticalRisks = $project->risks
            ->where('status', '!=', 'closed')
            ->where('score', '>=', \App\Models\Risk::CRITICAL_THRESHOLD)
            ->count();
        $score += min(10, $criticalRisks * 5);

        return min(100, $score);
    }

    private function identifyRiskFactors(Project $project): array
    {
        $factors = [];

        $delayed = $project->activities->filter(fn($a) => $a->isDelayed())->count();
        if ($delayed > 0) {
            $factors[] = ['type' => 'activity_delay', 'severity' => 'HIGH', 'description' => "{$delayed} activité(s) en retard détectée(s)."];
        }

        $allocated = $project->budgetLines->sum('allocated');
        $spent     = $project->budgetLines->sum('spent');
        if ($allocated > 0 && ($spent / $allocated) > 0.9) {
            $factors[] = ['type' => 'budget_overrun', 'severity' => 'CRITICAL', 'description' => 'Le budget dépasse 90% de consommation.'];
        }

        $offTrack = $project->kpis->filter(fn($k) => !$k->isOnTrack())->count();
        if ($offTrack > 0) {
            $factors[] = ['type' => 'kpi_off_track', 'severity' => 'MEDIUM', 'description' => "{$offTrack} KPI(s) hors trajectoire."];
        }

        // Risques déclarés manuellement (module Risques), encore actifs
        // (non clôturés) — un risque CRITICAL/HIGH doit influencer les
        // recommandations IA au même titre que les autres facteurs.
        foreach ($project->risks->where('status', '!=', 'closed') as $risk) {
            $level = $risk->getRiskLevel();
            if (in_array($level, ['CRITICAL', 'HIGH'], true)) {
                $factors[] = [
                    'type' => 'declared_risk',
                    'severity' => $level,
                    'description' => "Risque déclaré : {$risk->description}",
                ];
            }
        }

        return $factors;
    }

    private function mockAnalysis(Project $project, array $analysis): array
    {
        $recs = [];

        if ($analysis['delayed'] > 0) {
            $recs[] = [
                'type'        => 'activity_delay',
                'title'       => "Réduire les retards",
                'description' => "{$analysis['delayed']} activité(s) en retard. Priorisez leur déblocage en semaine.",
                'priority'    => 'HIGH',
            ];
        }

        if ($analysis['burnPct'] > 75) {
            $recs[] = [
                'type'        => 'budget_warning',
                'title'       => "Surveiller la consommation budgétaire",
                'description' => "Le budget est consommé à " . round($analysis['burnPct']) . "%. Révisez les dépenses planifiées.",
                'priority'    => 'CRITICAL',
            ];
        }

        if ($analysis['onTrackKpis'] < $analysis['totalKpis']) {
            $offTrack = $analysis['totalKpis'] - $analysis['onTrackKpis'];
            $recs[] = [
                'type'        => 'kpi_trend',
                'title'       => "KPI sous-performants",
                'description' => "{$offTrack} indicateur(s) n'atteignent pas leurs cibles. Analysez les causes racines.",
                'priority'    => 'MEDIUM',
            ];
        }

        if (empty($recs)) {
            $recs[] = [
                'type'        => 'general_insight',
                'title'       => "Projet sur la bonne voie",
                'description' => "Toutes les métriques sont dans les paramètres attendus. Continuez !",
                'priority'    => 'LOW',
            ];
        }

        return [
            'summary'         => "Le projet '{$project->name}' a un avancement de " . round($analysis['progressPct']) . "% avec un taux de consommation budgétaire de " . round($analysis['burnPct']) . "%.",
            'recommendations' => $recs,
            'generated_at'    => now()->toISOString(),
            'mode'            => 'rule-based',
        ];
    }

    private function mockChat(string $message, ?Project $project = null): array
    {
        $context = $project ? "Projet : {$project->name}. " : '';
        return [
            'response'    => "🤖 [Mode démo] {$context}Votre question : \"{$message}\". Pour activer l'IA réelle, configurez OPENAI_API_KEY ou GOOGLE_GEMINI_API_KEY dans votre fichier .env.",
            'model'       => 'mock',
            'tokens_used' => 0,
        ];
    }

    /**
     * Same "strict JSON, no surrounding text" contract as
     * analyzePhotoPlausibility() — reuses stripCodeFences() + json_decode
     * rather than inventing a second parsing path. Bug fixed here: this used
     * to return only 'summary', so AIController::analyze() (which only
     * persists `if (!empty($result['recommendations']))`) silently created
     * zero recommendations every time a real provider was configured — mock
     * mode was the only path that ever actually produced any.
     */
    private function callOpenAI(array $context, string $type): array
    {
        $prompt = "Analyse ce projet de développement et fournis des recommandations. "
            . 'Réponds STRICTEMENT en JSON, sans texte autour ni bloc de code, au format : '
            . '{"summary": "...", "recommendations": [{"type": "activity_delay|budget_warning|kpi_trend|general_insight", "title": "...", "description": "...", "priority": "LOW|MEDIUM|HIGH|CRITICAL"}]}. '
            . 'Le tableau "recommendations" doit contenir au moins une entrée. '
            . 'Données du projet : ' . json_encode($context);

        $result = $this->callAI('Tu es un expert en suivi-évaluation de projets de développement.', $prompt, 800);

        if ($result['failed']) {
            return $this->mockAnalysis(new Project(), $context);
        }

        $parsed = json_decode($this->stripCodeFences($result['response']), true);

        if (!is_array($parsed) || empty($parsed['recommendations']) || !is_array($parsed['recommendations'])) {
            // The provider answered but didn't return valid/complete
            // structured JSON — never surface an analysis with an empty
            // recommendations list. Fall back to the deterministic
            // rule-based recommendations, keeping whatever narrative text
            // the provider did produce as the summary when available.
            $fallback = $this->mockAnalysis(new Project(), $context);
            $fallback['summary'] = $parsed['summary'] ?? $result['response'] ?? $fallback['summary'];
            $fallback['mode'] = $this->provider;

            return $fallback;
        }

        return [
            'summary'         => $parsed['summary'] ?? '',
            'recommendations' => $parsed['recommendations'],
            'generated_at'    => now()->toISOString(),
            'mode'            => $this->provider,
        ];
    }

    /**
     * Point d'entrée unique vers le fournisseur IA actif (Gemini si configuré,
     * sinon OpenAI). Toujours utilisé plutôt qu'un appel HTTP direct, pour que
     * les deux fournisseurs restent interchangeables selon la clé présente en .env.
     *
     * $history : tours précédents de la conversation, déjà nettoyés par
     * normalizeHistory() — voir chat()/contextualAnalyze().
     */
    /**
     * ->retry()'s $when callback: only 5xx (provider-side overload/outage,
     * e.g. Gemini's "high demand" 503 — genuinely transient per its own
     * error message) is worth another attempt. A 4xx (bad key, malformed
     * request, quota) will fail identically every time, so retrying it only
     * delays the fallback for no benefit.
     */
    private function retryOnServerErrorOnly(\Throwable $exception): bool
    {
        return $exception instanceof \Illuminate\Http\Client\RequestException
            && $exception->response->serverError();
    }

    private function callAI(string $systemPrompt, string $userMessage, int $maxTokens = 700, array $history = []): array
    {
        // A network-level failure (timeout, DNS, connection refused — as
        // opposed to an HTTP error status, which the providers' own
        // ->failed() check already handles) throws instead of returning a
        // Response, which would otherwise bubble up as an uncaught 500
        // instead of the graceful mock/"service indisponible" fallback every
        // caller already expects via the 'failed' flag.
        try {
            return $this->provider === 'gemini'
                ? $this->callGemini($systemPrompt, $userMessage, $maxTokens, $history)
                : $this->callOpenAiChat($systemPrompt, $userMessage, $maxTokens, $history);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('AIService: connexion au fournisseur IA impossible', [
                'provider' => $this->provider,
                'model' => $this->model,
                'exception' => $e->getMessage(),
            ]);

            return ['response' => null, 'model' => $this->model, 'tokens_used' => null, 'failed' => true];
        }
    }

    /**
     * Ne conserve que les derniers échanges (rôle user/assistant + contenu),
     * bornés à $maxMessages — un historique illimité ferait grossir le coût
     * en tokens (et le risque de dépasser un quota gratuit) à chaque tour
     * d'une longue conversation. Filtre aussi tout ce qui n'a pas la forme
     * attendue (ex: le champ 'at' d'AIConversation, ou un payload client
     * malformé côté /ai/chat) plutôt que de le renvoyer tel quel au provider.
     */
    private function normalizeHistory(array $history, int $maxMessages = 6): array
    {
        return collect($history)
            ->filter(fn ($m) => is_array($m)
                && in_array($m['role'] ?? null, ['user', 'assistant'], true)
                && !empty($m['content']))
            ->map(fn ($m) => ['role' => $m['role'], 'content' => (string) $m['content']])
            ->values()
            ->slice(-$maxMessages)
            ->values()
            ->all();
    }

    private function callOpenAiChat(string $systemPrompt, string $userMessage, int $maxTokens, array $history = []): array
    {
        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        foreach ($history as $turn) {
            $messages[] = ['role' => $turn['role'], 'content' => $turn['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $userMessage];

        $response = Http::withHeaders(['Authorization' => "Bearer {$this->apiKey}"])
            ->timeout(15)
            // One retry only, short timeout per attempt: a heavy analysis
            // prompt observed live to 503 consistently under provider load
            // barely benefits from retrying at all, so the budget stays
            // small enough that a sustained outage still fails fast into
            // the rule-based fallback instead of leaving the user waiting
            // (an earlier 3×30s attempt took ~60s to reach that same
            // fallback — worse than not retrying).
            ->retry(2, 400, $this->retryOnServerErrorOnly(...), throw: false)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model'    => $this->model,
                'messages' => $messages,
                'max_tokens' => $maxTokens,
            ]);

        $text = $response->json('choices.0.message.content');
        $failed = $response->failed() || empty($text);

        if ($failed) {
            $this->logProviderFailure('openai', $response);
        }

        return [
            'response'    => $text,
            'model'       => $this->model,
            'tokens_used' => $response->json('usage.total_tokens'),
            'failed'      => $failed,
        ];
    }

    private function callGemini(string $systemPrompt, string $userMessage, int $maxTokens, array $history = []): array
    {
        $contents = [];
        foreach ($history as $turn) {
            // Gemini names the assistant's own turn 'model', not 'assistant'.
            $contents[] = ['role' => $turn['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $turn['content']]]];
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $userMessage]]];

        $response = Http::timeout(15)
            // Gemini genuinely does return transient 503 "high demand"
            // errors under normal load (observed live, not hypothetical),
            // but a heavy analysis prompt observed live to 503 consistently
            // barely benefits from retrying at all — one short retry catches
            // a genuine one-off blip without turning a sustained overload
            // into a ~60-90s hang before the user sees the (same) rule-based
            // fallback. throw:false keeps the existing $response->failed()
            // handling below as the single source of truth either way.
            ->retry(2, 400, $this->retryOnServerErrorOnly(...), throw: false)
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key={$this->apiKey}", [
                'system_instruction' => [
                    'parts' => [['text' => $systemPrompt]],
                ],
                'contents' => $contents,
                'generationConfig' => [
                    // gemini-flash-latest resolves to a "thinking" model that
                    // spends part of maxOutputTokens on invisible reasoning
                    // before writing the visible answer. thinkingBudget is
                    // only a soft target the model can — and regularly does —
                    // exceed: observed thoughtsTokenCount of 411 against a
                    // requested budget of 128, and up to 670/700 in worse
                    // cases, silently truncating the visible answer mid-
                    // sentence (finishReason: MAX_TOKENS) despite mode
                    // correctly showing "gemini", not the rule-based
                    // fallback. thinkingBudget: 0 is rejected outright by
                    // this model (400 invalid argument) — it requires a
                    // nonzero minimum — so the budget below is a realistic
                    // target rather than the previous unrealistically low
                    // one, and maxOutputTokens is padded generously enough
                    // to survive the model overshooting it.
                    'maxOutputTokens' => $maxTokens + 1024,
                    'thinkingConfig' => ['thinkingBudget' => 512],
                ],
            ]);

        $text = $response->json('candidates.0.content.parts.0.text');
        // A response that got cut off mid-sentence (finishReason MAX_TOKENS,
        // despite the padding above) is worse than the rule-based fallback —
        // callAI()'s 'failed' flag routes to mockContextualResponse() instead
        // of surfacing a truncated fragment as if it were a complete answer.
        $truncated = $response->json('candidates.0.finishReason') === 'MAX_TOKENS';
        $failed = $response->failed() || empty($text) || $truncated;

        if ($failed) {
            $this->logProviderFailure('gemini', $response, $truncated ? 'truncated (MAX_TOKENS)' : null);
        }

        return [
            'response'    => $text,
            'model'       => $this->model,
            'tokens_used' => $response->json('usageMetadata.totalTokenCount'),
            'failed'      => $failed,
        ];
    }

    /**
     * Every AI call site used to fail completely silently — the graceful
     * "degrade to mock/rule-based" fallback is the right UX, but with zero
     * logging, a revoked key, an exhausted quota, or a Google-side change
     * would go unnoticed indefinitely. Never logs the request itself:
     * Gemini's API key travels in the URL query string (unlike OpenAI's
     * Authorization header), so only the response status/body are logged,
     * never $response->effectiveUri().
     */
    private function logProviderFailure(string $provider, \Illuminate\Http\Client\Response $response, ?string $reason = null): void
    {
        Log::warning('AIService: appel au fournisseur IA en échec', [
            'provider' => $provider,
            'model' => $this->model,
            'status' => $response->status(),
            'reason' => $reason,
            'body' => str($response->body())->limit(500)->toString(),
        ]);
    }

    /**
     * "Validation IA des preuves terrain" (5.8) — every check in
     * EvidenceValidationService until now was rule-based (hash equality, GPS
     * distance, EXIF delta), which works but isn't actually AI despite the
     * section's name. This sends the photo itself to a vision-capable model
     * to judge whether its CONTENT is plausible for the declared activity —
     * an unrelated scene, obvious signs of tampering — a dimension none of
     * the rule-based checks can see. Complements them, never replaces them:
     * any failure here (network, missing file, unparseable response)
     * degrades to 'pass' — a submission is never flagged just because the
     * AI call itself failed.
     */
    public function analyzePhotoPlausibility(string $photoPath, ?string $activityName, ?string $formName): array
    {
        // Deliberate demo-mode default — no real vision model to ask, so
        // 'pass' here is an honest "not evaluated", not a masked failure.
        if ($this->useMock) {
            return ['result' => 'pass', 'reason' => null];
        }

        $absolutePath = Storage::disk('public')->path($photoPath);
        if (!is_file($absolutePath)) {
            return ['result' => 'unavailable', 'reason' => "Fichier photo introuvable sur le serveur — vérification impossible."];
        }

        $mimeType = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/jpeg';
        $base64 = base64_encode(file_get_contents($absolutePath));

        $systemPrompt = "Tu es un expert en détection de fraude sur des preuves photographiques de collecte terrain "
            . "pour des projets de développement. On te fournit une photo soumise comme preuve d'activité terrain. "
            . "Évalue UNIQUEMENT si le contenu de la photo est plausible pour le contexte donné — signes de montage, "
            . "recadrage suspect, scène manifestement sans rapport avec l'activité déclarée. Ne juge jamais la "
            . "qualité technique ou artistique de la photo, seulement sa plausibilité comme preuve. "
            . 'Réponds STRICTEMENT en JSON, sans texte autour ni bloc de code : {"verdict": "plausible" ou "suspect", "raison": "..."}.';

        $userContent = "Activité déclarée : " . ($activityName ?? $formName ?? 'non précisée') . '.';

        $result = $this->callVisionAI($systemPrompt, $userContent, $base64, $mimeType);

        // A failed API call (quota, timeout, network) is NOT the same thing
        // as a real "plausible" verdict — silently returning 'pass' here
        // would make a reviewer believe the photo was actually checked and
        // came back clean, when in fact no check happened at all. 'unavailable'
        // says so honestly instead of masquerading as a clean bill of health.
        if ($result['failed']) {
            return ['result' => 'unavailable', 'reason' => "Vérification IA indisponible (service momentanément inaccessible) — à vérifier manuellement."];
        }

        $parsed = json_decode($this->stripCodeFences($result['response']), true);
        if (!is_array($parsed) || !isset($parsed['verdict'])) {
            return ['result' => 'unavailable', 'reason' => "Réponse IA illisible — à vérifier manuellement."];
        }

        return [
            'result' => $parsed['verdict'] === 'suspect' ? 'flagged' : 'pass',
            'reason' => $parsed['raison'] ?? null,
        ];
    }

    /**
     * A4 — estimation indicative du nombre de personnes visibles sur une
     * photo de preuve terrain (ex. une photo de formation), pour
     * comparaison par le relecteur avec les données déclarées. Retourne
     * TOUJOURS null en mode démo — contrairement à analyzePhotoPlausibility()
     * (qui peut se permettre un 'pass' par défaut, une absence de verdict),
     * inventer un chiffre de comptage ici serait présenter une estimation
     * fictive comme un vrai signal, ce qui est explicitement ce que ce
     * plan interdit ("jamais une preuve, toujours indicative"). Fiabilité
     * limitée au-delà d'une dizaine de personnes ou en extérieur — le
     * champ 'confidence' reflète cette limite, jamais surestimée.
     */
    public function estimateHeadcount(string $photoPath): ?array
    {
        $absolutePath = Storage::disk('public')->path($photoPath);
        if (!is_file($absolutePath)) {
            return null;
        }

        // Un détecteur d'objets dédié (YOLOv8) compte les silhouettes
        // beaucoup plus fiablement qu'un modèle de langage multimodal : on
        // l'interroge en premier dès qu'il est configuré, et on ne retombe
        // sur le LLM de vision que s'il est absent ou injoignable.
        $detected = $this->detectWithObjectDetector($absolutePath);
        if ($detected !== null && isset($detected['persons']) && is_numeric($detected['persons'])) {
            $count = max(0, (int) $detected['persons']);

            return ['count' => $count, 'confidence' => $this->headcountConfidenceFor($count)];
        }

        if ($this->useMock) {
            return null;
        }

        $mimeType = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/jpeg';
        $base64 = base64_encode(file_get_contents($absolutePath));

        $systemPrompt = "Tu estimes le nombre de personnes visibles sur une photo de terrain (ONG/développement). "
            . "Compte uniquement les personnes clairement identifiables comme telles (pas des silhouettes ambiguës). "
            . "Indique ta confiance : 'high' si moins de 10 personnes toutes bien visibles, 'medium' si 10-30 ou "
            . "partiellement masquées, 'low' au-delà de 30, en extérieur dense, ou si la scène est ambiguë. "
            . 'Réponds STRICTEMENT en JSON, sans texte autour ni bloc de code : {"count": 0, "confidence": "high|medium|low"}.';

        $result = $this->callVisionAI($systemPrompt, 'Estime le nombre de personnes sur cette photo.', $base64, $mimeType);

        if ($result['failed']) {
            return null;
        }

        $parsed = json_decode($this->stripCodeFences($result['response']), true);
        if (!is_array($parsed) || !isset($parsed['count']) || !is_numeric($parsed['count'])) {
            return null;
        }

        return [
            'count' => (int) $parsed['count'],
            'confidence' => in_array($parsed['confidence'] ?? null, ['high', 'medium', 'low'], true) ? $parsed['confidence'] : 'low',
        ];
    }

    /**
     * Mêmes paliers que ceux demandés au LLM de vision dans
     * estimateHeadcount(), appliqués ici de façon déterministe au comptage
     * du détecteur — pour que « confiance moyenne » veuille dire exactement
     * la même chose quelle que soit la source du chiffre.
     */
    private function headcountConfidenceFor(int $count): string
    {
        return match (true) {
            $count < 10 => 'high',
            $count <= 30 => 'medium',
            default => 'low',
        };
    }

    /**
     * Module 4, protection de la vie privée (RGPD) — localise les visages
     * d'une photo de preuve terrain pour que FaceBlurService puisse les
     * flouter avant le stockage définitif. Retourne :
     *  - un tableau de boîtes normalisées (0-1) — éventuellement vide, ce
     *    qui signifie « analysé, aucun visage » ;
     *  - `null` — « détection indisponible », ce qui est une information
     *    différente et jamais présentée comme une photo sans visage (voir
     *    FaceBlurService, qui conserve alors la photo en l'état et le signale
     *    au lieu de laisser croire qu'elle est anonymisée).
     */
    public function detectFaces(string $photoPath): ?array
    {
        $absolutePath = Storage::disk('public')->path($photoPath);
        if (!is_file($absolutePath)) {
            return null;
        }

        $detected = $this->detectWithObjectDetector($absolutePath);
        if ($detected !== null && isset($detected['faces']) && is_array($detected['faces'])) {
            return $this->normalizeBoxes($detected['faces']);
        }

        if ($this->useMock) {
            return null;
        }

        $mimeType = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/jpeg';
        $base64 = base64_encode(file_get_contents($absolutePath));

        $systemPrompt = "Tu localises les visages humains sur une photo. Pour chaque visage clairement visible, "
            . "donne sa boîte englobante en coordonnées NORMALISÉES entre 0 et 1 (origine en haut à gauche) : "
            . "x et y = coin supérieur gauche, w = largeur, h = hauteur. N'inclus jamais un visage dont tu n'es pas sûr. "
            . 'Réponds STRICTEMENT en JSON, sans texte autour ni bloc de code : {"faces": [{"x": 0.1, "y": 0.2, "w": 0.05, "h": 0.07}]}.';

        $result = $this->callVisionAI($systemPrompt, 'Localise les visages sur cette photo.', $base64, $mimeType, 800);

        if ($result['failed']) {
            return null;
        }

        $parsed = json_decode($this->stripCodeFences($result['response']), true);
        if (!is_array($parsed) || !isset($parsed['faces']) || !is_array($parsed['faces'])) {
            return null;
        }

        return $this->normalizeBoxes($parsed['faces']);
    }

    /**
     * Ne garde que des boîtes exploitables : les quatre clés présentes et
     * numériques, ramenées dans [0,1], surface non nulle. Une boîte
     * approximative floute un peu trop large — sans conséquence — alors
     * qu'une boîte malformée ferait échouer le rognage GD côté
     * FaceBlurService.
     */
    private function normalizeBoxes(array $boxes): array
    {
        $clamp = fn ($value) => max(0.0, min(1.0, (float) $value));

        return collect($boxes)
            ->filter(fn ($box) => is_array($box)
                && is_numeric($box['x'] ?? null) && is_numeric($box['y'] ?? null)
                && is_numeric($box['w'] ?? null) && is_numeric($box['h'] ?? null))
            ->map(fn ($box) => [
                'x' => $clamp($box['x']),
                'y' => $clamp($box['y']),
                'w' => $clamp($box['w']),
                'h' => $clamp($box['h']),
            ])
            ->filter(fn ($box) => $box['w'] > 0 && $box['h'] > 0)
            ->values()
            ->all();
    }

    /**
     * Appelle le microservice de détection d'objets configuré (YOLOv8, voir
     * config/services.php). Retourne `null` — jamais une exception — quand
     * il n'est pas configuré, injoignable ou répond quelque chose
     * d'illisible : le comptage et le floutage ont chacun leur propre repli,
     * et une panne d'infrastructure ne doit jamais faire échouer une
     * soumission terrain déjà enregistrée.
     */
    private function detectWithObjectDetector(string $absolutePath): ?array
    {
        if ($this->detectorUrl === null) {
            return null;
        }

        try {
            $request = Http::timeout((int) config('services.vision.detector_timeout', 30));

            if ($token = config('services.vision.detector_token')) {
                $request = $request->withToken($token);
            }

            $response = $request
                ->attach('image', file_get_contents($absolutePath), basename($absolutePath))
                ->post($this->detectorUrl);

            if ($response->failed()) {
                Log::warning('AIService: détecteur d\'objets en erreur', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 500),
                ]);

                return null;
            }

            $parsed = $response->json();

            return is_array($parsed) ? $parsed : null;
        } catch (\Throwable $e) {
            Log::warning('AIService: détecteur d\'objets injoignable', ['exception' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * B/C — OCR de facture : lit une photo de facture/reçu et en extrait
     * montant/fournisseur/date, plus une suggestion de ligne budgétaire
     * parmi celles EXISTANTES du projet (jamais une catégorie inventée).
     * Toujours `null` en mode démo — contrairement à
     * analyzePhotoPlausibility() (qui peut se permettre un défaut neutre
     * 'pass'), inventer un montant ici présenterait un chiffre fictif comme
     * une lecture réelle, exactement ce que estimateHeadcount() refuse déjà
     * de faire pour la même raison. L'utilisateur reste toujours maître de
     * corriger avant soumission — jamais auto-soumis.
     */
    public function extractInvoiceData(string $photoPath, \Illuminate\Support\Collection $budgetLines): ?array
    {
        if ($this->useMock) {
            return null;
        }

        $absolutePath = Storage::disk('public')->path($photoPath);
        if (!is_file($absolutePath)) {
            return null;
        }

        $mimeType = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/jpeg';
        $base64 = base64_encode(file_get_contents($absolutePath));

        $systemPrompt = "Tu lis une photo de facture ou de reçu soumis comme justificatif de dépense pour un projet ONG. "
            . "Extrais le montant total, le nom du fournisseur, et la date si visible. On te fournit aussi la liste "
            . "EXACTE des lignes budgétaires déjà définies pour ce projet (id, catégorie) — suggère celle qui correspond "
            . "le mieux au contenu de la facture. N'invente jamais une ligne qui n'est pas dans la liste : si aucune ne "
            . "correspond clairement, renvoie null pour suggested_budget_line_id. Réponds STRICTEMENT en JSON, sans "
            . 'texte autour ni bloc de code : {"amount": 0, "vendor": "...", "date": "YYYY-MM-DD ou null", '
            . '"suggested_budget_line_id": 0, "confidence": 0.0}.';

        $userContent = json_encode([
            'lignes_budgetaires_du_projet' => $budgetLines->map(fn ($b) => ['id' => $b->id, 'categorie' => $b->category])->values(),
        ], JSON_UNESCAPED_UNICODE);

        $result = $this->callVisionAI($systemPrompt, $userContent, $base64, $mimeType, 400);

        if ($result['failed']) {
            return null;
        }

        $parsed = json_decode($this->stripCodeFences($result['response']), true);
        if (!is_array($parsed) || !isset($parsed['amount']) || !is_numeric($parsed['amount'])) {
            return null;
        }

        $validLineIds = $budgetLines->pluck('id')->all();
        $suggestedLineId = $parsed['suggested_budget_line_id'] ?? null;

        return [
            'amount' => (float) $parsed['amount'],
            'vendor' => is_string($parsed['vendor'] ?? null) ? $parsed['vendor'] : null,
            'date' => is_string($parsed['date'] ?? null) ? $parsed['date'] : null,
            'suggested_budget_line_id' => in_array($suggestedLineId, $validLineIds, true) ? (int) $suggestedLineId : null,
            'confidence' => (float) ($parsed['confidence'] ?? 0.5),
        ];
    }

    private function stripCodeFences(?string $text): string
    {
        return trim(preg_replace('/^```(?:json)?|```$/m', '', trim((string) $text)));
    }

    private function callVisionAI(string $systemPrompt, string $userMessage, string $base64Image, string $mimeType, int $maxTokens = 300): array
    {
        try {
            return $this->provider === 'gemini'
                ? $this->callGeminiVision($systemPrompt, $userMessage, $base64Image, $mimeType, $maxTokens)
                : $this->callOpenAiVision($systemPrompt, $userMessage, $base64Image, $mimeType, $maxTokens);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('AIService: connexion au fournisseur IA (vision) impossible', [
                'provider' => $this->provider,
                'model' => $this->model,
                'exception' => $e->getMessage(),
            ]);

            return ['response' => null, 'failed' => true];
        }
    }

    private function callGeminiVision(string $systemPrompt, string $userMessage, string $base64Image, string $mimeType, int $maxTokens): array
    {
        $response = Http::timeout(30)
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key={$this->apiKey}", [
                'system_instruction' => ['parts' => [['text' => $systemPrompt]]],
                'contents' => [[
                    'role' => 'user',
                    'parts' => [
                        ['text' => $userMessage],
                        ['inline_data' => ['mime_type' => $mimeType, 'data' => $base64Image]],
                    ],
                ]],
                'generationConfig' => [
                    // Same thinking-budget-overshoot issue as callGemini() above.
                    'maxOutputTokens' => $maxTokens + 1024,
                    'thinkingConfig' => ['thinkingBudget' => 512],
                ],
            ]);

        $text = $response->json('candidates.0.content.parts.0.text');
        $failed = $response->failed() || empty($text);

        if ($failed) {
            $this->logProviderFailure('gemini-vision', $response);
        }

        return ['response' => $text, 'failed' => $failed];
    }

    private function callOpenAiVision(string $systemPrompt, string $userMessage, string $base64Image, string $mimeType, int $maxTokens): array
    {
        $response = Http::withHeaders(['Authorization' => "Bearer {$this->apiKey}"])
            ->timeout(30)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => [
                        ['type' => 'text', 'text' => $userMessage],
                        ['type' => 'image_url', 'image_url' => ['url' => "data:{$mimeType};base64,{$base64Image}"]],
                    ]],
                ],
                'max_tokens' => $maxTokens,
            ]);

        $text = $response->json('choices.0.message.content');
        $failed = $response->failed() || empty($text);

        if ($failed) {
            $this->logProviderFailure('openai-vision', $response);
        }

        return ['response' => $text, 'failed' => $failed];
    }

    private function getRiskLevel(float $score): string
    {
        if ($score >= 75) return 'CRITICAL';
        if ($score >= 50) return 'HIGH';
        if ($score >= 25) return 'MEDIUM';
        return 'LOW';
    }
}
