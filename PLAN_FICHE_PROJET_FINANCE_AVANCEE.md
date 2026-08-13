# Plan d'implémentation — Fiche Projet, Finance avancée, Cadre logique & Workflow Activité

Ce document compare le cahier des charges détaillé fourni (gouvernance de projet, rubrique financière, matrice de rôles, KPIs, cadre logique, workflow d'activité) à l'état **réel et actuel** du code (Backend Laravel, Frontend Nuxt, mobile Flutter), puis propose un plan d'implémentation sans régression. Il complète [PLAN_IMPLEMENTATION_SANS_REGRESSION.md](PLAN_IMPLEMENTATION_SANS_REGRESSION.md).

> **Constat préalable important** : plusieurs migrations datées d'aujourd'hui (`2026_08_12_000001` à `...000010`) sont déjà présentes dans `Backend/database/migrations/` — `funder_name`/`geographic_zone` sur `projects`, `level`/`parent_goal_id` sur `goals`, `activity_id` (nullable) sur `expenses`, `expense_attachments`, `hard_cap` sur `budget_lines`, `budget_reallocation_requests`, `assumptions`/`assumption_history`, `logframe_entries`, `kpi_measure_breakdowns`. Une partie du premier plan a donc déjà commencé à être posée en base. L'analyse ci-dessous reflète l'état **après** ces migrations (vérifié par exploration directe du code, pas supposé) — plusieurs points que ce nouveau cahier des charges demande sont donc **déjà partiellement infrastructurés**, même si l'UI et la logique métier ne les exploitent pas encore complètement.

Légende : 🟢 EXISTS · 🟡 PARTIAL · 🔴 MISSING

---

## A. Fiche Projet — Gouvernance & Cadrage

| Question du cahier des charges | État | Constat |
|---|---|---|
| Objectifs principaux du projet | 🟢 | Couverts par `Goal`/`GoalGroup` (objectifs + regroupement), déjà exploitable en fiche projet. |
| Donneur d'ordre / exécutant / soutien | 🟡 | `projects.funder_name` (string libre, **un seul bailleur**) vient d'être ajouté. Pas de notion d'"exécutant" (l'organisation elle-même, déjà implicite via `org_id`) ni de "soutien" (partenaires secondaires) distincts. |
| Organisation de la gestion de projet | 🟢 | Équipe (`project_user`), rôles (`coordinator`/`se_manager`/etc.), déjà en place. |
| Fréquence d'envoi des livrables | 🟡 | `reports` vient de recevoir une colonne `due_date` (migration `2026_08_12_090000_add_due_date_to_reports_table.php`) — la donnée existe, mais aucune **récurrence** (mensuel/trimestriel) n'est modélisée : c'est une échéance ponctuelle, pas un calendrier de livrables répétitif. |
| Ressources disponibles | 🟡 | Budget (`budget_lines`) et équipe (`project_user`) existent ; pas de vue "fiche projet" consolidant les deux comme une rubrique "Ressources" unique (cf. §1.5 du premier plan). |
| Risques et contraintes | 🟡 | `Risk` (registre complet) + `Assumption`/`assumption_history` (tables tout juste créées) couvrent risques et hypothèses. Reste à vérifier si un contrôleur/UI existe déjà pour `Assumption` (à vérifier avant de coder — voir §E ci-dessous, non confirmé par les agents, ne pas supposer que le CRUD est câblé juste parce que la table existe).

**Plan** :
1. Vérifier d'abord (avant tout nouveau code) si un `AssumptionController`/policy/route et une UI existent déjà pour les tables fraîchement créées (`assumptions`, `budget_reallocation_requests`, `logframe_entries`, `kpi_measure_breakdowns`, `expense_attachments`) — ces migrations peuvent avoir été pré-générées sans le code applicatif associé. **Ne pas dupliquer si le contrôleur existe déjà.**
2. `funder_name` → si le besoin réel est multi-bailleurs avec %, migrer vers une vraie table `funders`/`project_funders` (cf. §B.6) plutôt que d'étoffer le champ string.
3. Ajouter une section "Fiche Projet" consolidée (UI) reprenant : objectifs (résumé), équipe, budget total vs consommé, risques actifs, échéance du prochain livrable — assemblage de données déjà existantes, pas de nouveau modèle nécessaire pour cette vue de synthèse.

