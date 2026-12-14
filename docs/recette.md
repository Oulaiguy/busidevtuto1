# Cahier de recette — ACI v1 (phase 11)

Ce cahier vérifie les 14 critères de validation de la section 12.3 du cahier des charges.

- **Recette automatique** (`tests/Feature/AcceptanceTest.php`) : déroule les 14 critères sur un conteneur fictif saisi par les écrans. Elle passe sur SQLite et sur MySQL 8 (voir la fin du document).
- **Recette manuelle** : à faire par le comptable avec **un conteneur réel**. Elle seule montre que l'application convient à vos données et à vos habitudes.

Notez pour chaque étape **OK**, **KO** ou **Remarque**. Un KO bloque la mise en production ; une remarque peut attendre une version suivante.

## Avant de commencer

| À préparer | Qui | Fait |
|---|---|---|
| Un conteneur réel déjà arrivé : liste de colisage (articles, quantités, prix, cartons) et factures de toutes les dépenses | Comptable | ☐ |
| Les taux de change utilisés pour ce conteneur (avec leur date) | Comptable | ☐ |
| Le coût de revient calculé à la main ou sur Excel pour ce conteneur, pour comparer | Comptable | ☐ |
| Les marges habituelles par niveau de clientèle (et les exceptions par catégorie ou article) | Commercial | ☐ |
| Une clé d'API Anthropic (`ANTHROPIC_API_KEY` dans le fichier `.env` du serveur) | Administrateur | ☐ |
| Quatre comptes : un par rôle (Administrateur, Comptable, Commercial, Lecteur) | Administrateur | ☐ |

Conseil : faites la recette sur une copie de travail (base séparée), pas sur la future base de production.

## Les 14 critères

### 1. Enregistrer un conteneur avec plusieurs articles
Rôle : Comptable.
1. **Conteneurs → Nouveau** : saisissez le conteneur réel (numéro, fournisseur, devise, taux et date du taux, dates).
2. **Marchandises** : saisissez les articles à la main, ou importez la liste avec le **modèle Excel** (bouton « Importer »).
3. Vérifiez à l'aperçu de l'import que les lignes en rouge correspondent bien à de vraies erreurs.

Attendu : tous les articles apparaissent avec le bon prix et le bon total d'achat en F CFA (quantité commandée × prix × taux).

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 2. Enregistrer des cartons de contenances différentes
1. Pour au moins un article, choisissez **Cartons variables** et saisissez le nombre de pièces de chaque carton (« 20;18;25 » ou une ligne par carton).
2. Saisissez les quantités **reçues** et **endommagées**.

Attendu : le total des cartons correspond à la quantité reçue, sinon un écart est signalé.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 3. Enregistrer des dépenses de plusieurs catégories et devises
1. **Dépenses** : saisissez toutes les factures du conteneur, avec leur devise et leur taux.
2. Joignez au moins un justificatif (PDF ou photo).
3. Saisissez la TVA déductible comme **non incorporable**.

Attendu : le montant en F CFA est arrondi au franc et égal à celui que vous avez calculé. La TVA apparaît à part.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 4. Répartir les charges selon chacune des 8 méthodes
Votre conteneur réel n'utilisera sans doute pas les 8 méthodes. Vérifiez **celles que vous utilisez**. La recette automatique couvre les 8 : valeur d'achat, nombre de pièces, poids, volume, nombre de cartons, imputation directe, manuelle et combinée.

1. **Coût de revient → Lancer le calcul**.
2. Dans **Répartition des charges**, survolez un montant pour voir la part exacte avant arrondi.

Attendu : chaque répartition est conforme à la méthode choisie.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 5. Vérifier que chaque dépense est répartie au franc près
Attendu : sous chaque colonne de dépense, « = montant ✓ ». Le total des frais est égal à la somme des dépenses incorporées.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 6. Retrouver exactement les résultats de l'exemple de la section 8
Ouvrez le conteneur **DEMO-001** (installé avec les données de démonstration) et lancez le calcul.

Attendu : coûts unitaires 1 579,4990 F (ampoule), 2 183,3436 F (multiprise), 674,4985 F (interrupteur) ; coût total 3 780 000 F.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 7. Calculer le coût de chaque pièce et de chaque carton, casse comprise
Comparez avec **votre calcul à la main ou sur Excel** du conteneur réel.

