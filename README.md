# ACI – Assistant Comptable Intelligent

Application web qui calcule le coût de revient réel de chaque article importé par conteneur, puis propose des prix de vente rentables. Référence fonctionnelle : *Cahier des charges ACI v1.1*.

## État d'avancement

| Phase | Contenu | État |
|---|---|---|
| 1 | Installation, base de données, modèles, données de départ, tests | ✅ |
| 6 | Moteur de calcul (cas de la section 8 retrouvé au franc près) | ✅ |
| 2 | Authentification, rôles, gestion des utilisateurs, tableau de bord | ✅ |
| 3 | Conteneurs : liste, fiche, statuts, archivage, fournisseurs | ✅ |
| 4 | Articles et cartons (deux modes), quantités reçues et endommagées, import Excel | ✅ |
| 5 | Dépenses et devises, méthodes de répartition, justificatifs | ✅ |
| 7 | Contrôle du conteneur, calcul, répartition détaillée, validation, réouverture, versions | ✅ |
| 8 | Prix de vente par niveau, marges (niveau, catégorie, article), arrondi, grille enregistrée, scénarios de rentabilité | ✅ |
| 9 | Assistant intelligent : discussion depuis chaque écran, 17 outils, propositions à confirmer, pièces jointes | ✅ |
| 10 | Huit rapports en impression directe, PDF et Excel, avec version du calcul, date et validateur | ✅ |
| 11 | Historique et comparaison (module 8), recette automatique des 14 critères (section 12.3), tests sur MySQL 8, cahier de recette manuelle ([docs/recette.md](docs/recette.md)) | ✅ automatique · ⏳ recette manuelle |
| 12 | Mise en production : script d'installation Ubuntu 24.04 (nginx, PHP 8.3, MySQL 8, HTTPS Let's Encrypt, pare-feu), mises à jour, sauvegardes et restauration, `aci:verifier` ([docs/production.md](docs/production.md)) | ✅ prêt · ⏳ serveur à choisir |

## Essai rapide (Docker)

Pour essayer l'application sur un ordinateur avec Docker Desktop, sans rien installer d'autre : `docker compose up -d --build`, puis http://localhost:8000. Pas à pas : [docs/essai-local.md](docs/essai-local.md).

## Installation

```bash
composer install
npm install && npm run build
cp .env.example .env
php artisan key:generate
touch database/database.sqlite   # ou configurer MySQL 8 dans .env
php artisan migrate --seed
php artisan db:seed --class=DemoSeeder   # conteneur fictif de la section 8 + 4 comptes de démo
./vendor/bin/pest
```

Sans données de démo, le premier accès à l'application ouvre l'écran **Première installation**, qui crée le compte administrateur. Il n'y a pas d'inscription libre : les comptes suivants sont créés par l'administrateur (menu **Utilisateurs**).

Comptes de démo (mot de passe `password`) : `admin@aci.test`, `accountant@aci.test`, `sales@aci.test`, `viewer@aci.test`.

Lancer en local : `php artisan serve`, puis ouvrir http://127.0.0.1:8000.

Tests sur MySQL 8 (base `aci_test` vidée à chaque lancement) : `./vendor/bin/pest -c phpunit.mysql.xml`. Voir [docs/recette.md](docs/recette.md) pour la préparer et pour la recette manuelle.

### Assistant (facultatif)

L'assistant appelle l'API Claude d'Anthropic. Renseigner la clé dans `.env` (jamais dans le code) :

```bash
ANTHROPIC_API_KEY=...          # clé créée sur console.anthropic.com
ANTHROPIC_MODEL=claude-opus-5-5
ANTHROPIC_EFFORT=medium        # low | medium | high : profondeur de réflexion (coût et délai)
```

Sans clé, le panneau indique que l'assistant n'est pas configuré ; toutes les fonctions restent disponibles par les écrans.

## Organisation du code

