# Essayer ACI sur votre ordinateur

Pour ouvrir l'application tout de suite, sans serveur ni connaissances techniques. Comptez environ 15 minutes la première fois.

Cet essai tourne **sur votre ordinateur seulement** : l'équipe n'y a pas accès. Pour un accès partagé et sécurisé, voir la mise en production ([production.md](production.md)).

## 1. Installer Docker Desktop (une seule fois)

Téléchargez Docker Desktop sur **docker.com/products/docker-desktop**, pour Windows, Mac ou Linux. Installez-le, puis lancez-le. Attendez que la baleine en bas de la fenêtre indique « Engine running ».

Sous Windows, Docker peut demander d'activer « WSL 2 » et de redémarrer : acceptez.

## 2. Télécharger l'application

Sur GitHub, ouvrez le dépôt `oulaiguy/busidevtuto1`. Choisissez la branche `claude/pensive-carson-9mbqan` avec le bouton de branche en haut à gauche. Cliquez ensuite sur **Code → Download ZIP**, puis décompressez le fichier, par exemple sur le Bureau.

## 3. Lancer

Ouvrez un terminal dans le dossier décompressé :

- **Windows** : ouvrez le dossier, cliquez dans la barre d'adresse, tapez `powershell`, puis Entrée.
- **Mac** : clic droit sur le dossier → **Nouveau terminal au dossier**.

Puis tapez :

```bash
docker compose up -d --build
```

La première fois, la préparation prend 5 à 10 minutes : téléchargement puis construction. Les fois suivantes, quelques secondes.

## 4. Ouvrir

Dans votre navigateur : **http://localhost:8000**

Comptes de démonstration (mot de passe `password` pour tous) :

| Compte | Rôle |
|---|---|
| `admin@aci.test` | Administrateur |
| `accountant@aci.test` | Comptable |
| `sales@aci.test` | Commercial |
| `viewer@aci.test` | Lecteur |

Le conteneur DEMO-001, l'exemple de la section 8 du cahier des charges, est déjà saisi. Vous pouvez aussi créer vos propres conteneurs.

## Arrêter, relancer, repartir de zéro

Dans le même dossier :

| Action | Commande |
|---|---|
| Arrêter | `docker compose stop` |
| Relancer (vos saisies sont conservées) | `docker compose start` |
| Voir ce qui se passe | `docker compose logs -f` |
| Tout effacer et repartir de zéro | `docker compose down -v` puis `docker compose up -d --build` |

## Essayer l'assistant (facultatif)

Il faut une clé d'API Anthropic, à créer dans la Console Anthropic (console.anthropic.com → API Keys). Créez un fichier texte nommé `.env` dans le dossier de l'application, avec cette ligne :

```
ANTHROPIC_API_KEY=votre-clé
```

Puis relancez : `docker compose up -d`.

## Bon à savoir

- Les données sont gardées par Docker sur votre ordinateur, même après un arrêt, jusqu'à `docker compose down -v`.
- Ce mode d'essai utilise une base SQLite et n'a ni HTTPS ni sauvegardes. N'y saisissez pas vos vraies données de façon durable : elles ne sont pas protégées comme en production.
