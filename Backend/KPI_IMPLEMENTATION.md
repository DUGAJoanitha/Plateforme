# Analyse de l'implémentation des KPI

## Le modèle de données

Deux entités : **`KPI`** (l'indicateur) et **`KPIMeasure`** (chaque mesure = point d'historique).

- `kpis` : `project_id`, `type`, `name`, `target_value`, `current_value`, `unit`, `frequency`, `baseline`, + `budget_line_id`, `goal_id` (`app/Models/KPI.php`)
- `kpi_measures` : `value`, `source` (manual / field_collection / budget_sync / activity_sync), `collected_by`, `collected_at` (`app/Models/KPIMeasure.php`)

## 3 types de KPI — c'est le cœur du design

**1. `project`** — mesuré à la main ou via les formulaires terrain. Chaque mesure est un *incrément* : `current_value` = **somme cumulée** de toutes les mesures (`recalculateCurrentValueFromMeasures()`). Ex. "15 personnes formées cette semaine" → 15 s'ajoute.

**2. `financial`** — jamais saisi à la main. `syncFromBudget()` recalcule `target_value = alloué` et `current_value = dépensé` depuis le module Finance :
- via `budget_line_id` → une ligne précise (allocated vs spent)
- `budget_line_id = null` → tout le projet (budget_total vs somme des lignes)

**3. `activity`** — pareil, mais depuis les activités : `syncFromActivities()` = **activités terminées vs total**, pour un `goal_id` précis ou tout le projet. Unité = "activités".

## Comment les valeurs se maintiennent automatiquement

C'est le point clé : aucun calcul à la main pour financial/activity. Des **hooks `saved()`** sur les modèles sources déclenchent le resync :

| Événement | Hook | Effet |
|---|---|---|
| Une BudgetLine est créée/modifiée | `BudgetLine::booted()` | Auto-crée le KPI "Budget consommé" si absent + resync |
| `budget_total` du projet change | `Project::booted()` | Resync les KPI financiers globaux |
| Une activité est créée/modifiée | `Activity::booted()` | Auto-crée "Activités réalisées" si absent + resync |
| Soumission terrain **validée** liée à un KPI (via `fieldForms`) | `FieldController::validateSubmission` | Crée une mesure `field_collection` + recalcul |

Chaque resync logge aussi une mesure (`source = budget_sync`/`activity_sync`), donc même les KPI auto-calculés ont un historique pour le graphique de tendance.

## Le calcul de performance

- `calculatePerformance()` = `current/target × 100` (peut dépasser 100)
- `isOnTrack()` — le seuil n'est pas fixe : `onTrackThreshold(risk_score) = clamp(70 - risk/10, 50, 70)`. Un projet déjà jugé risqué par l'IA a une barre plus basse (70% → 60%) pour qu'un KPI compte comme "sain".
- Tendance (improving / stable / declining) : comparaison de la moyenne des 3 dernières mesures vs les précédentes, ±5% (`KPIController::calculateTrend`)
- Franchir le seuil ON TRACK déclenche une **notification `kpi_milestone`** aux coordinator/se_manager

## API (routes `api.php`, tout sous `/{project}/kpis`)

`GET /` (liste), `POST /` (création), `PUT /{kpi}`, `POST /{kpi}/measures` (saisie manuelle), `GET /{kpi}/history`, `GET /{kpi}/performance`, `DELETE /{kpi}`. Plus les suggestions IA : `GET/POST /suggestions`, `generate-suggestions`, `POST /kpi-suggestions/{id}/accept|reject`.

## Permissions (`app/Policies/KPIPolicy.php`)

- **coordinator / se_manager / super_admin** : tout (sauf `delete` réservé à coordinator/super_admin)
- **field_agent** : lecture seule, **uniquement** les KPI liés via un FieldForm à une de leurs activités assignées (`isAccessibleToFieldAgent()`) ; interdits de saisie manuelle — leur seul levier est la collecte terrain automatique
- **accountant / partner** : aucun accès

## Le lien avec les OKR

Double relation avec les Goals : `goal_kpi` (many-to-many, un KPI contribue à la progression d'un Goal) et `goal_id` (sens inverse — le Goal *alimente* le KPI `activity`). Et un KPI `financial`/`activity` peut être lié à un budget line ou un goal, ou rester `null` = agrégat projet entier.

**En résumé** : un KPI "project" est un compteur cumulatif alimenté manuellement ou par le terrain ; les KPI "financial" et "activity" sont des miroirs auto-synchronisés du module Finance et des activités via des hooks Eloquent — l'utilisateur ne peut jamais les saisir à la main, donc ils ne peuvent pas dériver de la réalité. La performance est jugée contre un seuil dynamique lié au risque du projet.
