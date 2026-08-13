# Plan d'implémentation — Nouvelles fonctionnalités (sans régression)

Ce document a été produit après analyse du code existant (Backend Laravel, Frontend Nuxt/Vue, mobile Flutter). Chaque item liste : l'état réel constaté (avec fichier:ligne), le risque de régression identifié, et le plan d'implémentation pour l'ajouter **sans casser l'existant**.

## Méthodologie anti-régression (à appliquer à tous les chantiers)

1. **Migrations additives uniquement** : toute nouvelle colonne est `nullable()` ou avec `default()`, jamais de `rename`/`drop` sur une colonne déjà utilisée en prod. Les changements de comportement (ex. blocage budget) passent par une colonne de configuration désactivée par défaut, activée après validation.
2. **Rétrocompatibilité API** : les endpoints existants gardent leur contrat (mêmes champs de réponse) ; les nouveaux champs sont ajoutés en périphérie, jamais en remplacement. Si un contrat doit changer (ex. pagination), le frontend est mis à jour dans le même PR que le backend pour éviter une fenêtre de rupture.
3. **RBAC par extension, pas par restriction implicite** : toute nouvelle règle de policy est testée avec les rôles existants (`super_admin`, `coordinator`, `se_manager`, `field_agent`, `accountant`, `partner`) pour vérifier qu'aucun accès légitime actuel n'est retiré par erreur.
4. **Feature par feature, PR isolées** : chaque item ci-dessous est livrable indépendamment ; pas de gros PR touchant plusieurs chantiers à la fois, pour limiter la surface de régression et faciliter le rollback.
5. **Tests avant merge** : `Backend/tests/Feature` a déjà une couverture (Policies, Controllers) — toute modification de policy/controller doit conserver les tests existants au vert et en ajouter pour le nouveau comportement. Idem `Frontend/tests` (Vitest/Playwright) et `mobile/test`.
6. **Pas de changement de PK/ID en place** (cf. §8.3) — toute évolution structurelle lourde est isolée dans sa propre phase, jamais mêlée à une feature fonctionnelle.

Légende : 🟢 EXISTS (déjà acquis, rien à faire) · 🟡 PARTIAL (base existante à compléter) · 🔴 MISSING (à construire)

---

## 1. Gestion & Configuration des Projets

### 1.1 Date antérieure autorisée 🟡
**Constat** : `ProjectController.php:88` valide `'start_date' => 'required|date'` (aucune borne mini) côté backend — donc l'API accepte déjà une date passée. Le blocage vient uniquement du frontend : `Frontend/app/pages/projects/index.vue:79`, l'`<input type="date">` a `:min="editingId ? undefined : todayInput"`, qui interdit une date antérieure **à la création** seulement.

**Plan** :
- Frontend : retirer l'attribut `:min="todayInput"` sur le formulaire de création (`index.vue:79`). Garder une validation "date valide" (format), sans borne minimale.
- Ne rien changer côté backend (déjà permissif) — juste vérifier qu'aucun test (`Backend/tests/Feature/Api/ProjectControllerTest.php` ou équivalent) n'assume une date future.
- Risque de régression : aucun, c'est un retrait de contrainte UI pure. Vérifier seulement que le tri par défaut des projets (si trié par `start_date`) gère correctement les dates anciennes.

### 1.2 Description optionnelle 🟢
**Constat** : déjà `'description' => 'nullable|string'` (backend `ProjectController.php:86/166`) et le `<textarea>` frontend n'a pas d'attribut `required`. **Rien à implémenter.**

### 1.3 Membres de l'équipe sous forme de liste 🟡
**Constat** : à la création, `index.vue:114-130` utilise une liste de cases à cocher (pas un multi-select/tags) et envoie `member_ids` directement dans `POST /v1/projects` — sans passer par l'endpoint dédié `POST /projects/{project}/team` (`ProjectController::addTeamMember`, routes/api.php:201). Cet endpoint dédié n'est utilisé que depuis la fiche projet (`[id].vue:852`) pour ajouter des membres après coup.

