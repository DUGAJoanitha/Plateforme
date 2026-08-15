# Plan d'implémentation — Notifications sur changements d'état/statut, par rôle et permissions

Ce document audite l'infrastructure de notification **réellement en place** (vérifié fichier par fichier, pas supposé), puis propose un plan pour combler les manques identifiés — spécifiquement pour les changements d'état/statut (activité, dépense, projet, soumission terrain), avec la bonne audience selon le rôle.

Légende : 🟢 EXISTS (déjà acquis) · 🟡 PARTIAL (base existante à compléter) · 🔴 MISSING (à construire)

---

## 1. Infrastructure existante (constat)

**Le mécanisme central** : `NotificationService::notifyUser()`/`notifyOrgRoles()` (`Backend/app/Services/NotificationService.php`) — chaque appel crée une ligne `Notification` (persistée, source de vérité pour l'historique/badge non-lu) **et** diffuse `NotificationCreated` (`ShouldBroadcastNow`, canal privé `user.{id}`) pour le push en temps réel, avec un `try/catch` qui rend l'échec du broadcast non-bloquant pour l'action déclenchante — voir §4.3 de `PLAN_FICHE_PROJET_FINANCE_AVANCEE.md`, déjà implémenté cette session.

**Types existants** (`notifications.type`, migration `2026_07_26_193909_...`) : `budget_alert`, `activity_update`, `kpi_milestone`, `risk_alert`, `system_message`, `assigned`, `mentioned`, `shared`, `overdue`, `reminder`.

**Déclencheurs déjà câblés**, avec l'audience exacte observée dans le code :

| Événement | Fichier:ligne | Audience actuelle |
|---|---|---|
| Activité assignée | `ActivityController::notifyAssignment()` | Le nouvel assigné/responsable |
| Activité : changement de statut (hors complétion) | `Activity::notifyManagersOfStatusChange()` | `se_manager` (org du projet) |
| Activité : complétion | `Activity::notifyManagersOfCompletion()` | `se_manager` |
| Activité : statut/progression (co-assignés) | `Activity::notifyUpdateToAssignees()` | Assignés + responsable (hors auteur du changement) |
| Activité en retard (quotidien) | `ScanOverdueActivities.php` | Assignés/responsable |
| Activité stagnante >14j | `ScanStaleActivities.php` | Assignés/responsable |
| Rappel échéance J-3 | `SendActivityReminders.php` | Assignés/responsable |
| Rapport à échéance proche | `SendReportReminders.php` | Demandeur du rapport |
| Dépense soumise | `FinanceController::submitExpense()` | `accountant` (+ `coordinator` si seuil dépassé) |
| Dépassement/alerte budgétaire (après validation) | `FinanceController::validateExpense()` | `coordinator`, `accountant` |
| Risque créé/détecté (manuel + IA) | `RiskController`, `ScanDetectedRisks.php` | Rôles concernés du projet |

**Ce qui n'est PAS câblé** (vérifié par absence totale d'appel `notifyUser`/`notifyOrgRoles` dans ces fichiers) :

- `ProjectController.php` — **aucun** appel. Archivage, restauration, changement de statut projet (`update()` avec `status`) : silence total.
- `FinanceController::rejectExpense()` — **aucune notification au soumetteur**, ni à la validation (`validateExpense()`) ni au rejet. Seules les alertes de seuil budgétaire notifient (coordinator/accountant), jamais "votre dépense a été validée/rejetée" à la personne qui l'a soumise.
- `FieldController` (validation/rejet de soumission terrain) — à vérifier précisément (voir §3.2), mais aucun appel `notifyUser`/`notifyOrgRoles` trouvé dans ce contrôleur lui-même.
- Le nouvel endpoint `ActivityController::setStatus()` (ajouté cette session pour "Mon travail") réutilise `Activity::update()`, donc traverse automatiquement `Activity::booted()` → notifications déjà existantes s'appliquent **sans rien ajouter** — c'est le bon comportement, à vérifier seulement que ça reste vrai si cette méthode évolue.