| Dossier | Rôle |
|---|---|
| `app/Domain/Costing` | **Moteur de calcul** : PHP pur, sans base de données ni IA. `CostingEngine` répartit les dépenses (8 méthodes, plus fort reste) et calcule les coûts de revient. |
| `app/Domain/Pricing` | Prix théoriques, prix arrondis, marge sur coût, taux de marque. |
| `app/Services/Costing` | Lien base ↔ moteur : construction des entrées, versions de calcul, validation, réouverture. |
| `app/Models` | Modèles Eloquent ; les données financières sont tracées dans le journal d'audit. |
| `app/Services/Users` | Comptes : administrateur initial, création, rôle, désactivation, au moins un administrateur actif. |
| `resources/views/livewire/pages` | Écrans Livewire (Volt) : tableau de bord, utilisateurs, connexion. |
| `app/Services/Containers` | Conteneurs : création, modification, statuts, archivage ; règles de validation de la fiche. |
| `app/Assistant` | **Assistant** : boucle d'appels au modèle (`Assistant`), client Claude (`ClaudeModel`), outils par spécialité (`Tools/`, `ToolRegistry`). Les outils appellent les mêmes services que les écrans. |
| `app/Services/Items` | Articles d'un conteneur, cartons, import Excel avec aperçu, modèle à télécharger. |
| `app/Reports` | **Rapports** : contenu des 8 documents (`ReportBuilder`), rendu Excel (`ExcelRenderer`) ; la vue `reports/document` sert à l'impression et au PDF (dompdf). |
| `deploy/` | **Production** : `install.sh` (serveur neuf), `deploy.sh` (mise à jour), `backup.sh` / `restore.sh`, modèles nginx et PHP. |
| `app/Services/History` | **Historique et comparaison** : chiffres par pièce d'un calcul, comparaison de deux conteneurs par référence article, historique d'un article. Utilisé par l'écran Historique et par l'assistant. |
| `app/Services/Expenses` | Dépenses : conversion XOF, contrôle des paramètres de répartition, justificatifs. |
| `app/Policies` | Droits vérifiés côté serveur à chaque action (section 3). |
| `app/Enums` | Statuts, méthodes de répartition, rôles et permissions (section 3). |
| `database/seeders` | Rôles, catégories de dépenses, niveaux de clientèle, paramètres, démo. |
| `tests/Unit` | Cas de référence de la section 8 et règles de gestion du moteur. |
| `tests/Feature` | Mêmes règles vérifiées à travers la base de données. |

## Choix pris là où le cahier des charges ne tranche pas

