<?php

/**
 * Partie E of the project-lifecycle consolidation: dynamic form fields, KPI
 * templates, and risk categories now depend on the PROJECT TYPE chosen at
 * each project's creation — not the organisation's sector (see
 * config/sectors.php, kept for general vocabulary only, e.g.
 * beneficiary_label). See AIService::generateBudgetSuggestion()/
 * generateRiskSuggestions(), which read this config via Project::project_type.
 *
 * extra_fields is a CATALOGUE of available fields, not all active by
 * default — the project-creation "+" picker lets the coordinator add them
 * one at a time (fixed name/type/label defined here, no free-form naming).
 * Same convention as sectors.php's extra_fields, rendered by
 * DynamicFormField.vue: { name, type, label, options? }.
 */
return [
    'options' => [
        'intervention_terrain' => [
            'label' => 'Intervention terrain',
            'description' => 'Distribution, sensibilisation ou appui direct auprès de bénéficiaires sur le terrain.',
            'kpi_templates' => [
                'Nombre de bénéficiaires touchés',
                "Nombre d'activités réalisées sur le terrain",
                'Taux de couverture de la zone ciblée',
            ],
            'risk_categories' => ['Sécurité', 'Logistique', 'Opérationnel', 'Climatique'],
            'extra_fields' => [
                ['name' => 'zone_intervention', 'type' => 'text', 'label' => "Zone d'intervention"],
                ['name' => 'target_beneficiaries', 'type' => 'number', 'label' => 'Bénéficiaires ciblés'],
            ],
        ],
        'research_evaluation' => [
            'label' => 'Recherche & évaluation',
            'description' => 'Étude, évaluation d\'impact ou recherche appliquée.',
            'kpi_templates' => [
                'Nombre de publications/rapports produits',
                "Taux d'adoption des recommandations",
                'Nombre de participants à l\'étude',
            ],
            'risk_categories' => ['Éthique', 'Méthodologique', 'Financier'],
            'extra_fields' => [
                ['name' => 'methodology', 'type' => 'text', 'label' => 'Méthodologie'],
                ['name' => 'ethics_committee', 'type' => 'boolean', 'label' => "Comité d'éthique requis"],
            ],
        ],
        'training' => [
            'label' => 'Formation',
            'description' => 'Renforcement de capacités, formation ou transfert de compétences.',
            'kpi_templates' => [
                'Nombre de personnes formées',
                'Taux de réussite aux évaluations',
                'Nombre de sessions réalisées',
            ],
            'risk_categories' => ['Logistique', 'Pédagogique', 'Opérationnel'],
            'extra_fields' => [
                ['name' => 'target_audience', 'type' => 'text', 'label' => 'Public cible'],
                ['name' => 'planned_sessions', 'type' => 'number', 'label' => 'Sessions prévues'],
            ],
        ],
        'infrastructure' => [
            'label' => 'Infrastructure',
            'description' => 'Construction, réhabilitation ou équipement d\'infrastructures.',
            'kpi_templates' => [
                "Taux d'avancement des travaux",
                "Nombre d'infrastructures livrées",
                'Conformité aux normes techniques',
            ],
            'risk_categories' => ['Technique', 'Sécurité', 'Financier', 'Fournisseur'],
            'extra_fields' => [
                ['name' => 'construction_site', 'type' => 'text', 'label' => 'Site de construction'],
                ['name' => 'main_supplier', 'type' => 'text', 'label' => 'Fournisseur principal'],
            ],
        ],
        'advocacy' => [
            'label' => 'Plaidoyer',
            'description' => 'Sensibilisation, communication ou plaidoyer institutionnel.',
            'kpi_templates' => [
                'Portée des messages diffusés',
                'Nombre de décideurs mobilisés',
                'Nombre de campagnes menées',
            ],
            'risk_categories' => ['Réputationnel', 'Politique', 'Opérationnel'],
            'extra_fields' => [
                ['name' => 'target_audience', 'type' => 'text', 'label' => 'Public cible'],
                ['name' => 'diffusion_channels', 'type' => 'select', 'label' => 'Canaux de diffusion', 'options' => ['Radio', 'TV', 'Réseaux sociaux', 'Presse écrite', 'Mixte']],
            ],
        ],
        'other' => [
            'label' => 'Autre',
            'description' => 'Projet ne correspondant à aucune catégorie ci-dessus.',
            'kpi_templates' => [
                "Nombre de bénéficiaires/parties prenantes touchés",
                "Taux d'avancement global",
            ],
            'risk_categories' => ['Opérationnel', 'Financier', 'Réputationnel'],
            'extra_fields' => [],
        ],
    ],
];