Attendu :
- les pièces endommagées ne sont pas vendables, mais leur coût est réparti sur les pièces vendables ;
- le coût par carton est affiché (une fourchette pour les cartons variables) ;
- un écart avec votre calcul s'explique (arrondi au franc, méthode différente). Notez-le.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 8. Déterminer les prix grossiste, semi-grossiste et détaillant
Rôle : Comptable, puis Commercial.
1. **Tarification** : réglez les marges par niveau, les exceptions et l'arrondi.
2. **Coût de revient → Valider** (Comptable).
3. **Prix de vente** : vérifiez les prix, puis **Enregistrer la grille**.

Attendu : les prix sont ceux que vous pratiquez, à l'arrondi près. Un prix sous le coût est en rouge et demande une confirmation.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 9. Calculer marges et bénéfices prévisionnels
Attendu : les quatre scénarios (tout en grossiste, tout en semi-grossiste, tout en détaillant, répartition personnalisée) donnent un chiffre d'affaires et un bénéfice plausibles. Le bénéfice par article est classé du plus rentable au moins rentable.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 10. Rouvrir un calcul validé et retrouver l'ancienne version
Rôle : Administrateur, puis Comptable.
1. **Coût de revient → Rouvrir**, avec un motif (Administrateur).
2. Corrigez une dépense, relancez le calcul et validez (Comptable).

Attendu : la version 2 est en vigueur. La version 1 reste consultable, marquée « remplacée », avec son motif et ses montants d'origine.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 11. Vérifier qu'un Lecteur ne peut rien modifier
Rôle : Lecteur. Parcourez tous les écrans.

Attendu :
- aucun bouton Ajouter, Modifier, Supprimer, Calculer, Valider ou Enregistrer ;
- pas de menu Utilisateurs ;
- l'assistant fonctionne en lecture seule.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 12. Obtenir de l'assistant une réponse explicable, qui cite la version de calcul
**Nécessite la clé d'API.** Posez au moins ces questions depuis la fiche du conteneur réel :
- « Combien me coûte réellement un [article] ? »
- « Pourquoi les frais du [article] sont-ils si élevés ? »
- « Propose une marge de 20 % pour les détaillants. »
- « Voici mes frais de douane » (avec la facture en PDF jointe).

Attendu :
- chaque chiffre cité est celui de l'écran ;
- la version du calcul et son statut sont indiqués ;
- toute modification passe par **Confirmer / Refuser** ;
- rien n'est enregistré sur un refus.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 13. Générer les rapports Excel et PDF
**Documents et rapports** : ouvrez les 8 documents en PDF, en Excel et en impression.

Attendu :
- chaque document porte la version du calcul, sa date et le validateur ;
- dans Excel, les montants sont des nombres (une somme fonctionne) ;
- l'impression tient sur la page.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

### 14. Retrouver les anciennes importations et les comparer
Il faut au moins deux conteneurs validés (le conteneur réel et DEMO-001, ou deux conteneurs réels).

**Historique** :
1. Choisissez les deux conteneurs à comparer.
2. Cliquez sur une référence pour afficher l'historique de l'article.

Attendu : les articles communs sont rapprochés par référence. Les hausses de coût sont signalées. L'historique donne, conteneur par conteneur, le prix d'achat, la douane par pièce, le coût unitaire et la marge.

| Résultat | Remarque |
|---|---|
| ☐ OK ☐ KO | |

## Procès-verbal

| | |
|---|---|
| Date de la recette | |
| Conteneur réel utilisé | |
| Critères OK | … / 14 |
| Réserves (remarques à traiter plus tard) | |
| Décision | ☐ Mise en production ☐ Corrections puis nouvelle recette |
| Nom et signature | |

## Recette automatique : comment la lancer

Sur SQLite (rapide, sans installation) :

```bash
php artisan test
```

Sur MySQL 8, la base de production. La configuration `phpunit.mysql.xml` attend une base `aci_test` accessible à l'utilisateur `aci` (mot de passe `aci`) sur `127.0.0.1`. **Cette base est vidée à chaque lancement : ne lui donnez jamais une base réelle.**

```bash
mysql -uroot -e "CREATE DATABASE aci_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER 'aci'@'localhost' IDENTIFIED BY 'aci'; GRANT ALL ON aci_test.* TO 'aci'@'localhost';"
```

```bash
./vendor/bin/pest -c phpunit.mysql.xml
```

Les 14 critères seuls :

```bash
./vendor/bin/pest tests/Feature/AcceptanceTest.php
```
