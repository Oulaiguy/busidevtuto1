# ACI – Assistant Comptable Intelligent

Application web qui calcule le coût de revient réel de chaque article importé par conteneur, puis propose des prix de vente rentables. Référence fonctionnelle : *Cahier des charges ACI v1.1*.

## État d'avancement

| Phase | Contenu | État |
|---|---|---|
| 1 | Installation, base de données, modèles, données de départ, tests | ✅ |
| 6 | Moteur de calcul (cas de la section 8 retrouvé au franc près) | ✅ |
| 7 | Versions de calcul : brouillon, validation, verrouillage, réouverture | ✅ partie serveur (écrans à faire) |
| 2 | Authentification, rôles, gestion des utilisateurs, tableau de bord | ✅ |
| 3 | Conteneurs : liste, fiche, statuts, archivage, fournisseurs | ✅ |
| 4–5, 8–12 | Articles et cartons, dépenses, prix, assistant, rapports, production | ⏳ |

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
