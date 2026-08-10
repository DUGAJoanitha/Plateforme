<?php

namespace App\Exceptions;

/**
 * Thrown by AIService::generateBudgetSuggestion()/generateRiskSuggestions()
 * when Project::project_type isn't set — budget/risk suggestions are keyed
 * off the project type (config/project_types.php), not the organisation's
 * sector, so there's no generic fallback to suggest from. Callers translate
 * this into a 422 (see FinanceController/RiskController's "Régénérer"
 * actions) rather than ever returning an irrelevant suggestion.
 */
class ProjectTypeRequiredException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct("Ce projet n'a pas de type défini. Choisissez un type de projet pour activer les suggestions IA.");
    }
}
