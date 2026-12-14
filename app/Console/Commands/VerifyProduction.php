<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role as RoleModel;
use Throwable;

/**
 * Contrôle de mise en production : configuration, base, droits d'écriture, sauvegardes.
 * Code de sortie 1 si un point bloquant échoue ; les avertissements n'empêchent rien.
 */
class VerifyProduction extends Command
{
    protected $signature = 'aci:verifier';

    protected $description = 'Vérifie que le serveur est prêt pour la production';

    private int $failures = 0;

    public function handle(Migrator $migrator): int
    {
        $this->line('Vérification de la mise en production de '.config('app.name'));
        $this->newLine();

        $this->check(app()->isProduction(), 'Environnement « production »', 'APP_ENV='.app()->environment().' : mettez APP_ENV=production.');
        $this->check(! config('app.debug'), 'Mode débogage désactivé', 'APP_DEBUG=true affiche le détail des erreurs aux utilisateurs : mettez APP_DEBUG=false.');
        $this->check(filled(config('app.key')), 'Clé de chiffrement (APP_KEY)', 'Lancez php artisan key:generate.');
        $this->check(str_starts_with((string) config('app.url'), 'https://'), 'Adresse en HTTPS ('.config('app.url').')', 'APP_URL doit commencer par https://.');

        try {
            $driver = DB::connection()->getDriverName();
            $this->check(in_array($driver, ['mysql', 'mariadb'], true), "Base de données joignable ({$driver})", 'La production utilise MySQL 8 (DB_CONNECTION=mysql).');
        } catch (Throwable $e) {
            $this->check(false, 'Base de données joignable', $e->getMessage());

            return $this->summary();
        }

        $migrator->setConnection(null);
        $pending = $migrator->repositoryExists()
            ? array_diff(array_keys($migrator->getMigrationFiles($migrator->paths() ?: [database_path('migrations')])), $migrator->getRepository()->getRan())
            : ['toutes'];
        $this->check($pending === [], 'Base à jour (migrations)', count($pending).' migration(s) en attente : php artisan migrate --force.');
        $this->check(RoleModel::count() >= count(Role::cases()), 'Rôles et droits installés', 'Lancez php artisan db:seed --force.');

        foreach ([storage_path('app'), storage_path('logs'), storage_path('framework/sessions'), base_path('bootstrap/cache')] as $dir) {
            $this->check(is_writable($dir), 'Écriture possible : '.str_replace(base_path().'/', '', $dir), 'Le serveur web doit pouvoir écrire dans ce dossier.');
        }

        $admins = User::whereHas('roles', fn ($q) => $q->where('name', Role::Admin->value))->where('is_active', true)->count();
        $this->warnUnless($admins > 0, 'Administrateur actif', 'Aucun : ouvrez le site, l\'écran « Première installation » crée le compte administrateur.');
        $this->warnUnless(app()->configurationIsCached(), 'Configuration mise en cache', 'Lancez php artisan config:cache (fait par deploy/deploy.sh).');
        $this->warnUnless((bool) config('session.secure') || ! str_starts_with((string) config('app.url'), 'https://'), 'Cookie de session réservé au HTTPS', 'Mettez SESSION_SECURE_COOKIE=true.');

        $last = collect(glob(rtrim(config('aci.backup_dir'), '/').'/aci-*.sql.gz') ?: [])->map(fn ($f) => filemtime($f))->max();
        $this->warnUnless($last !== null && $last > time() - 26 * 3600,
            'Sauvegarde de moins de 26 h',
            $last ? 'Dernière sauvegarde : '.date('d/m/Y H:i', $last).'. Vérifiez la tâche planifiée (cron).' : 'Aucune sauvegarde dans '.config('aci.backup_dir').' : lancez deploy/backup.sh.');

        $this->warnUnless(filled(config('services.anthropic.key')), 'Assistant configuré (ANTHROPIC_API_KEY)', 'Sans clé, l\'assistant est indisponible ; les écrans fonctionnent.');
        $this->warnUnless(config('mail.default') !== 'log', 'Envoi d\'e-mails configuré', 'MAIL_MAILER=log : « Mot de passe oublié » n\'envoie rien. L\'administrateur peut redonner un mot de passe depuis Utilisateurs.');

        return $this->summary();
    }

    private function check(bool $ok, string $label, string $fix): void
    {
        if ($ok) {
            $this->line("  <info>✓</info> {$label}");
        } else {
            $this->failures++;
            $this->line("  <error>✗</error> {$label}");
            $this->line("      {$fix}");
        }
    }

    private function warnUnless(bool $ok, string $label, string $fix): void
    {
        if ($ok) {
            $this->line("  <info>✓</info> {$label}");
        } else {
            $this->line("  <comment>!</comment> {$label}");
            $this->line("      {$fix}");
        }
    }

    private function summary(): int
    {
        $this->newLine();
        if ($this->failures > 0) {
            $this->error("{$this->failures} point(s) bloquant(s) : corrigez-les avant d'ouvrir l'application.");

            return self::FAILURE;
        }
        $this->info('Prêt pour la production (les points « ! » sont des avertissements).');

        return self::SUCCESS;
    }
}
