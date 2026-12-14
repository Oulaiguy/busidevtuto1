<?php

return [
    // Dossier des sauvegardes (deploy/backup.sh) ; aci:verifier contrôle leur fraîcheur.
    'backup_dir' => env('ACI_BACKUP_DIR', '/var/backups/aci'),
];