- **Montants XOF des dépenses** : montant d'origine × taux, arrondi au franc à l'enregistrement. Le moteur refuse un montant qui n'est pas un nombre entier de francs.
- **Prix d'achat en XOF** : quantité commandée × prix unitaire × taux du conteneur, au centime.
- **Poids et volume** : le total saisi est prioritaire ; sinon valeur unitaire × quantité reçue (quantité commandée avant réception).
- **Égalité de restes** (plus fort reste) : la part exacte la plus grande passe d'abord, puis l'ordre de saisie.
- **Prix théorique** : coût unitaire à 4 décimales × (1 + marge), arrondi au centime ; c'est ce qui redonne les prix de la section 8.3.
- **Méthode combinée** : part exacte = Σ pondération × (base de l'article ÷ total de la base), puis plus fort reste sur le total.
- **Accès** : un compte désactivé ne peut plus se connecter et il est déconnecté à sa requête suivante. Un utilisateur ne peut ni supprimer son compte, ni changer son propre rôle, ni se désactiver.
- **Statuts** : les cinq premiers statuts se choisissent à la main. « Calcul validé » vient uniquement de la validation d'un calcul, « Archivé » de l'archivage (administrateur). Passer à « Arrivé » ou au-delà renseigne la date d'arrivée si elle est vide ; « Réceptionné » renseigne la date de réception.
- **Archivage** : le conteneur passe en lecture seule et disparaît de la liste par défaut ; le désarchivage rétablit le statut précédent.
- **Taux de change** : en XOF le taux vaut toujours 1 ; sinon il est obligatoire et se saisit avec une virgule (655,957).
- **Conteneur réceptionné** : on ne peut plus ajouter ni supprimer d'article, ni changer prix ou quantité commandée ; seules les quantités reçues, endommagées et les cartons se modifient.
- **Catalogue partagé** : un article (référence) est commun à tous les conteneurs. Modifier sa désignation, sa catégorie ou son code SH depuis un conteneur met à jour le catalogue ; l'aperçu d'import le signale.
- **Quantité reçue vide** : elle est considérée égale à la quantité commandée tant que la réception n'est pas saisie.
- **Import Excel** : seules les lignes valides sont importées, toutes ensemble ou aucune ; les en-têtes sont reconnus sans accents ni majuscules ; « 20;18;25 » dans « Pièces par carton » crée des cartons variables.
- **Dépenses en devise** : le taux **et sa date** sont obligatoires (règle 8). Pour la devise du conteneur, le taux du conteneur est proposé.
- **Contrôles à la saisie d'une dépense** : imputation directe dont les montants égalent la dépense, pourcentages et pondérations à exactement 100 %, articles du conteneur uniquement. Une base manquante (poids, volume) est signalée avant même le calcul.
- **Saisie à l'écran** : les totaux et aperçus (montant en F CFA, total des pourcentages, nombre de pièces) sont calculés dans le navigateur ; le serveur recalcule et contrôle tout à l'enregistrement.
- **Justificatifs** : fichiers privés (PDF ou image, 10 Mo au plus), téléchargeables seulement par qui peut voir le conteneur.
- **Calcul avant réception** : permis (avec un avertissement) pour avoir une estimation ; la **validation** exige le statut « Réceptionné ».
- **Brouillon périmé** : si un article ou une dépense change après le calcul, la validation est refusée tant que le calcul n'est pas relancé (comparaison de l'empreinte des entrées).
- **Réouverture** : administrateur seulement, avec un motif obligatoire, conservé sur la version remplacée et dans le journal d'audit. Le conteneur repasse « Réceptionné » ; le calcul suivant crée une nouvelle version.
- **Coût par carton** : coût unitaire × pièces du carton, arrondi au franc ; en cartons variables, on affiche la fourchette.
- **Prix retenu** : le prix arrondi quand un pas d'arrondi est choisi (25 F supérieurs par défaut), sinon le prix théorique ; les deux sont enregistrés dans la grille.
- **Marge propre d'un article** : elle vaut pour cet article dans tous les conteneurs (comme la marge d'une catégorie). Marges admises : de −90 % à +1 000 %.
- **Grille tarifaire** : elle s'enregistre seulement sur un calcul validé ; sur un brouillon, les prix sont affichés comme estimation. Un prix sous le coût exige une case de confirmation.
- **Rentabilité prévisionnelle** : toutes les pièces vendables vendues aux prix retenus ; le coût est le coût total du conteneur (pièces endommagées comprises). Prix par carton = prix unitaire × pièces du carton (cartons uniformes).
- **Droits sur les prix** : administrateur, comptable et commercial modifient marges, niveaux et arrondi ; le lecteur consulte.
- **Assistant — confirmation** : les outils d'écriture (créer un conteneur, un article, une dépense, saisir des cartons, importer un fichier, lancer ou valider un calcul, définir une marge) préparent une proposition affichée avec Confirmer / Refuser ; l'enregistrement se fait au clic, avec les droits de l'utilisateur à ce moment-là. Lancer un calcul crée un brouillon : il passe donc aussi par une confirmation.
- **Assistant — limites** : il ne supprime rien, ne rouvre pas un calcul validé et ne modifie pas un conteneur verrouillé (outils absents ou refusés). Le lecteur l'utilise en lecture seule.
- **Assistant — chiffres** : tous les montants sont formatés par l'application et cités tels quels ; chaque résultat d'outil indique le conteneur, la version de calcul et son statut, et le lien de l'écran.
- **Assistant — données transmises** : seules les données demandées par la demande passent au fournisseur d'IA. Un PDF ou une image joints sont transmis (pour lire une facture) ; un fichier Excel ne l'est pas : il est lu par l'importeur de l'application.
- **Assistant — modèle** : Claude Opus 5.5, réflexion adaptative, effort réglable, repli automatique côté serveur si une demande est déclinée, mise en cache des consignes et des outils.
- **Rapports — version** : par défaut, la version validée ; à défaut le brouillon, et le document est marqué « PROVISOIRE ». Une ancienne version (remplacée) reste éditable, avec le motif de sa réouverture.
- **Rapports — grille et rentabilité** : prix calculés avec les marges et l'arrondi actuels ; le document signale si la grille n'a pas été enregistrée ou si les marges ont changé depuis. Le rapport de rentabilité reprend les scénarios de l'écran (dont la répartition 60 / 30 / 10).
- **Rapports — Excel** : les montants sont de vrais nombres (avec un format « 1 579 499 F »), donc modifiables et calculables. Chaque export PDF ou Excel est noté dans le journal d'audit.
- **Historique** : seuls les calculs validés y figurent. Prix et marges comparés : ceux de la grille enregistrée du calcul, sinon ceux des marges actuelles. Évolution = variation du coût unitaire de revient.
- **Simulations de prix** : une marge simulée par niveau remplace, le temps de la simulation, toutes les marges de ce niveau (catégorie et article compris) ; rien n'est enregistré.
