<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapport - {{ $report->title }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #16233b; background: #fff; }

        /* Header — sobre, logo + nom de la plateforme, une seule ligne d'accent doré */
        .header { padding: 24px 30px 18px; border-bottom: 2px solid #b08b3f; }
        .header-top { display: flex; align-items: center; gap: 12px; }
        .header-brand { font-size: 17px; font-weight: bold; color: #16233b; letter-spacing: 0.5px; }
        .header-subtitle { font-size: 10px; color: #5b6474; margin-top: 1px; }
        .report-title { font-size: 16px; font-weight: bold; color: #16233b; margin-top: 16px; }

        /* Content */
        .content { padding: 22px 30px 70px; }
        h2 { font-size: 14px; font-weight: bold; color: #16233b; border-bottom: 1px solid #b08b3f; padding-bottom: 5px; margin: 20px 0 12px 0; }
        h3 { font-size: 12px; font-weight: bold; color: #5b6474; margin: 15px 0 8px 0; }

        /* KPI Cards — neutres par défaut ; la couleur n'apparaît que pour un signal réellement critique */
        .kpi-grid { display: flex; gap: 12px; margin-bottom: 20px; }
        .kpi-card { flex: 1; background: #f7f6f3; border: 1px solid #dde1e6; border-radius: 6px; padding: 14px; text-align: center; }
        .kpi-card .value { font-size: 21px; font-weight: bold; color: #16233b; }
        .kpi-card .label { font-size: 9px; color: #5b6474; margin-top: 4px; text-transform: uppercase; letter-spacing: 0.4px; }
        .kpi-card.warning .value { color: #9a6a1f; }
        .kpi-card.danger .value { color: #a33b3b; }

        /* Progress bar — doré par défaut, rouge seulement en dépassement réel */
        .progress-wrap { background: #dde1e6; border-radius: 99px; height: 10px; margin-bottom: 5px; }
        .progress-fill { height: 10px; border-radius: 99px; background: #16233b; }
        .progress-fill.success { background: #4a7c59; }
        .progress-fill.warning { background: #b08b3f; }
        .progress-fill.danger { background: #a33b3b; }

        /* Tables */
        table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
        th { background: #16233b; color: #ffffff; padding: 8px 12px; text-align: left; font-size: 10px; font-weight: bold; letter-spacing: 0.3px; }
        td { padding: 7px 12px; border-bottom: 1px solid #dde1e6; font-size: 11px; }
        tr:nth-child(even) td { background: #f7f6f3; }

        /* Status badges — un seul style neutre + rouge réservé au vraiment critique */
        .badge { display: inline-block; padding: 2px 9px; border-radius: 99px; font-size: 9px; font-weight: bold; background: #dde1e6; color: #16233b; }
        .badge-danger { background: #f3dede; color: #8a2f2f; }
        .badge-warning { background: #ecdfb8; color: #7a5a1e; }
        .badge-success { background: #dbe6dd; color: #35573f; }

        /* AI Section */
        .ai-box { background: #f7f6f3; border: 1px solid #dde1e6; border-radius: 6px; padding: 15px; margin-bottom: 20px; }
        .ai-box .ai-header { font-weight: bold; color: #16233b; margin-bottom: 10px; font-size: 12px; }
        .rec-item { padding: 8px 12px; background: white; border-left: 3px solid #b08b3f; margin-bottom: 8px; border-radius: 0 6px 6px 0; }
        .rec-item.critical { border-color: #a33b3b; }
        .rec-item.high { border-color: #9a6a1f; }
        .rec-item .rec-title { font-weight: bold; font-size: 11px; color: #16233b; }
        .rec-item .rec-desc { font-size: 10px; color: #5b6474; margin-top: 3px; }

        /* Footer — infos de génération reportées ici, en bas de chaque page */
        .footer { position: fixed; bottom: 0; left: 0; right: 0; padding: 10px 30px; border-top: 1px solid #dde1e6; font-size: 9px; color: #5b6474; }
        .footer-row { display: flex; justify-content: space-between; }
    </style>
</head>
<body>

    {{-- HEADER --}}
    <div class="header">
        <div class="header-top">
            {{-- dompdf ne rend pas les <svg> inline de façon fiable — logo
                 embarqué en PNG base64 (resources/images/nexova-logo.png,
                 mêmes proportions que public/logo.svg de l'app web). --}}
            <img src="data:image/png;base64,{{ base64_encode(file_get_contents(resource_path('images/nexova-logo.png'))) }}" width="34" height="34" alt="NEXOVA">
            <div>
                <div class="header-brand">NEXOVA</div>
                <div class="header-subtitle">Plateforme de Suivi-Évaluation de Projets et Programmes</div>
            </div>
        </div>
        <div class="report-title">{{ $report->title }}</div>
        @if(($report->type ?? null) === 'funder' && $project->funder_name)
        <div class="header-subtitle" style="margin-top:6px;font-size:11px;color:#16233b;">Bailleur : {{ $project->funder_name }}</div>
        @endif
    </div>

    {{-- FOOTER (rendu en bas de chaque page par dompdf) --}}
    <div class="footer">
        <div class="footer-row">
            <span>Généré le : {{ now()->format('d/m/Y à H:i') }}</span>
            <span>Projet : {{ $project->name }}</span>
        </div>
        <div class="footer-row" style="margin-top:3px">
            <span>Organisation : {{ $project->organisation->name ?? 'N/A' }}</span>
            <span>Par : {{ $report->user->name ?? 'Système' }}</span>
        </div>
    </div>

    <div class="content">

        {{-- ═══ RÉSUMÉ DU PROJET ═══ --}}
        <h2>Résumé Exécutif du Projet</h2>

        <div class="kpi-grid">
            <div class="kpi-card">
                <div class="value">{{ $stats['progress_pct'] }}%</div>
                <div class="label">Avancement Global</div>
            </div>
            <div class="kpi-card {{ $stats['budget_pct'] > 90 ? 'danger' : ($stats['budget_pct'] > 75 ? 'warning' : '') }}">
                <div class="value">{{ $stats['budget_pct'] }}%</div>
                <div class="label">Budget Consommé</div>
            </div>
            <div class="kpi-card {{ $stats['kpi_on_track'] < $stats['kpi_total'] ? 'warning' : '' }}">
                <div class="value">{{ $stats['kpi_on_track'] }}/{{ $stats['kpi_total'] }}</div>
                <div class="label">KPIs dans les Cibles</div>
            </div>
            <div class="kpi-card {{ $stats['delayed_activities'] > 0 ? 'danger' : '' }}">
                <div class="value">{{ $stats['delayed_activities'] }}</div>
                <div class="label">Activités en Retard</div>
            </div>
        </div>

        {{-- Barre de progression --}}
        @php
            $pct = $stats['progress_pct'];
            $cls = $pct >= 70 ? 'success' : ($pct >= 40 ? 'warning' : 'danger');
        @endphp
        <p style="font-size:10px;color:#5b6474;margin-bottom:4px;">Progression des activités</p>
        <div class="progress-wrap"><div class="progress-fill {{ $cls }}" style="width:{{ $pct }}%"></div></div>
        <p style="font-size:10px;color:#5b6474;text-align:right;margin-bottom:15px;">{{ $pct }}% complété</p>

        {{-- A6 — synthèse narrative générée automatiquement à partir des
             données ci-dessus, toujours marquée "brouillon — à relire" :
             jamais envoyée au bailleur sans relecture humaine. --}}
        @if(!empty($narrative))
        <h2>Synthèse (brouillon IA — à relire avant envoi)</h2>
        <div class="ai-box">
            @foreach(explode("\n\n", trim($narrative)) as $paragraph)
                @if(trim($paragraph) !== '')
                <p style="font-size:11px;color:#16233b;margin-bottom:8px;line-height:1.5;">{{ trim($paragraph) }}</p>
                @endif
            @endforeach
        </div>
        @endif

        {{-- ═══ ACTIVITÉS ═══ --}}
        @if(isset($activities) && $activities->count())
        <h2>Activités du Projet</h2>
        <table>
            <thead>
                <tr>
                    <th>Activité</th>
                    <th>Début</th>
                    <th>Fin prévue</th>
                    <th>Statut</th>
                </tr>
            </thead>
            <tbody>
            @foreach($activities as $activity)
                @php
                    $badgeClass = match($activity->status) {
                        'completed' => 'badge-success',
                        'blocked' => 'badge-danger',
                        default => 'badge'
                    };
                    $statusLabel = match($activity->status) {
                        'completed' => 'Terminée',
                        'in_progress' => 'En cours',
                        'blocked' => 'Bloquée',
                        default => ucfirst($activity->status)
                    };
                @endphp
                <tr>
                    <td>{{ $activity->name }}</td>
                    <td>{{ \Carbon\Carbon::parse($activity->start_date)->format('d/m/Y') }}</td>
                    <td>{{ \Carbon\Carbon::parse($activity->end_date)->format('d/m/Y') }}</td>
                    <td><span class="badge {{ $badgeClass }}">{{ $statusLabel }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif

        {{-- ═══ KPIs ═══ --}}
        @if(isset($kpis) && $kpis->count())
        <h2>Indicateurs Clés de Performance (KPI)</h2>
        <table>
            <thead>
                <tr>
                    <th>Indicateur</th>
                    <th>Cible</th>
                    <th>Valeur Actuelle</th>
                    <th>Unité</th>
                    <th>Réalisation</th>
                    <th>Statut</th>
                </tr>
            </thead>
            <tbody>
            @foreach($kpis as $kpi)
                @php
                    $pctKpi = $kpi->target_value > 0 ? min(100, round(($kpi->current_value / $kpi->target_value) * 100)) : 0;
                    $onTrack = $kpi->isOnTrack();
                @endphp
                <tr>
                    <td>{{ $kpi->name }}</td>
                    <td>{{ number_format($kpi->target_value, 2) }}</td>
                    <td>{{ number_format($kpi->current_value, 2) }}</td>
                    <td>{{ $kpi->unit }}</td>
                    <td>
                        <div class="progress-wrap" style="height:7px;margin-bottom:2px">
                            <div class="progress-fill {{ $onTrack ? 'success' : 'danger' }}" style="width:{{ $pctKpi }}%"></div>
                        </div>
                        {{ $pctKpi }}%
                    </td>
                    <td><span class="badge {{ $onTrack ? 'badge-success' : 'badge-danger' }}">{{ $onTrack ? 'En cible' : 'Hors cible' }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif

        {{-- ═══ FINANCES ═══ --}}
        @if(isset($budgetLines) && $budgetLines->count())
        <h2>Synthèse Financière</h2>
        <table>
            <thead>
                <tr>
                    <th>Ligne Budgétaire</th>
                    <th>Alloué (FCFA)</th>
                    <th>Dépensé (FCFA)</th>
                    <th>Solde (FCFA)</th>
                    <th>Utilisation</th>
                </tr>
            </thead>
            <tbody>
            @php $totAlloc = 0; $totSpent = 0; @endphp
            @foreach($budgetLines as $line)
                @php
                    $bal = $line->allocated - $line->spent;
                    $pctLine = $line->allocated > 0 ? min(100, round(($line->spent / $line->allocated) * 100)) : 0;
                    $totAlloc += $line->allocated;
                    $totSpent += $line->spent;
                @endphp
                <tr>
                    <td>{{ $line->category }}</td>
                    <td>{{ number_format($line->allocated, 0, ',', ' ') }}</td>
                    <td>{{ number_format($line->spent, 0, ',', ' ') }}</td>
                    <td style="color:{{ $bal < 0 ? '#a33b3b' : '#16233b' }}">{{ number_format($bal, 0, ',', ' ') }}</td>
                    <td>
                        <div class="progress-wrap" style="height:7px;margin-bottom:2px">
                            <div class="progress-fill {{ $pctLine > 90 ? 'danger' : ($pctLine > 75 ? 'warning' : 'success') }}" style="width:{{ $pctLine }}%"></div>
                        </div>
                        {{ $pctLine }}%
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p style="text-align:right;font-weight:bold;font-size:11px;margin-top:-10px;margin-bottom:20px;color:#16233b;">
            Total dépensé : {{ number_format($totSpent, 0, ',', ' ') }} / {{ number_format($totAlloc, 0, ',', ' ') }} FCFA
        </p>
        @endif

        {{-- ═══ DÉTAIL DES DÉPENSES (bailleur) ═══ --}}
        @if(isset($funderExpenses) && $funderExpenses->count())
        <h2>Détail des Dépenses</h2>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Ligne budgétaire</th>
                    <th>Description</th>
                    <th>Montant (FCFA)</th>
                    <th>Statut</th>
                    <th>Pièces jointes</th>
                </tr>
            </thead>
            <tbody>
            @foreach($funderExpenses as $expense)
                @php
                    $expStatusBadge = match($expense->status) {
                        'validated' => 'badge-success',
                        'rejected' => 'badge-danger',
                        default => 'badge-warning',
                    };
                    $expStatusLabel = match($expense->status) {
                        'validated' => 'Validée',
                        'rejected' => 'Rejetée',
                        default => 'En attente',
                    };
                @endphp
                <tr>
                    <td>{{ optional($expense->created_at)->format('d/m/Y') }}</td>
                    <td>{{ $expense->budget_line_category }}</td>
                    <td>{{ $expense->description ?: '—' }}</td>
                    <td>{{ number_format($expense->amount, 0, ',', ' ') }}</td>
                    <td><span class="badge {{ $expStatusBadge }}">{{ $expStatusLabel }}</span></td>
                    <td>{{ $expense->attachments->count() ?: ($expense->proof_url ? 1 : 0) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif

        {{-- ═══ RISQUES ═══ --}}
        @if(isset($risks) && $risks->count())
        <h2>Registre des Risques</h2>
        <table>
            <thead>
                <tr>
                    <th>Risque</th>
                    <th>Catégorie</th>
                    <th>Probabilité</th>
                    <th>Impact</th>
                    <th>Niveau</th>
                    <th>Statut</th>
                    <th>Atténuation</th>
                </tr>
            </thead>
            <tbody>
            @foreach($risks as $risk)
                @php
                    $level = $risk->getRiskLevel();
                    $levelBadgeClass = match($level) {
                        'CRITICAL' => 'badge-danger',
                        'HIGH' => 'badge-warning',
                        default => 'badge',
                    };
                    $statusLabel = match($risk->status) {
                        'identified' => 'Identifié',
                        'monitored' => 'Sous surveillance',
                        'mitigated' => 'Atténué',
                        'closed' => 'Clôturé',
                        default => ucfirst($risk->status)
                    };
                @endphp
                <tr>
                    <td>{{ $risk->title }}</td>
                    <td>{{ $risk->category }}</td>
                    <td>{{ $risk->probability }}/5</td>
                    <td>{{ $risk->impact }}/5</td>
                    <td><span class="badge {{ $levelBadgeClass }}">{{ $level }}</span></td>
                    <td><span class="badge">{{ $statusLabel }}</span></td>
                    <td>{{ $risk->mitigation ?: '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif

        {{-- ═══ RECOMMANDATIONS IA ═══ --}}
        @if(isset($aiRecommendations) && count($aiRecommendations))
        <h2>Recommandations Intelligentes (IA)</h2>
        <div class="ai-box">
            <div class="ai-header">Analyse générée par le moteur d'intelligence artificielle NEXOVA</div>
            @foreach($aiRecommendations as $rec)
                @php
                    $content = is_array($rec->content) ? $rec->content : json_decode($rec->content, true);
                    $priority = strtolower($content['priority'] ?? 'medium');
                @endphp
                <div class="rec-item {{ $priority === 'critical' ? 'critical' : ($priority === 'high' ? 'high' : '') }}">
                    <div class="rec-title">{{ $content['title'] ?? 'Recommandation' }}</div>
                    <div class="rec-desc">{{ $content['description'] ?? $rec->content }}</div>
                </div>
            @endforeach
        </div>
        @endif

    </div>

</body>
</html>
