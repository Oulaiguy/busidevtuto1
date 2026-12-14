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
| 9–12 | Assistant, rapports, production | ⏳ |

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
| `app/Services/Items` | Articles d'un conteneur, cartons, import Excel avec aperçu, modèle à télécharger. |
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