**Plan** :
- Remplacer le composant "checkbox list" par un multi-select avec recherche (badges/tags) — nouveau composant `Frontend/app/components/UserMultiSelect.vue`, réutilisable aussi en §1.5 et §3.2 (responsable d'objectif).
- Ne pas changer le contrat `member_ids` dans `POST /v1/projects` (déjà consommé par le backend) — le nouveau composant remplace juste l'UI, pas l'API.
- Unifier à terme la logique de création avec l'endpoint `team` (optionnel, non prioritaire) : pas nécessaire pour la non-régression, à ne faire que si on veut une seule source de vérité pour l'affectation d'équipe.

### 1.4 Pagination des projets 🟡
**Constat** : le backend pagine déjà (`ProjectController::index`, `paginate($request->get('per_page', 15))`, retourne `meta`). Le frontend (`index.vue:333-334`) ignore `res.meta` et n'envoie jamais `page`/`per_page` → seuls les 15 premiers projets sont visibles en permanence, sans aucune UI de pagination.

**Plan** :
- Frontend uniquement (le backend n'a rien à changer) : consommer `res.meta` (total/current_page/last_page), ajouter des contrôles de pagination (numéros de page ou "charger plus") sur `projects/index.vue`, envoyer `page`/`per_page` en query params.
- Point de vigilance non-régression : tout code qui dépend actuellement de "tous les projets chargés d'un coup" (ex. filtres côté client, recherche instantanée) doit être vérifié — s'il filtre sur `projects.value` en mémoire, il faudra soit paginer côté serveur avec le filtre en query param, soit augmenter `per_page` pour les vues qui ont besoin du jeu complet (ex. sélecteurs `<select>` de projet ailleurs dans l'app). Auditer les autres usages de cet endpoint avant de changer le `per_page` par défaut.

### 1.5 Fiche de projet 🟡
**Constat** : `projects/[id].vue` existe (onglets Équipe/Objectifs/Activités) mais n'affiche ni `budget_total`, ni `start_date`/`end_date` (uniquement visibles sur les cartes de la liste). Colonnes DB confirmées sur `projects` : `name, description, budget_total, start_date, end_date, status, risk_score, project_type, custom_fields (json), reference_lat/lng_min/max`. **Aucune colonne "bailleur"/funder, aucune colonne "zone géographique" n'existe** (le mot "Bailleur" trouvé dans le code est un rôle utilisateur, pas un champ projet).

**Plan** :
- UI : ajouter un bloc "Informations administratives" dans `projects/[id].vue` affichant les champs déjà en base (budget, dates, statut, type) — pas de migration nécessaire pour ça.
- Nouveaux champs "bailleur" (funder/donor) et "zone géographique" : migration additive `nullable` sur `projects` (`funder_name` string nullable, `geographic_zone` string nullable, ou réutiliser `custom_fields` JSON existant si on veut éviter une migration — à trancher selon si ces champs doivent être filtrables/recherchables en base ; si oui, colonnes dédiées, sinon `custom_fields`).
- Validation backend : ajouter ces champs en `nullable` dans `ProjectController::store/update`, jamais `required` (pour ne pas casser la création de projets existants qui ne les renseignent pas).

---

## 2. Intégrité des Données, Archivage & Rôles

### 2.1 Suppression conditionnelle vs Archivage (soft delete) 🟡
**Constat** : `Project` utilise déjà `SoftDeletes`. Mais `ProjectController::destroy` (`ProjectController.php:194-204`) fait systématiquement `$project->delete()` (donc toujours un soft-delete, jamais un vrai delete définitif) **sans vérifier** l'existence d'activités/dépenses liées. Il n'existe **aucun endpoint de restauration**.

**Plan** :
- Backend `ProjectController::destroy` : avant le `delete()`, vérifier `$project->activities()->exists() || $project->budgetLines()->whereHas('expenses')->exists()` (adapter aux relations réelles). Si aucune activité/dépense : `forceDelete()` (suppression définitive, comportement nouveau mais listé comme "toléré" par la demande). Sinon : comportement actuel (`delete()` = archivage), inchangé.
- Nouvel endpoint `POST /projects/{project}/restore` (avec `withTrashed()->findOrFail()`), gate par `ProjectPolicy::restore()` limité à `super_admin` uniquement (nouvelle méthode de policy, n'affecte pas les policies existantes).
- Frontend : bouton "Restaurer" visible uniquement si l'utilisateur connecté a le rôle `super_admin`, sur une nouvelle vue "Projets archivés".
- Non-régression : le comportement par défaut (delete → soft-delete) ne change pour aucun projet déjà sans activités ; on ajoute juste un cas où le delete devient définitif — à valider avec le métier avant activation en prod (cette bascule automatique irréversible mérite une confirmation UI explicite : "Ce projet n'a aucune activité, la suppression sera définitive").

### 2.2 Filtres archivé/actif dans les dashboards 🔴
**Constat** : aucun filtre `archived`/`trashed` trouvé dans les endpoints de stats/dashboard ni côté frontend.

**Plan** :
- Backend : sur les endpoints de dashboard/stats (ex. `ProjectController::index`, endpoints `reports/*-overview`), ajouter un paramètre optionnel `?include_archived=true|false|only` (défaut : `false`, comportement actuel inchangé — donc aucune régression pour les appels existants qui n'envoient pas ce paramètre).
- Frontend : ajouter un toggle/filtre sur les pages dashboard concernées, off par défaut.

### 2.3 Blocage de la mise à jour pour le Coordinateur 🔴
**Constat** : `ProjectPolicy::update` (`ProjectPolicy.php:20-23`) autorise `coordinator`/`se_manager`/`super_admin` de façon identique, sans distinction de champ. `ProjectController::update` applique les mêmes règles de validation à tous les rôles — aucune restriction par champ n'existe aujourd'hui.

**Plan** :
- Ne pas retirer le `update()` global du Coordinateur (casserait l'usage actuel) — ajouter une restriction **au niveau champ**, dans `ProjectController::update` : si `$user->role === 'coordinator'`, retirer/ignorer silencieusement (ou rejeter explicitement avec message clair) les clés `budget_total`, `start_date`, `end_date` du payload validé avant le `$project->update(...)`.
- Frontend : désactiver (readonly/grisé) ces champs dans le formulaire d'édition quand `currentUser.role === 'coordinator'`, avec un message explicatif ("Seul le Responsable S&E peut modifier le budget/les dates").
- Tests : ajouter des cas dans les tests de policy/controller existants couvrant explicitly qu'un `coordinator` peut toujours modifier `name`/`description`/`status` mais pas `budget_total`/dates, et que `se_manager`/`super_admin` gardent l'accès complet (non-régression pour ces rôles).

---

## 3. Ergonomie UI/UX & Fonctionnalités Interactives

### 3.1 Modal IA plus grand 🟡
**Constat** : `Frontend/app/components/AIAssistantButton.vue:162-171` — c'est un tiroir latéral déjà en pleine hauteur, mais plafonné en largeur : `.ai-drawer { max-width: 620px; }`.
**Plan** : augmenter `max-width` (ex. `900px` ou `min(90vw, 900px)`), ou ajouter un bouton "plein écran" togglable. Changement CSS pur, aucun risque de régression fonctionnelle ; vérifier juste le responsive mobile (le composant est peut-être aussi utilisé en vue mobile web).

### 3.2 Recherche de nom pour le Responsable d'objectif 🔴
**Constat** : `projects/[id].vue:199-204` — simple `<select>` listant tous les `orgUsers`.
**Plan** : réutiliser le composant `UserMultiSelect`/`UserSearchSelect` prévu en §1.3 (en variante mono-sélection avec recherche), le brancher sur `goalForm.owner_id`. Aucun changement backend requis (le champ `owner_id` existe déjà et n'est pas modifié).

### 3.3 Code couleur dans le Gantt 🟢 (quasi acquis)
**Constat** : `Frontend/app/components/GanttChart.vue:75-97` colore déjà les barres par statut + une couleur "en retard" distincte, avec légende. Seul défaut mineur : `blocked` et `completed` partagent la même couleur (`#4a8fa8`).
**Plan** : donner une couleur propre à `blocked` (ex. gris-bleu distinct) dans la map `statusColors`. Modification d'une seule ligne, sans risque.

### 3.4 Indicateurs visuels de santé (Vert/Orange/Rouge) 🟡
**Constat** : `risk_score` existe et est utilisé de façon incohérente : badge 2 couleurs seulement sur `reports.vue:81`, jauge 4 couleurs sur `risks.vue` (vue détail), mais **absent des cartes projet** (`projects/index.vue:294-308`, qui badge seulement par `status`) — la surface la plus visible n'a pas l'indicateur demandé.
**Plan** :
- Créer un composant partagé `Frontend/app/components/HealthBadge.vue` prenant `risk_score` (+ éventuellement écart budget/délai) en entrée, avec 3 seuils configurables (vert < 33, orange 33-66, rouge > 66, à ajuster avec le métier).
- L'intégrer sur les cartes de `projects/index.vue` (en complément du badge de statut existant, pas en remplacement — non-régression visuelle), et remplacer le badge 2 couleurs de `reports.vue:81` par ce composant unifié.
- Aucun changement backend (le `risk_score` est déjà calculé et exposé).

### 3.5 Information sur la carte (SIG) 🔴 (pour les projets)
**Constat** : `leaflet` n'est utilisé que dans `FieldMap.vue` (points GPS de collecte terrain, popup minimal agent/activité/date) — il n'existe **aucune carte "projets"** avec KPI/budget/avancement.
**Plan** :
- Nouveau composant `Frontend/app/components/ProjectsMap.vue` réutilisant Leaflet (déjà en dépendance, pas de nouvelle lib), positionné via les champs `reference_lat_min/max`/`reference_lng_min/max` déjà existants sur `projects` (ou un futur centroïde si on ajoute une vraie géolocalisation ponctuelle du projet — à clarifier avec le métier, ces champs actuels sont des bornes de plausibilité GPS, pas des coordonnées de projet).
- Popup au clic : nom, `risk_score` (via le `HealthBadge` de §3.4), `budget_total`, % d'avancement (déjà calculé côté `Goal`).
- Nouvelle page ou onglet, n'affecte pas `FieldMap.vue` existant.

### 3.6 Quill.js pour texte enrichi 🔴
**Constat** : `quill` absent de `package.json`. Textareas brutes identifiées : description projet (`projects/index.vue:53`), objectif (`[id].vue:190`), activité (`[id].vue:407`), notes de clôture (`[id].vue:582`), risque/mitigation (`risks.vue:99,119`), dépense (`finance.vue:354`), etc.
**Plan** :
- Ajouter `quill`/`vue-quill` (ou wrapper léger) comme dépendance frontend uniquement.
- Créer un composant `Frontend/app/components/RichTextEditor.vue` encapsulant Quill, en `v-model` compatible avec l'usage actuel des textarea (même binding string).
- **Migration progressive et non-bloquante** : le champ stocké reste une chaîne (`description` reste `string`/`text` en base, contenant du HTML au lieu de texte brut) — donc aucune migration backend nécessaire. Remplacer les textareas une par une (commencer par Projet/Objectif/Activité, les plus visibles), en vérifiant que l'affichage en lecture (ex. sur la fiche projet, dans les PDF de rapport `resources/views/reports/project.blade.php`) échappe/rend correctement le HTML (sinon injecter du HTML brut non voulu où le texte était affiché tel quel — point de vigilance XSS/affichage à traiter avec `v-html` + sanitisation, ou un rendu Quill en lecture seule).
- Risque de régression principal : le contenu existant (texte brut sans balises) doit continuer à s'afficher correctement dans le nouvel éditeur (Quill affiche du texte brut comme du texte, donc compatible).

---

## 4. Notifications, Rappels & Temps Réel

### 4.1 Rappels automatiques 3 jours avant échéance 🟢
**Constat** : déjà implémenté — `Backend/app/Console/Commands/SendActivityReminders.php`, planifié quotidiennement (`routes/console.php:15`, `dailyAt('07:05')`), seuil configurable via `ACTIVITY_REMINDER_DAYS_BEFORE_DEADLINE` (défaut 3, `config/activities.php:14`), déduplication par jour. **Rien à implémenter pour les activités.**
**Reste à faire (portée réduite)** : la demande mentionne aussi les rapports — vérifier si un rappel équivalent existe pour les échéances de `Report` ; si non, dupliquer le pattern de `SendActivityReminders` (même `NotificationService`) pour les rapports à échéance, en nouvelle commande séparée (`SendReportReminders`) pour ne pas complexifier la commande existante qui fonctionne.

### 4.2 Bouton "Voir plus" dans l'inbox 🟡
**Constat** : le backend pagine déjà (`NotificationController.php:29`, `per_page` par défaut 20). Le frontend (`inbox.vue:107`) et le mobile (`notifications_screen.dart:77`) appellent avec `per_page: 50` fixe, sans jamais redemander de page suivante.
**Plan** : ajouter un bouton "Voir plus" (web) et un scroll infini ou bouton équivalent (mobile) qui incrémente `page` et concatène les résultats. Le backend n'a rien à changer (déjà prêt). Non-régression : garder le comportement actuel comme "page 1" par défaut, le bouton n'apparaît que si `current_page < last_page`.

### 4.3 Laravel Reverb (temps réel élargi) 🟡
**Constat** : Reverb est configuré et déjà utilisé en production applicative pour toute notification (`NotificationCreated` event, `ShouldBroadcastNow`, canal `user.{id}`) — donc "nouvelle notification" est déjà temps réel. Ce qui manque : un broadcast dédié pour "progression d'une tâche" ou "changement de statut" en dehors du flux notification (ex. mise à jour live d'une barre de progression sans qu'une notification soit générée).
**Plan** :
- Nouveaux events `ActivityProgressUpdated`/`ActivityStatusChanged` implémentant `ShouldBroadcast` sur le canal `organisation.{orgId}` ou `project.{projectId}` (nouveau canal privé à ajouter dans `routes/channels.php`, additif — ne touche pas les canaux `user.{id}`/`organisation.{orgId}` existants).
- Dispatch de ces events aux endroits où le statut/l'avancement d'une Activity change déjà (`ActivityController::update/complete/block`), en plus (pas en remplacement) du comportement actuel.
- Frontend/mobile : écouter ces nouveaux canaux pour rafraîchir l'UI en direct (Gantt, listes d'activités) — fonctionnalité additive, l'UI actuelle (rafraîchissement manuel/polling) continue de fonctionner si l'écoute échoue.

---

## 5. Cadrage Logique, KPIs & Hiérarchie des Objectifs

### 5.1 Décomposition de la chaîne de résultats 🔴
**Constat** : hiérarchie actuelle = `Project → GoalGroup (label libre) → Goal → Activity` (Activity toujours rattachée à un Goal, contrainte déjà en place). Aucune distinction Objectif Global / Spécifique (principal/secondaire), aucun niveau "Résultat Attendu" distinct.
**Plan (additif, sans casser la hiérarchie actuelle)** :
- Ajouter une colonne `level` (enum : `global`, `specific`) et `parent_goal_id` (nullable, auto-référence) sur `goals` — migration additive, défaut `level = 'specific'` pour tous les objectifs existants (comportement actuel préservé, rien ne devient "global" sans action explicite).
- Ajouter éventuellement un niveau "Résultat Attendu" comme sous-type de `Goal` plutôt que nouvelle table (réutilise tout le code d'agrégation de progression déjà écrit sur `Goal`), via un champ `type` (`objectif`|`resultat_attendu`) — à trancher avec le métier selon si ce niveau a des besoins spécifiques (indicateurs propres, etc.) qui justifieraient une vraie table séparée.
- Frontend : `projects/[id].vue` doit gérer l'affichage hiérarchique (indentation/regroupement par `level`/`parent_goal_id`), en gardant l'affichage plat actuel comme fallback si ces champs sont vides (rétrocompatible avec les projets déjà créés).

### 5.2 Cadre Logique / Cadre de Résultats 🟡
**Constat** : concept totalement absent (aucun modèle, aucune page).
**Plan** :
- Nouvelle table `logframe_entries` (ou vue calculée) reliant : niveau de la chaîne de résultats (réutilise §5.1), indicateur (`kpi_id`, FK vers `kpis` existant — pas de duplication), `means_of_verification` (text), `assumptions` (text, ou FK vers la future table Hypothèses §5.4).
- Nouveau controller/page dédiés en lecture-agrégée principalement (le cadre logique est surtout une vue de synthèse des données déjà saisies : Goal, KPI, Risk/Assumption) — minimiser la saisie dupliquée, privilégier un écran qui **compose** les données existantes plutôt qu'un nouveau formulaire isolé, pour éviter deux sources de vérité divergentes.
- Aucun impact sur les tables/endpoints existants (nouvelle table, nouveaux endpoints uniquement).

### 5.3 Désagrégation des KPIs 🟡
**Constat** : `kpi_measures` a `value` unique (pas de ventilation par genre/âge/région).
**Plan** :
- Nouvelle table `kpi_measure_breakdowns` (`kpi_measure_id` FK, `dimension` enum ou string libre configurable par organisation — ex. `gender`, `age_group`, `region`, `category` valeur libre, `value` numérique). Ne touche pas `kpi_measures.value` (qui reste le total, calculé ou saisi indépendamment) — la ventilation est un complément optionnel, jamais requis, donc les mesures existantes restent valides sans ventilation.
- Backend : `KpiMeasure::breakdowns()` relation `hasMany`, endpoint `POST /kpis/{kpi}/measures/{measure}/breakdowns` additif.
- Frontend : sur `kpis.vue`, ajouter un formulaire optionnel de ventilation lors de la saisie d'une mesure, et un graphique empilé (barres par dimension) dans les vues KPI existantes, affiché seulement si des breakdowns existent (sinon comportement actuel inchangé).

### 5.4 Gestion des Risques & Hypothèses 🟡
**Constat** : un vrai registre de risques existe déjà (`Risk`, `RiskHistory`, `RiskSuggestion`, matrice probabilité×impact dans `risks.vue`/`RiskMatrix.vue`) avec un champ `mitigation` en texte libre. **Aucun concept distinct "Hypothèse"** (assumption) n'existe — `risk_score` sur `Project` est un score global IA, sans lien avec les risques individuels ni avec des hypothèses.
**Plan** :
- Nouveau modèle `Assumption` (table `assumptions` : `project_id`, `goal_id` nullable, `description`, `status` (`valid`|`at_risk`|`invalidated`), `contingency_plan` (text), `owner_id`, timestamps) — table entièrement nouvelle, aucun impact sur `Risk`.
- Historique d'évolution ("hypothèses évolutives") : réutiliser le même pattern que `RiskHistory` (table `assumption_history`) pour tracer les changements de statut.
- Frontend : nouvel onglet "Hypothèses" à côté de l'onglet Risques existant (`risks.vue`), sans modifier l'UI Risques actuelle.
- Le champ `contingency_plan` structuré remplace l'usage informel actuel du texte libre dans `Risk.mitigation` **uniquement pour les nouvelles hypothèses** — ne pas migrer/modifier les `Risk.mitigation` existants (rétrocompatibilité des données déjà saisies).

---

## 6. Budget, Dépenses & Redevabilité

### 6.1 Dépenses adossées aux activités 🔴 — **chantier sensible, migration en 2 temps obligatoire**
**Constat** : `Expense` n'a qu'un `budget_line_id` (obligatoire), aucun `activity_id`. Toute dépense existante est donc "volante" par rapport à ce nouveau critère.
**Plan (impératif : ne jamais rendre `activity_id` obligatoire d'un coup, sous peine de casser la création de dépenses et les dépenses historiques)** :
- Étape 1 (non-bloquante) : migration additive `activity_id` **nullable** sur `expenses` (FK vers `activities`, `onDelete('set null')` pour ne jamais bloquer une suppression d'activité à cause d'une dépense historique). `FinanceController::submitExpense` accepte `activity_id` en optionnel, frontend/mobile ajoutent un sélecteur d'activité (filtré par les activités du projet/de la ligne budgétaire choisie) — mais **restent soumissibles sans**, exactement comme aujourd'hui.
- Étape 2 (activation de la contrainte, seulement après une période de transition et un nettoyage/rattachement des dépenses historiques, décision produit à part) : rendre `activity_id` obligatoire dans la validation (pas en base, pour ne pas casser les lignes déjà nulles) et informer les utilisateurs. Cette étape 2 n'est **pas** à faire dans le même lot que l'étape 1.
- `mobile/lib/screens/expense_submission_screen.dart` : ajouter le picker d'activité (optionnel dans un premier temps), même logique de non-régression.

### 6.2 Contrôle et justification des dépenses (pièces jointes multiples) 🟡
**Constat** : `Expense.proof_url` est un champ unique nullable, `has_proof` est un accessor "informatif seulement" (jamais bloquant), un seul fichier possible.
**Plan** :
- Nouvelle table `expense_attachments` (`expense_id`, `file_path`, `type` (`facture`|`recu`|`ordre_mission`|`autre`), `uploaded_by`, timestamps) — table additive, ne touche pas `proof_url` qui reste tel quel (rétrocompatible avec l'historique, potentiellement migré en une ligne `expense_attachments` par script one-off, pas obligatoire).
- Backend : endpoint `POST /finance/expenses/{expense}/attachments` (multi-fichiers), en plus de l'upload actuel (qui continue de fonctionner).
- Frontend/mobile : UI multi-upload sur `finance.vue`/`expense_submission_screen.dart`, en complément (pas en remplacement) du champ actuel.
- Sur le blocage (rendre au moins une pièce obligatoire) : suivre la même logique en 2 temps qu'en §6.1 — d'abord permissif, activation de l'obligation après période de transition.

### 6.3 Gestion du dépassement de budget 🟡
**Constat** : la détection existe déjà (`FinanceController::submitExpense`, `BudgetLine::isOverBudget()`) mais elle est **uniquement notificative**, jamais bloquante ; aucun mécanisme de demande de réallocation budgétaire n'existe.
**Plan** :
- Alerte (déjà là) : rien à changer, comportement conservé.
- Blocage optionnel : ajouter un paramètre de configuration par organisation/projet, ex. colonne `budget_lines.enforce_hard_cap` (boolean, défaut `false`) — quand `true`, `FinanceController::submitExpense` rejette (422) une dépense qui dépasse l'enveloppe au lieu de juste notifier. Défaut `false` = **aucun changement de comportement pour l'existant**, chaque organisation/projet active le blocage à la demande.
- Circuit de réallocation : nouveau modèle `BudgetReallocationRequest` (`from_budget_line_id`, `to_budget_line_id`, `amount`, `requested_by`, `status` pending/approved/rejected, `approved_by`), nouveaux endpoints, nouvelle policy — entièrement additif, ne modifie aucun comportement existant de `BudgetLine`/`Expense`.

### 6.4 Rapport financier orienté bailleur ("demande de comptes") 🟡
**Constat** : `ReportGenerationService`/`type=financial` produit déjà un tableau par ligne budgétaire, mais générique (pas de détail par dépense, pas de champ bailleur dédié — cf. §1.5, la notion de "bailleur" comme attribut de projet n'existe pas encore).
**Plan** :
- Dépend de §1.5 (ajout du champ `funder_name`/bailleur sur `Project`).
- Étendre `ReportGenerationService::generate()` avec un nouveau type de rapport (`type = 'funder'` ou un paramètre `template=funder`) qui ajoute le détail des dépenses (via `expense_attachments` de §6.2 en pièces jointes) et le nom du bailleur en en-tête — **nouveau type de rapport, n'affecte pas** les types `summary/financial/activities/full` existants.
- Respecter la policy déjà en place qui limite `partner`/bailleur à des vues agrégées (`BudgetLinePolicy::viewSummary`) — le nouveau rapport doit rester dans cette même logique de confidentialité, pas d'exposition de données que le rôle `partner` n'a pas le droit de voir aujourd'hui.

---

## 7. Niveaux Programme & Consolidation

### 7.1 Tendances générales / dashboard Programme 🟡
**Constat** : `ProgrammeController::aggregatedKpis()` agrège déjà les KPI à travers les projets d'un programme (`programme_realisation_rate`), mais rien n'agrège le taux d'exécution **physique et financier** (avancement des activités + consommation budgétaire cumulée).
**Plan** :
- Backend : nouvelle méthode `ProgrammeController::executionOverview()` (nouvel endpoint `GET /programmes/{programme}/execution-overview`, additif) qui calcule, à partir des projets enfants : `% activités complétées / total`, `% budget consommé / alloué`, agrégés au niveau programme. Réutilise les calculs déjà existants au niveau `Project`/`Activity`/`BudgetLine` (pas de nouvelle logique métier de calcul, juste une agrégation supplémentaire).
- Frontend : nouvelle section sur `programmes.vue` consommant ce nouvel endpoint, en plus de l'agrégation KPI déjà affichée.

### 7.2 Centralisation des données 🟢
Déjà satisfait par l'architecture : backend Laravel unique comme source de vérité, web et mobile ne parlent qu'à cette même API — pas de silo Excel par construction. **Aucune action requise.**

---

## 8. Aspects Tech & Mobile

### 8.1 Upload de document sur mobile 🟡
**Constat** : `field_form_screen.dart` et `expense_submission_screen.dart` n'utilisent que `image_picker` (photos uniquement) ; `file_picker` n'est pas une dépendance du projet Flutter.
**Plan** :
- Ajouter la dépendance `file_picker` dans `mobile/pubspec.yaml`.
- Étendre les écrans concernés avec un bouton "Joindre un document" (PDF) en plus (pas en remplacement) du bouton photo existant — le flux photo actuel reste identique.
- Backend : les endpoints d'upload actuels (`submit`, `submitExpense`) acceptent déjà des fichiers (`store(...)`) — vérifier/étendre la validation MIME (`mimes:jpg,png,pdf`) si elle est aujourd'hui restreinte aux images, sans réduire les formats déjà acceptés.

### 8.2 Vue DevTools sur mobile via Chrome remote debugging
Ce point est une pratique de développement/débogage (outillage), pas une fonctionnalité produit — aucune implémentation applicative requise. À documenter dans le `README.md` du Frontend comme procédure de debug si besoin (utiliser `chrome://inspect` avec le navigateur mobile en USB debugging, Vue DevTools détecte l'app Vue automatiquement en mode dev). Aucun risque de régression, aucune ligne de code produit à écrire.

### 8.3 UUIDs 🔴 — **chantier à isoler, fort risque de régression, à planifier séparément**
**Constat** : toutes les tables du domaine (`projects`, `goals`, `activities`, etc.) utilisent des `id` bigint auto-incrémentés. Aucune table métier n'utilise déjà des UUID. Basculer les clés primaires est une modification structurelle qui touche : chaque migration/FK backend, chaque route/URL frontend qui utilise l'ID numérique (`projects/[id].vue` etc.), chaque appel API mobile, et potentiellement les intégrations externes (webhooks, exports).
**Plan recommandé (ne PAS faire un big-bang)** :
- Ne pas remplacer les `id` bigint existants (risque de régression maximal, cassure de toutes les FK et URLs en place, aucune valeur immédiate proportionnée au risque).
- Approche non-régressive : ajouter une colonne `uuid` (nullable puis unique, générée automatiquement à la création via un trait `HasUuid`) **en complément** de l'`id` bigint sur les tables qui en ont réellement besoin pour la synchronisation offline mobile (le vrai besoin exprimé) — typiquement `field_submissions` (déjà créées offline puis synchronisées) en priorité, pas nécessairement tout le domaine.
- Les URLs/FK internes continuent d'utiliser `id` bigint (aucune régression) ; le `uuid` sert uniquement de clé d'idempotence pour la synchronisation offline-first (éviter les doublons quand une soumission mobile est créée hors-ligne puis re-synchronisée).
- Si un jour une bascule complète des PK est requise pour la sécurité des URLs (éviter l'énumération d'ID), traiter ça comme un chantier dédié à part entière (feature flag par table, double-écriture temporaire, migration de toutes les FK une table à la fois), jamais mélangé à une livraison fonctionnelle.

---

## Priorisation suggérée (phasage)

| Phase | Contenu | Justification |
|---|---|---|
| **Phase 1 — gains rapides, zéro risque** | 1.1 (retrait borne date), 1.4 (pagination frontend), 3.3 (couleur Gantt), 3.1 (modal IA), 4.2 (voir plus notifications) | Corrections/UI pures, aucune migration, aucun changement de contrat API |
| **Phase 2 — compléments additifs** | 1.3/3.2 (recherche utilisateur), 1.5 (fiche projet + champs bailleur/zone), 3.4 (indicateur santé), 3.6 (Quill.js), 2.2 (filtre archivé) | Migrations additives simples, composants nouveaux, pas de rupture |
| **Phase 3 — RBAC & intégrité** | 2.1 (archivage conditionnel + restauration), 2.3 (restriction Coordinateur) | Touche à la sécurité/permissions — nécessite tests de non-régression RBAC complets avant merge |
| **Phase 4 — finance (étape 1 seulement)** | 6.1 étape 1 (activity_id nullable), 6.2 (pièces jointes multiples), 6.3 (alerte + réallocation, blocage désactivé par défaut) | Sensible car touche à l'argent/traçabilité — livrer en mode permissif d'abord |
| **Phase 5 — cadre logique & risques** | 5.1, 5.2, 5.3, 5.4, 7.1 | Fonctionnalités métier nouvelles, indépendantes du reste, peuvent être développées en parallèle des autres phases |
| **Phase 6 — temps réel & mobile** | 4.3 (Reverb élargi), 8.1 (upload doc mobile) | Additif, sans dépendance aux autres phases |
| **Phase 7 — décisions produit à part** | 6.1 étape 2 (activity_id obligatoire), 6.2 blocage pièce obligatoire, 6.3 activation du hard-cap, 8.3 (UUIDs) | Changements de comportement/structurels qui nécessitent une validation métier et une communication utilisateurs avant activation — à ne PAS inclure dans les livraisons "sans régression" ci-dessus |

## Stratégie de tests non-régression

- Avant toute phase : lancer la suite existante (`Backend/tests`, `Frontend` Vitest/Playwright, `mobile/test`) pour établir une baseline verte.
- Pour chaque item touchant une Policy (`ProjectPolicy`, `ExpensePolicy`, nouvelles policies §2.1/6.3) : ajouter des tests couvrant tous les rôles existants, pas seulement le nouveau cas — objectif : prouver qu'aucun rôle ne perd un accès qu'il avait avant le changement.
- Pour chaque migration additive : vérifier qu'un seeder/fixture représentant des données "anciennes" (sans les nouveaux champs renseignés) continue de passer tous les tests et de s'afficher correctement côté frontend/mobile (valeurs `null` gérées gracieusement dans l'UI).
- Pour les changements de contrat API (pagination §1.4, §4.2) : mettre à jour backend ET frontend/mobile dans la même PR pour éviter une fenêtre où un client est incompatible avec l'API.


