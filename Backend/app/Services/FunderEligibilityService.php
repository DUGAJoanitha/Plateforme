<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Str;

/**
 * Plan §D — vérifie une dépense contre les règles d'éligibilité des
 * bailleurs finançant son projet (FunderEligibilityRule). Purement
 * déterministe (correspondance de mots-clés / comparaison de montant),
 * volontairement sans IA — pas besoin d'un modèle pour ça, et ça reste
 * disponible même si le fournisseur IA est en panne/quota épuisé.
 *
 * Ne bloque jamais rien : chaque violation détectée devient une alerte
 * informative (Expense::eligibility_warnings), visible au comptable avant
 * sa décision de paiement — les règles bailleur ont des exceptions dans la
 * vraie vie, la décision finale reste humaine.
 */
class FunderEligibilityService
{
    /**
     * @return array<int, string> messages des règles violées (vide si aucune)
     */
    public function evaluate(Project $project, float $amount, string $description): array
    {
        $funders = $project->projectFunders()->with('funder.eligibilityRules')->get()->pluck('funder')->filter();
        if ($funders->isEmpty()) {
            return [];
        }

        $warnings = [];
        $normalizedDescription = Str::lower($description);

        foreach ($funders as $funder) {
            foreach ($funder->eligibilityRules as $rule) {
                $violated = match ($rule->rule_type) {
                    'forbidden_keyword' => $this->matchesForbiddenKeyword($normalizedDescription, $rule->config_json),
                    'amount_cap' => $this->exceedsAmountCap($amount, $rule->config_json),
                    default => false,
                };

                if ($violated) {
                    $warnings[] = "{$funder->name} : {$rule->message}";
                }
            }
        }

        return $warnings;
    }

    private function matchesForbiddenKeyword(string $normalizedDescription, array $config): bool
    {
        $keywords = $config['keywords'] ?? [];
        foreach ($keywords as $keyword) {
            if ($keyword !== '' && Str::contains($normalizedDescription, Str::lower($keyword))) {
                return true;
            }
        }

        return false;
    }

    private function exceedsAmountCap(float $amount, array $config): bool
    {
        $maxAmount = $config['max_amount'] ?? null;

        return is_numeric($maxAmount) && $amount > (float) $maxAmount;
    }
}