---

## B. Rubrique Financière avancée

### B.1 Budget prévisionnel / lignes budgétaires 🟢
`budget_lines` (catégorie, alloué, dépensé, seuil d'alerte) existe et fonctionne. Rien à faire.

### B.2 Rapport Activités/Budget obligatoire 🟡
`expenses.activity_id` existe désormais (nullable, `onDelete('set null')`) — l'infrastructure du plan précédent (§6.1 étape 1) est posée. Le lien reste **optionnel** aujourd'hui (comme prévu, volontairement non bloquant). Rendre le lien obligatoire = **étape 2**, décision produit à part (cf. premier plan, phase 7) — ne pas l'activer sans validation métier.

### B.3 Plan de décaissement / échéancier prévisionnel 🔴
Aucune table ne modélise un calendrier prévisionnel de dépense (mensuel/trimestriel) par ligne budgétaire.
**Plan** : nouvelle table `budget_line_disbursement_plan` (`budget_line_id`, `period_start`, `period_end`, `planned_amount`) — additive, purement informative au départ (comparaison prévu vs réel dans les rapports), sans impact sur le comportement actuel de `budget_lines`.

### B.4 Suivi des dépenses : distinction Engagé/Décaissé 🔴 (confirmé absent)
**Constat précis** : `expenses.status` reste `pending|validated|rejected`. À la création (`pending`), **aucun montant n'est réservé** sur `budget_lines.spent` — ce n'est ni "engagé" (qui devrait réserver le solde) ni "décaissé". `spent` n'est incrémenté qu'à la validation par le Comptable (`validateExpense`). Il n'existe donc **aucun état intermédiaire "argent bloqué mais pas encore payé"** — c'est le plus gros écart entre le cahier des charges et l'existant sur le volet financier.
**Plan (sensible — impacte le calcul du solde affiché partout, à traiter avec précaution)** :
1. Renommer sémantiquement (sans casser l'API) : `pending` devient "Brouillon" côté UI uniquement (aucun changement de valeur en base).
2. Ajouter un état `engaged` dans l'enum `status` (migration additive — ajouter une valeur à l'ENUM ne casse pas les lignes existantes). Le passage `pending → engaged` réserve immédiatement le montant (nouveau champ calculé `BudgetLine.committed` = somme des `engaged`, distinct de `spent` = somme des `validated`). Le passage `engaged → validated` (Comptable) transforme "engagé" en "décaissé" (comportement actuel de `validateExpense`, inchangé).
3. **Non-régression** : le calcul actuel de `spent` (basé uniquement sur `validated`) ne change pas — on ajoute `committed` en parallèle. Tout endroit qui affiche `spent`/`allocated` continue de fonctionner à l'identique ; les nouveaux écrans ajoutent `committed` en complément (ex. "450 000 FCFA engagés, 200 000 FCFA décaissés, 1 350 000 FCFA disponible").

### B.5 TEF / TEB / Burn Rate / Coût unitaire / IPC 🟡
- **Burn rate & TEF** : 🟢 déjà calculés dans `AIService.php` (`$burnPct`, `$progressPct`), mais **seulement en interne** pour la notation de risque IA — jamais exposés comme métrique dédiée dans un rapport ou un dashboard.
- **TEB (taux d'engagement)** : 🔴 dépend de B.4 (nécessite la notion "engagé").
- **Coût unitaire par bénéficiaire** : 🔴 absent — nécessite un lien Dépense↔Activité (existe, B.2) + un nombre de bénéficiaires par activité (à vérifier : le modèle `Kpi`/`Activity` a-t-il un champ "bénéficiaires atteints" ? à confirmer avant de coder, probablement à réutiliser via `kpi_measures.value` sur un KPI de type bénéficiaires).
- **IPC (ratio avancement physique / avancement financier)** : 🔴 absent — formule triviale à ajouter (`progressPct / burnPct`) une fois les deux exposés côté API.
**Plan** :
- Nouveau endpoint `GET /projects/{project}/finance/indicators` exposant TEF, TEB (après B.4), burn rate, IPC — recalcule à partir des données déjà存在es (`BudgetLine`, `Activity`, `Kpi`), sans nouvelle table pour ces 4 métriques (juste des accessors/services).
- Coût unitaire : nécessite de définir précisément la source du "nombre de bénéficiaires" par activité — point à clarifier avec le métier avant de coder (peut être un nouveau champ `Activity.beneficiaries_count` ou dérivé d'un KPI existant).
- Alerte visuelle IPC (🟢/🟠/🔴 selon seuils 1 / 0.8 / <0.8 donnés dans le cahier des charges) : réutiliser le composant `HealthBadge` déjà prévu au premier plan (§3.4).

### B.6 Suivi des bailleurs multi-financeurs + tranches 🔴
`funder_name` = un seul texte libre par projet ; aucune table de financeurs multiples avec %/montant, aucun suivi de tranches reçues.
**Plan** :
- Nouvelle table `funders` (`name`, `country`) + table pivot `project_funders` (`project_id`, `funder_id`, `contribution_amount` ou `contribution_percent`, `currency` si multi-devises).
- Nouvelle table `funder_tranches` (`project_funder_id`, `label` ex. "Tranche 1", `expected_amount`, `received_amount`, `expected_date`, `received_date`, `status` pending/received/conditioned, `condition_note`).
- Migration de `funder_name` : garder la colonne (rétrocompatibilité), la traiter comme un raccourci d'affichage tant que `project_funders` n'est pas renseigné ; ne jamais la supprimer sans plan de migration de données validé.

### B.7 Multi-devises 🔴
Confirmé absent (aucune colonne devise nulle part, tout est implicitement en FCFA, y compris en dur dans un message `FinanceController.php:353`).
**Plan (gros chantier, à isoler)** :
- Table `currencies` (code ISO, nom, symbole).
- `projects.reference_currency` (nullable, défaut `XOF`/FCFA pour compatibilité totale avec l'existant).
- `expenses.currency`, `expenses.exchange_rate`, `expenses.amount_in_reference_currency` (calculé) — colonnes additives nullable, défaut = devise du projet, taux = 1. **Tant qu'aucune organisation n'utilise une autre devise, aucun comportement ne change.**
- Seul le Comptable peut modifier le taux de change (nouvelle policy gate `ExpensePolicy::updateExchangeRate`), conformément au cahier des charges.
- Ne pas coupler ce chantier à B.4/B.6 dans la même PR — risque de régression cumulé trop élevé.

### B.8 Journaux de trésorerie (caisse/banque) 🔴
Absent. **Plan** : nouvelle table `treasury_journals` (`name`, `type` caisse/banque, `currency`, `initial_balance`) + `expenses.journal_id` (nullable FK) — additif, n'affecte aucune dépense existante (`journal_id` reste `null` pour l'historique). Solde en temps réel = `initial_balance - somme(expenses validées de ce journal)`.

### B.9 Plan de compte / code comptable 🔴
Absent. **Plan** : `budget_lines.account_code` (nullable string) — pas de vraie table de plan comptable normalisé dans un premier temps (over-engineering si l'ONG n'a pas encore ce besoin formalisé), juste un champ libre filtrable. À revoir en table dédiée seulement si un vrai plan comptable structuré (avec hiérarchie de comptes) est requis.

---

## C. Matrice de rôles CRUD financier — écarts avec le cahier des charges

| Rôle | Demandé | Constat réel | Écart |
|---|---|---|---|
| **field_agent** | Créer/modifier uniquement ses propres dépenses, zéro vue sur le budget global | 🟡 Correctement appliqué, mais **dans le contrôleur** (`FinanceController.php:426-430`, filtre `submitted_by`), pas dans `ExpensePolicy`. Fonctionnellement conforme mais fragile : tout nouvel endpoint réutilisant la policy sans répliquer ce filtre fuiterait le grand livre complet. | Déplacer ce filtre dans `ExpensePolicy` (scope `viewAny`) pour que la règle soit portée par un seul endroit, pas dupliquée par futur contrôleur. |
| **accountant** | Valide/rejette ; seul à modifier taux de change/plan de compte | 🟢 validate/reject déjà exclusifs au Comptable. Taux de change/plan de compte : n'existent pas encore (cf. B.7/B.9) — à gater à `accountant` dès leur création. | Aucun écart actionnable avant B.7/B.9. |
| **coordinator** | Pré-approuve les grosses dépenses **avant** le Comptable, au-delà d'un seuil | 🔴 **Écart réel** : un seuil (`Organisation::getExpenseValidationThreshold()`) existe déjà mais il est **explicitement documenté comme informatif seulement** — il ne fait que notifier le coordinateur, jamais bloquer. Un commentaire dans le code indique que ce design (escalade coordinateur) a été **volontairement abandonné** au profit d'une validation unique par le Comptable. | Décision produit à trancher : réintroduire un vrai palier d'approbation coordinateur casserait un choix de conception déjà fait consciemment — à ne pas faire sans validation explicite du métier, car ce n'est pas un "oubli" mais un choix assumé. Si confirmé nécessaire : ajouter un statut `pending_coordinator_approval` avant `pending` pour les montants > seuil, gate `ExpensePolicy::coordinatorApprove()`. |
| **coordinator** | Réallocation budgétaire entre lignes | 🟡 `BudgetReallocationRequest` existe déjà (table + policy créées aujourd'hui) mais autorise **aussi `se_manager`** à créer/décider, alors que le cahier des charges le réserve au Coordinateur. | Vérifier si un contrôleur/UI existe déjà pour cette table (comme noté en §A) avant de coder quoi que ce soit. Si oui : restreindre `BudgetReallocationRequestPolicy::create/decide` à `coordinator`+`super_admin` (retirer `se_manager`) — **changement de policy, à tester contre les rôles existants pour non-régression**, et à confirmer avec le métier avant de retirer un accès à `se_manager` qui a peut-être été ajouté intentionnellement. |
| **se_manager** | Jamais de saisie financière, lecture seule, rapports analytiques | 🟢 Confirmé : aucune méthode `create`/`update` de `BudgetLinePolicy` ne renvoie `true` pour `se_manager`. Conforme, sauf le point réallocation ci-dessus si celui-ci est bien un accès en écriture (à trancher). | — |
| **partner (bailleur)** | Lecture seule, **scopée uniquement aux projets qu'il finance** | 🔴 **Écart réel et le plus important côté sécurité** : `authorizeProject()` (le garde-fou central utilisé par `ReportController`/`FinanceController`) ne vérifie que l'appartenance à l'**organisation**, pas l'appartenance au **projet** (`project_user`). Un compte `partner` peut aujourd'hui accéder aux rapports/finances de **tous les projets de l'organisation**, pas seulement ceux qu'il finance. | **Corriger en priorité** : dans `AuthorizesOrganisation::authorizeProject()`, ajouter une vérification supplémentaire pour le rôle `partner` — `if ($user->role === 'partner' && !$project->members()->where('user_id', $user->id)->exists()) abort(403)`. Changement de sécurité, donc prioritaire même si techniquement hors du périmètre "nouvelle fonctionnalité" — c'est une faille de cloisonnement de données entre bailleurs. |

---

## D. Circuit de la donnée financière (Planification → Engagement → Décaissement → Analyse)

| Étape du cahier des charges | État |
|---|---|
| Planification (lier un budget à une activité) | 🟡 Lien `expenses.activity_id` existe, mais rien ne lie une **ligne budgétaire** à une **activité en amont** (avant toute dépense) — le cahier des charges veut qu'un budget soit annoncé pour une activité dès la planification, pas seulement rattaché a posteriori à chaque dépense. |
| Engagement (fonds bloqués) | 🔴 Cf. B.4 — n'existe pas. |
| Décaissement (validation comptable) | 🟢 Existe (`validateExpense`). |
| Clôture de l'activité (déclenche la clôture des dépenses) | 🟡 Existe dans un sens (une soumission validée peut auto-compléter l'activité), mais pas dans l'autre (rien n'empêche de décaisser après clôture, ni ne "clôture les dépenses" automatiquement à la fin d'activité). |

**Plan** : ce circuit se construit naturellement en combinant B.2 (déjà là) + B.4 (à ajouter) + G (workflow d'activité, ci-dessous) — pas de nouveau chantier isolé, c'est la somme cohérente des sections B et G.

---

## E. Cadre logique / Hiérarchie des objectifs (Impact → Outcome → Output → Activité)

**Constat** : la table `goals` a été étendue aujourd'hui avec `level` (enum `global`/`specific`) et `parent_goal_id` (auto-référence) — c'est un début de hiérarchie, mais :
- Seulement **2 niveaux** nommés (`global`/`specific`), pas les 3 niveaux `IMPACT`/`OUTCOME`/`OUTPUT` du cahier des charges.
- `goal_groups` reste une table de regroupement à plat (juste un `name`), sans rôle dans la hiérarchie formelle.
- Rien n'empêche aujourd'hui de rattacher une Activité à un Goal de n'importe quel niveau — le cahier des charges veut qu'une Activité ne puisse être créée que sous un objectif de niveau "Résultat Attendu" (Output).

**Plan (réutilise l'infrastructure déjà posée plutôt que créer une table `objectifs` séparée comme suggéré dans le cahier des charges — un seul système de hiérarchie est plus sûr que deux tables concurrentes)** :
1. Étendre l'enum `goals.level` de `['global','specific']` à `['impact','outcome','output']` — migration additive sur l'ENUM (ne casse pas les lignes existantes ; prévoir une migration de données qui remappe `global → impact` et `specific → output` pour les objectifs déjà créés, avec `outcome` comme niveau intermédiaire optionnel non peuplé rétroactivement).
2. Contrainte applicative (pas forcément SQL) dans `ActivityController::store` : rejeter la création si le `Goal` cible n'a pas `level = 'output'`.
3. Frontend : le sélecteur d'objectif sur le formulaire de création d'Activité (`projects/[id].vue`) ne doit lister que les Goals de niveau `output`.
4. **Ne pas créer** de table `objectifs` séparée comme suggéré littéralement dans le cahier des charges — la table `goals` fait déjà ce travail et migrer vers un doublon créerait deux sources de vérité pour la même notion.

---

## F. Champs d'assignation d'une Activité (à la création)

**Constat** : le formulaire de création actuel (`projects/[id].vue`) ne capture que `name, description, goal_id, start_date, end_date` — le responsable, les collaborateurs, le budget lié et le KPI lié sont **absents du formulaire de création** (le responsable/les assignés ne sont modifiables qu'après coup, via des écrans séparés).

**Plan** :
- Frontend uniquement pour Responsable + Collaborateurs + Chronogramme : ajouter ces champs (déjà supportés côté API — `responsible_id` et `assignees` existent) directement dans le formulaire de création, au lieu d'exiger une étape de modification séparée après coup. Aucun changement backend nécessaire pour ce point.
- Budget lié : `activities` n'a pas de `budget_line_id`. Décision de conception : soit (a) ajouter `activities.budget_line_id` (nullable, additive) pour représenter le "budget prévu" de l'activité — distinct du lien `expenses.activity_id` qui représente les dépenses réelles — soit (b) dériver le "budget prévu" en filtrant les `budget_lines` par activité via B.3 (plan de décaissement). Recommandation : option (a), plus simple et plus lisible pour l'écran de création.
- KPI lié : `Activity::booted()` crée déjà automatiquement un KPI de type `activity` par activité — donc un lien KPI↔Activité existe **implicitement**. Le cahier des charges veut une **sélection explicite** d'un KPI existant (potentiellement partagé entre plusieurs activités). Ajouter un sélecteur optionnel sur le formulaire, sans supprimer l'auto-création actuelle (rétrocompatibilité).

---

## G. Workflow de statut de l'Activité (Planifié → En cours → Attente validation → Terminé)

**Constat central** : l'enum actuel (`pending, in_progress, blocked, completed, cancelled`) ne comporte pas d'état "en attente de validation", et `ActivityController::complete()`/`toggleCompletion()` sont de simples bascules de statut, sans exigence de KPI renseigné ni de justificatif, et sans restriction au rôle Responsable S&E (n'importe quel membre autorisé à `updateProgress` peut clôturer directement).

**Point clé d'architecture** : ce workflow existe **déjà, presque à l'identique**, mais ailleurs — dans le pipeline `FieldForm` → `FieldSubmission` : un agent remplit un formulaire (avec option `requires_photo`/`requires_gps`/`requires_signature`), le Responsable S&E valide ou rejette, et une soumission validée **complète déjà automatiquement l'Activité**. C'est fonctionnellement le même circuit que celui demandé, juste **opt-in par formulaire** plutôt qu'obligatoire pour toute activité.

**Plan (réutiliser ce mécanisme plutôt qu'en construire un second en parallèle)** :
1. Ajouter la valeur `awaiting_validation` à l'enum `activities.status` (additive).
2. Modifier `Activity::booted()`/le flux de soumission : quand une Activité a un `FieldForm` associé et qu'un Agent soumet une `FieldSubmission` non encore validée, faire passer l'Activité en `awaiting_validation` (au lieu de rester `in_progress`) — reflète l'état "en attente de validation" dans le statut visible de l'Activité, pas seulement dans celui de la soumission.
3. Restreindre `ActivityController::complete()`/`toggleCompletion()` : soit les retirer pour les activités ayant un `FieldForm` obligatoire (la clôture ne se fait alors QUE via validation de soumission), soit ajouter `$this->authorize('validateClosure', $activity)` limité à `se_manager`/`coordinator`/`super_admin` pour empêcher un agent de se clôturer lui-même sans passer par la validation — **c'est le changement de sécurité le plus important de cette section**, car aujourd'hui rien n'empêche un agent de clôturer sa propre activité sans aucune preuve.
4. Rendre `requires_photo`/`requires_gps`/`requires_signature` **obligatoires par défaut** à la création d'un `FieldForm` (au lieu d'optionnels) pour les nouveaux formulaires uniquement — ne pas changer rétroactivement les formulaires déjà créés (non-régression).
5. Notification déjà couverte par `NotificationService` existant (utilisé pour les soumissions) — pas de nouveau système à construire, juste un nouveau type de message ("Activité [code] soumise par [agent], en attente de votre validation").
6. Écran de rejet avec motif : `FieldController::rejectSubmission` existe déjà (à vérifier s'il capture un motif texte ; si non, ajouter `rejection_reason` nullable sur `field_submissions`, additif).

---

## H. Classification des KPIs (Input / Output / Outcome / Efficiency / Cross-cutting) & désagrégation

**Désagrégation par genre/âge/région** : 🟢 **déjà existante**, contrairement à l'hypothèse initiale du premier plan — la table `kpi_measure_breakdowns` (créée aujourd'hui) porte exactement ce besoin (`dimension`, `value`), conçue comme un complément optionnel non bloquant. **Rien à construire ici**, seulement vérifier/compléter l'UI de saisie et de visualisation si elle n'existe pas encore.

**Classification à 5 niveaux** : 🔴 `kpis.type` reste un enum à 3 valeurs (`project`, `financial`, `activity`), pas le découpage Input/Output/Outcome/Efficiency/Cross-cutting du cahier des charges.
**Plan** : étendre l'enum `type` (additif) ou ajouter une colonne séparée `category` (`input`/`output`/`outcome`/`efficiency`/`cross_cutting`) si `type` sert déjà à autre chose fonctionnellement (à vérifier avant de choisir — ne pas superposer deux enums qui se chevauchent sémantiquement sans clarifier lequel pilote quoi dans le code existant).

**IPC / coût unitaire** : cf. B.5, ce sont des KPIs "hybrides" calculés, pas des KPIs saisis — à exposer comme des métriques dérivées plutôt que comme des lignes `kpis` classiques.

---

## I. Notifications de transition

- Rappel avant échéance : le système existe déjà (`SendActivityReminders`, cf. premier plan §4.1) mais configuré à **J-3** par défaut, alors que ce nouveau cahier des charges demande **J-7**. C'est un simple changement de configuration (`ACTIVITY_REMINDER_DAYS_BEFORE_DEADLINE=7`), pas de code à écrire — à confirmer avec le métier lequel des deux délais (J-3 ou J-7) est le bon avant de changer la valeur par défaut en production.
- Notification "soumission en attente de validation" → couverte par `NotificationService`, cf. §G.5.

---

## J. Interface Agent — bouton contextuel unique + popup de clôture bloquant

**Constat** : le mobile (`field_form_screen.dart`) a déjà la logique de formulaire+pièce jointe, mais pas exactement sous la forme "un seul gros bouton qui change de libellé selon le statut" décrite dans le wireframe — et le statut actuel de l'app ne inclut pas `awaiting_validation` (cf. §G).
**Plan** : une fois §G implémenté côté backend (nouveau statut, restriction de rôle), adapter l'écran de détail d'activité (web `projects/[id].vue` et mobile) pour n'afficher qu'un bouton d'action contextuel basé sur le statut courant, désactivé tant que le KPI + justificatif ne sont pas renseignés (le champ KPI doit être ajouté au popup de clôture, actuellement `field_form_screen.dart` valide le schéma générique mais ne bloque pas visuellement le bouton avant saisie complète — actuellement c'est une validation au clic avec message d'erreur, pas un bouton grisé ; à faire évoluer vers un état `disabled` réactif si on veut suivre exactement le wireframe).

---

## Priorisation suggérée (vient s'insérer dans le phasage du premier plan)

| Phase | Contenu | Justification |
|---|---|---|
| **P0 — sécurité, à traiter en priorité, indépendamment du reste** | Cloisonnement `partner` par projet dans `authorizeProject()` (§C) | Faille de cloisonnement de données entre bailleurs — un `partner` voit aujourd'hui toute l'organisation, pas juste son projet. À corriger avant toute nouvelle fonctionnalité bailleur (rapports scopés, dashboard bailleur, etc.), sinon on construit des fonctionnalités sur une base non étanche. |
| **P1 — vérifier avant de coder** | Auditer les tables créées aujourd'hui (`assumptions`, `budget_reallocation_requests`, `logframe_entries`, `kpi_measure_breakdowns`, `expense_attachments`) pour savoir si un contrôleur/UI existe déjà ou si seule la migration a été posée | Évite de dupliquer du travail déjà commencé ou de découvrir après coup un conflit avec du code existant non détecté par les agents (qui n'ont vérifié que le schéma, pas exhaustivement chaque contrôleur). |
| **P2 — Cadre logique & workflow activité (cœur métier S&E)** | §E (hiérarchie 3 niveaux), §F (champs d'assignation), §G (statut awaiting_validation + restriction de clôture) | C'est le changement qui rapproche le plus l'outil d'un vrai outil de S&E structuré ; §G corrige aussi une faille de contrôle (un agent peut se clôturer lui-même sans preuve). |
| **P3 — Finance : distinction Engagé/Décaissé + indicateurs** | §B.4 (statut engaged), §B.5 (endpoint indicateurs TEF/TEB/IPC/burn rate) | Dépend de rien d'autre, apporte une vraie valeur analytique immédiate en réutilisant des calculs déjà faits (`AIService`). |
| **P4 — Bailleurs multiples & tranches** | §B.6 | Dépend de P0 (le cloisonnement doit être fiable avant d'exposer des dashboards bailleurs détaillés). |
| **P5 — Chantiers lourds à isoler** | §B.7 (multi-devises), §B.8 (journaux de trésorerie), §B.9 (plan de compte) | Ne pas mélanger avec les autres phases ; multi-devises en particulier touche presque tous les calculs financiers existants — à traiter en profondeur séparément, avec ses propres tests de non-régression sur tous les montants déjà affichés dans l'app. |

## Rappel méthodologique (identique au premier plan)

Chaque item ci-dessus suit les mêmes principes de non-régression : migrations additives (`nullable`/nouvelles valeurs d'ENUM, jamais de suppression), policies testées sur tous les rôles existants avant merge, PR isolées par item, et tout changement de comportement par défaut désactivé (feature flag ou valeur par défaut = comportement actuel) tant qu'il n'a pas été validé avec le métier — en particulier pour §B.4 (statut engagé) et §G (restriction de clôture), qui changent des comportements aujourd'hui permissifs.
