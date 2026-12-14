# Mise en production d'ACI (phase 12)

Ce guide installe ACI sur un serveur à vous, accessible en HTTPS, avec une sauvegarde chaque nuit.

Comptez environ une heure la première fois, dont 15 à 20 minutes d'installation automatique.

## 1. Ce qu'il faut

| Élément | Recommandation |
|---|---|
| **Serveur** | Un serveur privé virtuel (VPS) sous **Ubuntu 24.04**, avec au moins 2 processeurs, 4 Go de mémoire et 40 Go de disque. Exemples : OVHcloud, Hetzner, Contabo, Scaleway, ou un hébergeur local. Entre 5 et 15 € par mois. |
| **Nom de domaine** | Par exemple `aci.mon-entreprise.com`, chez votre registraire (OVH, Gandi, GoDaddy…). |
| **Accès** | Une connexion SSH au serveur en root, ou avec `sudo`. |
| **Adresse e-mail** | Elle reçoit les alertes du certificat HTTPS. |
| **Stockage externe** (fortement conseillé) | Google Drive, Dropbox, OneDrive, Backblaze B2 ou S3, pour garder une copie des sauvegardes hors du serveur. |

Un hébergement mutualisé classique (cPanel, sans accès SSH) ne convient pas. L'application a besoin de PHP 8.3, de MySQL 8, de tâches planifiées et d'un accès en ligne de commande.

## 2. Pointer le nom de domaine vers le serveur

Chez votre registraire, créez un enregistrement **A** :
- **nom** : `aci` (ou `@` pour le domaine nu) ;
- **valeur** : l'adresse IPv4 du serveur.

Vérifiez que le nom répond avant de continuer. Cela prend de quelques minutes à quelques heures.

```bash
ping aci.mon-entreprise.com
```

## 3. Donner au serveur l'accès au code

Le dépôt GitHub est privé. Sur le serveur, créez une **clé de déploiement**, en lecture seule :

```bash
ssh-keygen -t ed25519 -N "" -f /root/.ssh/aci_deploy
```

```bash
cat /root/.ssh/aci_deploy.pub
```

Sur GitHub, ouvrez le dépôt, puis **Settings → Deploy keys → Add deploy key**. Collez la clé et ne cochez pas « Allow write access ».

Puis, sur le serveur :

```bash
printf 'Host github.com\n  IdentityFile /root/.ssh/aci_deploy\n' >> /root/.ssh/config
```

```bash
ssh -T git@github.com
```

La dernière commande doit répondre « successfully authenticated ».

## 4. Installer

Récupérez le script d'installation, puis lancez-le avec votre domaine, votre e-mail et la branche à installer :

```bash
git clone --branch main git@github.com:oulaiguy/busidevtuto1.git /root/aci-install
```

```bash
DOMAIN=aci.mon-entreprise.com EMAIL=admin@mon-entreprise.com REPO=git@github.com:oulaiguy/busidevtuto1.git BRANCH=main bash /root/aci-install/deploy/install.sh
```

