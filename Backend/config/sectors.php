<?php

/**
 * Onboarding sector presets (see OnboardingController). These are suggested
 * starting points shown to a super_admin during first-login onboarding —
 * not enforced constraints. KPI templates and risk categories aren't created
 * as real rows here (a KPI needs a project, which doesn't exist yet); they're
 * stored on the organisation and surfaced later when a coordinator creates
 * their first project/risk.
 *
 * extra_fields: sector-specific fields for the dynamic project-creation form
 * (Priority 1 of the project-creation correction). Same convention as
 * FieldForm.schema_json ({ fields: [{ name, type, label, options? }] }) for
 * consistency across the app — rendered by DynamicFormField.vue. Supported
 * types: text/number/select/boolean/date (the same set the Flutter field
 * form renderer supports).
 */
return [
    'options' => [
        'ngo' => [
            'label' => 'Programme humanitaire / ONG',
            'beneficiary_label' => 'Bénéficiaires',
            'kpi_templates' => [
                'Nombre de bénéficiaires touchés',
                "Taux de satisfaction des bénéficiaires",
                "Nombre d'activités réalisées",
            ],
            'risk_categories' => ['Opérationnel', 'Sécurité', 'Financier', 'Conformité'],
            'extra_fields' => [
                ['name' => 'intervention_zone', 'type' => 'text', 'label' => "Zone d'intervention géographique"],
                ['name' => 'funding_source', 'type' => 'select', 'label' => 'Source de financement principale', 'options' => ['Bailleur institutionnel', 'Dons privés', 'Financement mixte']],
            ],
        ],
        'government' => [
            'label' => 'Institution publique',
            'beneficiary_label' => 'Citoyens',
            'kpi_templates' => [
                'Taux de couverture territoriale',
                'Délai de mise en œuvre',
                'Nombre de citoyens impactés',
            ],
            'risk_categories' => ['Réglementaire', 'Opérationnel', 'Réputationnel', 'Financier'],
            'extra_fields' => [
                ['name' => 'administrative_level', 'type' => 'select', 'label' => 'Niveau administratif concerné', 'options' => ['National', 'Régional', 'Communal']],
                ['name' => 'legal_reference', 'type' => 'text', 'label' => 'Référence légale/décret associé'],
            ],
        ],
        'private' => [
            'label' => 'Entreprise privée (RSE/impact)',
            'beneficiary_label' => 'Clients',
            'kpi_templates' => [
                'ROI social',
                'Nombre de collaborateurs impliqués',
                "Réduction d'empreinte carbone",
            ],
            'risk_categories' => ['Financier', 'Réputationnel', 'Opérationnel', 'Conformité'],
            'extra_fields' => [
                ['name' => 'client_name', 'type' => 'text', 'label' => 'Nom du client'],
                ['name' => 'contract_value', 'type' => 'number', 'label' => 'Valeur du contrat'],
            ],
        ],
        'donor' => [
            'label' => 'Bailleur de fonds',
            'beneficiary_label' => 'Projets financés',
            'kpi_templates' => [
                'Taux de décaissement',
                'Nombre de projets financés',
                'Taux de réussite des projets financés',
            ],
            'risk_categories' => ['Financier', 'Fiduciaire', 'Réputationnel'],
            'extra_fields' => [
                ['name' => 'grant_reference', 'type' => 'text', 'label' => 'Référence de la subvention'],
                ['name' => 'reporting_frequency', 'type' => 'select', 'label' => 'Fréquence de reporting exigée', 'options' => ['Mensuelle', 'Trimestrielle', 'Annuelle']],
            ],
        ],
        'research' => [
            'label' => 'Recherche & développement',
            'beneficiary_label' => 'Participants',
            'kpi_templates' => [
                'Nombre de publications',
                "Taux d'adoption des résultats",
                'Nombre de partenariats de recherche',
            ],
            'risk_categories' => ['Éthique', 'Méthodologique', 'Financier'],
            'extra_fields' => [
                ['name' => 'research_domain', 'type' => 'text', 'label' => 'Domaine de recherche'],
                ['name' => 'ethics_approval', 'type' => 'boolean', 'label' => 'Approbation éthique obtenue'],
            ],
        ],
        'other' => [
            'label' => 'Autre',
            'beneficiary_label' => 'Parties prenantes',
            'kpi_templates' => [
                "Nombre de bénéficiaires/parties prenantes touchés",
                "Taux d'avancement global",
            ],
            'risk_categories' => ['Opérationnel', 'Financier', 'Réputationnel'],
            'extra_fields' => [],
        ],
    ],
];
