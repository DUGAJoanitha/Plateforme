# 🎓 Guide de Présentation & Script de Démonstration (Jury)

Ce document est conçu pour vous guider pas-à-pas lors de votre soutenance. Il contient les **actions à effectuer à l'écran** et le **discours associé** pour mettre en valeur le travail technique et fonctionnel réalisé sur NEXOVA.

---

## 1. Introduction (2 minutes)

**🗣️ Ce que vous dites :**
> "Bonjour à tous membres du jury. J'ai le plaisir de vous présenter aujourd'hui **NEXOVA**, une plateforme décisionnelle intelligente conçue pour le suivi des projets, des budgets et des équipes."
> 
> "L'objectif principal de ce projet était de créer une interface extrêmement fluide, ergonomique, et capable de traiter un grand volume de données tout en intégrant des outils modernes comme l'Intelligence Artificielle."
> 
> "Techniquement, l'application a été développée avec le framework **Nuxt 3** et **Vue.js**. Pour les besoins de cette démonstration, le frontend est entièrement interfacé avec un **backend local (Nitro)** qui simule une API de production avec plusieurs milliers d'entrées générées dynamiquement."

---

## 2. Démonstration Technique (Live Tests)

Voici le scénario idéal pour impressionner le jury avec des preuves concrètes.

### Test 1 : La Sécurité (Middleware & Authentification)

**💻 Action à l'écran :**
1. Ouvrez un nouvel onglet en navigation privée.
2. Tapez directement l'URL `http://localhost:3000/dashboard` dans la barre d'adresse pour essayer de forcer l'entrée.
3. *Observez la redirection automatique vers `/login`.*
4. Entrez n'importe quel e-mail (ex: `jury@nexova.com`) et un mot de passe, puis cliquez sur "Se connecter".

**🗣️ Ce que vous dites :**
> "Commençons par la sécurité. Le système intègre un Middleware global. Si je tente d'accéder au tableau de bord sans être authentifié, le système me rejette immédiatement vers la page de connexion."
> 
> "Je vais maintenant me connecter. Le frontend interroge l'API via une requête POST sécurisée, génère un Token (JWT) et l'enregistre dans un cookie chiffré avant de m'autoriser l'accès."

### Test 2 : Performances et Volume de Données (GET)

**💻 Action à l'écran :**
1. Une fois sur le **Dashboard**, montrez les statistiques.
2. Allez sur l'onglet **Projets** ou **Finances**.
3. Scrollez rapidement dans le tableau pour montrer qu'il est bien rempli.

**🗣️ Ce que vous dites :**
> "Nous voici sur le cœur de l'application. Ce que vous voyez à l'écran n'est pas du texte codé en dur. L'interface communique avec notre API pour récupérer les informations."
> 
> "J'ai développé un script de génération de données qui a créé plus de **300 entrées réalistes par module** (projets, budgets, transactions). Malgré cette volumétrie de plusieurs milliers de lignes, vous pouvez constater que Vue.js gère le rendu avec une fluidité parfaite, sans aucun ralentissement."

### Test 3 : L'IA Assistant (Interactivité et POST)

**💻 Action à l'écran :**
1. Naviguez vers l'onglet **IA Assistant**.
2. Dans la barre de chat en bas, tapez une question (ex: *"Combien de projets sont en retard dans la région de la Kara ?"*).
3. Appuyez sur Entrée (ou le bouton envoyer).
4. *Observez le message qui s'affiche, le temps d'attente, et la réponse simulée de l'IA.*

**🗣️ Ce que vous dites :**
> "Une des grandes forces de NEXOVA est son module d'assistance par Intelligence Artificielle. Je vais lui poser une question en direct."
> 
> *(Vous tapez le message)*
> 
> "Lorsque j'envoie ce message, le frontend exécute une requête POST vers le serveur. Le serveur enregistre mon message en base de données, simule le traitement cognitif, et me renvoie une réponse. L'historique est sauvegardé dans le système."

### Test 4 : Réflexion Architecturale (Settings & useApi)

**💻 Action à l'écran :**
1. Allez dans les **Paramètres**.
2. Montrez que le nom, l'email et le rôle s'affichent correctement.

**🗣️ Ce que vous dites :**
> "Pour conclure sur l'interface, chaque paramètre que vous voyez ici (mon profil, les droits de mon équipe) provient également de l'API."
> 
> "Sur le plan architectural, j'ai anticipé le déploiement futur. J'ai créé un composant global appelé `useApi` qui agit comme un intercepteur de requêtes. Le jour où l'entreprise connectera un backend définitif (en Laravel, Node.js ou Python), il n'y aura strictement rien à réécrire sur le frontend. Il suffira de changer l'URL d'API dans les variables d'environnement pour basculer vers le serveur de production."

---

## 3. Conclusion & Questions (1 minute)

**🗣️ Ce que vous dites :**
> "Pour résumer, j'ai pu construire une maquette non seulement esthétique et respectueuse des règles de l'UI moderne, mais surtout un **prototype fonctionnel de bout-en-bout**. Les requêtes réseau, l'authentification et l'architecture scalable sont en place."
> 
> "Je vous remercie pour votre attention et je suis à votre disposition pour vos questions ou pour vous faire une démonstration d'un module en particulier."

---

## 💡 Conseils pratiques pour le jour J
- **Ne parlez pas trop vite** : Laissez au jury le temps de regarder l'écran pendant les transitions.
- **Prévoyez les "effets démo"** : Si une page met du temps à charger, justifiez-le calmement par la requête serveur. 
- **Maîtrise du code** : Soyez prêt à montrer le code de `useApi.ts` ou `middleware/auth.global.ts` si un membre du jury orienté technique vous demande comment vous avez géré la sécurité ou la connexion backend.