Le script fait tout, sans autre question :
- installe nginx, PHP 8.3, MySQL 8 et Node.js ;
- crée la base de données avec un mot de passe aléatoire ;
- prépare le fichier `.env` de production ;
- construit l'application ;
- obtient le certificat HTTPS gratuit (Let's Encrypt) ;
- programme la sauvegarde de chaque nuit ;
- active le pare-feu (SSH, HTTP et HTTPS seulement) ;
- lance la vérification `aci:verifier`.

Il peut être relancé sans risque si une étape a échoué.

Le code est installé dans `/var/www/aci` et appartient à l'utilisateur système `aci`. Le certificat HTTPS se renouvelle tout seul.

## 5. Premier accès

1. Ouvrez `https://aci.mon-entreprise.com`. L'écran **Première installation** crée le compte administrateur.
2. Menu **Utilisateurs** : créez les comptes de l'équipe (Comptable, Commercial, Lecteur).
3. Menu **Tarification** : vérifiez les niveaux de clientèle, les marges et l'arrondi.

Le serveur ne contient pas les données de démonstration (DEMO-001) : vous partez d'une base vide.

## 6. Configurer l'assistant

Créez une clé d'API dans la Console Anthropic (console.anthropic.com → **API Keys**). Puis, sur le serveur :

```bash
sudo nano /var/www/aci/.env
```

Ajoutez la ligne `ANTHROPIC_API_KEY=…`, enregistrez, puis rechargez la configuration :

```bash
sudo -u aci php /var/www/aci/artisan config:cache
```

La clé ne doit apparaître que dans ce fichier : jamais dans le code, un e-mail ou une discussion.

## 7. E-mails (facultatif)

Sans configuration, « Mot de passe oublié » n'envoie rien. L'administrateur peut toujours redonner un mot de passe depuis **Utilisateurs**.

Pour activer les e-mails, renseignez dans `.env` les réglages SMTP de votre messagerie :
- `MAIL_MAILER=smtp`
- `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`
- `MAIL_FROM_ADDRESS`

Puis relancez `config:cache`, comme à l'étape 6.

## 8. Sauvegardes

**Chaque nuit à 2 h 30**, `deploy/backup.sh` enregistre dans `/var/backups/aci` :
- `aci-AAAAMMJJ-HHMM.sql.gz` : toute la base de données ;
- `aci-AAAAMMJJ-HHMM-fichiers.tar.gz` : les justificatifs joints et le fichier `.env`.

Le script garde les 14 dernières sauvegardes, plus celle du 1er de chaque mois pendant un an. Il vérifie aussi que chaque archive se relit.

**Une sauvegarde restée sur le serveur ne protège pas d'une panne du serveur.** Copiez-les ailleurs avec rclone :

```bash
sudo apt-get install -y rclone
```

```bash
sudo -u aci rclone config
```

`rclone config` crée un « remote », par exemple `gdrive` pour Google Drive. Ajoutez ensuite `BACKUP_REMOTE=gdrive:aci-sauvegardes` dans `.env` : chaque sauvegarde y sera copiée.

Sauvegarde à la demande, par exemple avant une grosse saisie :

```bash
sudo -u aci /var/www/aci/deploy/backup.sh
```

### Tester une restauration (à faire une fois, puis tous les trois mois)

```bash
ls -lt /var/backups/aci | head
```

```bash
sudo -u aci /var/www/aci/deploy/restore.sh /var/backups/aci/aci-AAAAMMJJ-HHMM.sql.gz --fichiers
```

La restauration sauvegarde d'abord l'état actuel, met le site en maintenance, remplace la base et, avec `--fichiers`, les justificatifs, puis rouvre le site.

**Attention : le fichier `.env` contient la clé `APP_KEY`.** Gardez une copie de `.env` en lieu sûr, hors du serveur. Il est inclus dans l'archive `-fichiers`.

## 9. Mettre à jour l'application

Quand une nouvelle version est publiée sur la branche installée :

```bash
sudo -u aci /var/www/aci/deploy/deploy.sh
```

```bash
sudo systemctl reload php8.3-fpm
```

Le script :
- fait une sauvegarde ;
- met le site en maintenance (environ une minute) ;
- installe la nouvelle version et met la base à jour ;
- rouvre le site.

En cas d'erreur, le site reste en maintenance. Relancez le script après correction, ou restaurez la sauvegarde faite au début.

## 10. Surveiller

- **Vérification complète** :

  ```bash
  sudo -u aci php /var/www/aci/artisan aci:verifier
  ```

  Une ligne ✗ bloque, une ligne ! est un simple avertissement.
- **Disponibilité** : l'adresse `https://aci.mon-entreprise.com/up` répond « 200 » quand l'application fonctionne. Un service gratuit comme UptimeRobot peut l'appeler toutes les 5 minutes et vous prévenir par e-mail.
- **Journaux d'erreurs** : `/var/www/aci/storage/logs/laravel-AAAA-MM-JJ.log`. Les sauvegardes ont le leur : `storage/logs/backup.log`.
- **Mises à jour de sécurité d'Ubuntu** : elles s'appliquent toutes seules (`unattended-upgrades`, actif par défaut). Redémarrez le serveur quand `/var/run/reboot-required` existe.

## 11. Sécurité : ce qui est en place

- **HTTPS obligatoire** : redirection depuis HTTP, en-tête HSTS, cookies de session réservés au HTTPS et chiffrés.
- **Configuration de production** : `APP_DEBUG=false`, donc aucun détail technique affiché en cas d'erreur.
- **Fichiers protégés** : le fichier `.env` n'est lisible que par l'application. Les justificatifs ne sont pas publics : chaque téléchargement vérifie les droits de l'utilisateur.
- **Pare-feu** : seuls SSH, HTTP et HTTPS sont ouverts. MySQL n'écoute que sur le serveur lui-même.
- **En-têtes de sécurité** : pas d'affichage dans le cadre d'un autre site, pas d'interprétation de type de fichier.

À faire de votre côté :
- se connecter en SSH par clé plutôt que par mot de passe ;
- donner à chacun son propre compte dans ACI (rôle le plus restreint possible) ;
- désactiver aussitôt le compte d'une personne qui quitte l'entreprise.

## En cas de problème

| Symptôme | Que faire |
|---|---|
| « 502 Bad Gateway » | `sudo systemctl restart php8.3-fpm`, puis lisez le journal du jour. |
| Le site affiche « Service indisponible » (maintenance) | Une mise à jour ou une restauration s'est arrêtée en route. Relancez-la, ou rouvrez le site : `sudo -u aci php /var/www/aci/artisan up`. |
| Le certificat HTTPS a expiré | Testez le renouvellement : `sudo certbot renew --dry-run`. Vérifiez que le domaine pointe toujours vers le serveur. |
| L'assistant répond « pas encore configuré » | La clé `ANTHROPIC_API_KEY` manque, ou la configuration n'a pas été rechargée (étape 6). |
| Le disque est plein | Vérifiez `/var/backups/aci` et `storage/logs`. Le journal quotidien est gardé 14 jours. |