---

## 2. Matrice rôle × événement (cible)

Basée sur la matrice de permissions déjà établie dans `PLAN_FICHE_PROJET_FINANCE_AVANCEE.md` et le principe déjà appliqué dans le code (`BudgetLinePolicy`, `ReportPolicy`, etc.) : chaque rôle ne reçoit que ce qui relève de sa responsabilité, jamais un flux générique "tout le monde reçoit tout".

| Événement | coordinator | se_manager | field_agent | accountant | partner | super_admin |
|---|:-:|:-:|:-:|:-:|:-:|:-:|
| Activité assignée à moi | — | — | 🟢 (si assigné) | — | — | — |
| Activité : statut changé | 🔴 | 🟢 | 🟢 (co-assignés) | — | — | — |
| Activité bloquée (avec motif) | 🔴 | 🟢 | 🟢 (co-assignés) | — | — | — |
| Activité en retard / stagnante | 🟢 (assigné) | 🔴 (vue d'ensemble) | 🟢 (assigné) | — | — | — |
| Soumission terrain signalée (fraude) | 🔴 | 🟢 (existant, via dashboard — à vérifier notif dédiée) | — | — | — | — |
| Soumission validée/rejetée | — | — | 🔴 | — | — | — |
| Dépense soumise | 🟡 (si seuil) | — | — | 🟢 | — | — |
| Dépense validée/rejetée | 🔴 | — | — | — | — | — |
| Dépassement budgétaire | 🟢 | — | — | 🟢 | 🔴 (à examiner — bailleur concerné) | — |
| Projet archivé | 🔴 | 🔴 | — | — | 🔴 (si membre) | — |
| Projet restauré | — | — | — | — | — | 🔴 (acteur unique) |
| Risque créé/critique | 🟢 | 🟢 | — | — | — | — |
| KPI hors trajectoire | — | 🟢 | — | — | — | — |

*(🟢 = déjà implémenté et vérifié dans le code ; 🟡 = partiel ; 🔴 = absent, proposé ci-dessous)*

---

## 3. Gaps à combler (phasés)

### 3.1 Dépense validée/rejetée → notifier le soumetteur 🔴 — priorité haute
**Constat** : `Expense.submitted_by` existe déjà (colonne utilisée pour l'audit). `validateExpense()`/`rejectExpense()` ne notifient jamais cette personne.
**Plan** : dans les deux méthodes, après la mutation, `notifyUser($expense->submittedBy, 'budget_alert', ...)` avec le motif en cas de rejet (`$validated['reason']`, déjà collecté). Additif, aucun risque de régression — pas de changement de comportement existant, un envoi de plus.

### 3.2 Statut d'activité → notifier aussi le coordinator 🔴 — priorité moyenne
**Constat** : `notifyManagersOfStatusChange()`/`notifyManagersOfCompletion()` ciblent `se_manager` uniquement (choix déjà documenté en commentaire : "responsable S&E"). Le coordinateur, qui porte la responsabilité globale du projet, n'est notifié que s'il est lui-même assigné.
**Plan** : élargir `notifyOrgRoles(..., ['se_manager'], ...)` → `['se_manager', 'coordinator']` dans les deux méthodes. **Point de vigilance non-régression** : ça double potentiellement les notifications si un coordinator est *aussi* assigné (déjà notifié via `notifyUpdateToAssignees()`) — dédupliquer par `user_id` avant l'envoi, ou accepter le doublon ponctuel (mineur, pas une régression fonctionnelle). À trancher selon préférence produit.

### 3.3 Soumission terrain validée/rejetée → notifier l'agent 🔴 — priorité haute
**Constat** : `FieldController::validateSubmission()`/`rejectSubmission()` (déjà modifiés cette session pour le flux `awaiting_validation`) ne notifient jamais l'agent qui a soumis (`FieldSubmission.agent_id`).
**Plan** : `notifyUser($submission->agent, 'activity_update', 'Soumission traitée', ...)` dans les deux méthodes, avec le motif de rejet si applicable. Complète naturellement le flux déjà construit cette session (awaiting_validation → validation/rejet).

### 3.4 Projet archivé/restauré 🔴 — priorité moyenne
**Constat** : `ProjectController::destroy()`/`restore()` n'émettent aucune notification.
**Plan** :
- Archivage : `notifyOrgRoles($project, ['se_manager', 'coordinator'], ...)` (hors l'auteur de l'action) — et si des `partner` sont membres du projet (`project->members()->where('role','partner')`), les inclure : c'est une information directement pertinente pour un bailleur suivant ce projet.
- Restauration : `super_admin` étant le seul rôle habilité (`ProjectPolicy::restore`), pas d'audience évidente à notifier automatiquement au-delà de l'auteur lui-même — probablement pas nécessaire, sauf si on veut prévenir l'équipe projet que le projet est de nouveau actif (`notifyOrgRoles(..., ['coordinator', 'se_manager'], ...)`, optionnel).

### 3.5 Soumission signalée fraude → notification dédiée (pas seulement le dashboard) 🟡 — priorité basse
**Constat** : `data_quality_alerts` alimente déjà le dashboard S&E (`DashboardController::seManager()`), mais ce n'est pas la même chose qu'une notification push immédiate — à vérifier si `EvidenceValidationService`/`ValidateFieldSubmissionEvidenceJob` (qui pose le flag) appelle déjà `NotificationService`. **Si non** : ajouter `notifyOrgRoles($project, ['se_manager', 'coordinator'], 'risk_alert', ...)` au moment où `status = 'flagged_fraud'` est posé — c'est l'événement le plus urgent de toute la chaîne terrain (fraude potentielle), il mérite un push immédiat, pas seulement une entrée de tableau de bord consultée a posteriori.

### 3.6 Dépassement budgétaire → informer le bailleur concerné 🔴 — priorité basse, sensible
**Constat** : `partner` n'est actuellement jamais notifié d'un dépassement, même sur un projet qu'il finance.
**Plan** : à trancher avec le métier avant implémentation — un bailleur voit-il un dépassement en temps réel (transparence) ou seulement via le rapport `funder` (déjà implémenté, §6.4 de l'autre plan) à intervalle contrôlé ? Le cahier des charges limite déjà `partner` à des vues agrégées (`BudgetLinePolicy::viewSummary`) — une notification en temps réel sur un dépassement pourrait être jugée trop détaillée/prématurée avant validation comptable. **Recommandation** : ne pas notifier `partner` en temps réel ; le rapport `funder` reste le canal approprié pour cette audience. Item conservé ici pour trace de la décision, pas pour implémentation.

---

## 4. Stratégie de non-régression

Identique à la méthodologie déjà appliquée cette session (voir `PLAN_IMPLEMENTATION_SANS_REGRESSION.md` §Méthodologie) :

1. **Additif uniquement** : chaque item ci-dessus ajoute un appel `notifyUser`/`notifyOrgRoles` supplémentaire, jamais une modification du comportement des appels existants. Aucune migration nécessaire (le schéma `notifications` supporte déjà tous les types utilisés).
2. **Tests** : pour chaque item, un test `assertDatabaseHas('notifications', [...])` après l'action HTTP concernée (POST validate/reject, DELETE projet, etc.) — pattern déjà utilisé dans `SecurityTest`/`FinancePermissionsTest`/`RiskPermissionsTest` de cette session.
3. **Doublons** : avant d'élargir une audience (§3.2), vérifier qu'un même utilisateur ne reçoit pas deux notifications quasi identiques pour un seul événement (ex. assigné + manager) — soit dédupliquer explicitement, soit accepter comme comportement mineur non bloquant, à trancher au cas par cas.
4. **Phasage suggéré** : §3.1 et §3.3 en premier (gaps les plus visibles utilisateur — "j'ai soumis quelque chose et je ne sais jamais ce qu'il en advient"), §3.2 et §3.4 ensuite (élargissement d'audience existante), §3.5 et §3.6 en dernier (arbitrage métier requis avant de coder).
