<?php

namespace App\Services\Users;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role as RoleModel;

/**
 * Création et modification des comptes (section 3).
 *
 * - Le premier compte créé est l'administrateur ; ensuite seul un administrateur crée des comptes.
 * - Il reste toujours au moins un administrateur actif.
 * - Un utilisateur ne peut ni se désactiver ni changer son propre rôle.
 */
final class UserManager
{
    public function isFirstRun(): bool
    {
        return ! User::query()->exists();
    }

    /**
     * Crée le compte administrateur initial. Refusé dès qu'un compte existe.
     *
     * @param  array{name: string, email: string, password: string}  $data
     */
    public function createFirstAdministrator(array $data): User
    {
        return DB::transaction(function () use ($data) {
            // Verrou pour éviter que deux premiers comptes soient créés en même temps.
            if (User::query()->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'email' => "Le compte administrateur existe déjà. Demandez à l'administrateur de vous créer un compte.",
                ]);
            }

            $this->ensureRolesExist();

            $user = User::create([...$data, 'is_active' => true]);
            $user->assignRole(Role::Admin->value);

            activity('users')->performedOn($user)->causedBy($user)->log('Compte administrateur initial créé');

            return $user;
        });
    }

    /**
     * @param  array{name: string, email: string, password: string, role: string}  $data
     */
    public function create(User $actor, array $data): User
    {
        $role = Role::from($data['role']);

        return DB::transaction(function () use ($actor, $data, $role) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'is_active' => true,
            ]);
            $user->assignRole($role->value);

            activity('users')->performedOn($user)->causedBy($actor)
                ->withProperties(['role' => $role->value])
                ->log('Compte créé');

            return $user;
        });
    }

    /**
     * @param  array{name?: string, email?: string, role?: string, is_active?: bool, password?: string|null}  $data
     */
    public function update(User $actor, User $user, array $data): User
    {
        $newRole = isset($data['role']) ? Role::from($data['role']) : null;
        $oldRole = $this->roleOf($user);
        $active = $data['is_active'] ?? $user->is_active;

        if ($actor->is($user)) {
            if ($newRole !== null && $newRole !== $oldRole) {
                throw ValidationException::withMessages(['role' => 'Vous ne pouvez pas changer votre propre rôle.']);
            }
            if (! $active) {
                throw ValidationException::withMessages(['is_active' => 'Vous ne pouvez pas désactiver votre propre compte.']);
            }
        }

        $losesAdmin = $oldRole === Role::Admin && $user->is_active
            && (($newRole !== null && $newRole !== Role::Admin) || ! $active);

        if ($losesAdmin && $this->activeAdministratorCount() <= 1) {
            throw ValidationException::withMessages(['role' => 'Il doit rester au moins un administrateur actif.']);
        }

        return DB::transaction(function () use ($actor, $user, $data, $newRole, $oldRole, $active) {
            $user->fill(array_filter([
                'name' => $data['name'] ?? null,
                'email' => $data['email'] ?? null,
                'password' => $data['password'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''));
            $user->is_active = $active;
            $user->save();

            if ($newRole !== null && $newRole !== $oldRole) {
                $user->syncRoles([$newRole->value]);
                activity('users')->performedOn($user)->causedBy($actor)
                    ->withProperties(['old' => $oldRole?->value, 'new' => $newRole->value])
                    ->log('Rôle modifié');
            }

            if ($user->wasChanged('is_active')) {
                activity('users')->performedOn($user)->causedBy($actor)
                    ->log($active ? 'Compte réactivé' : 'Compte désactivé');
            }

            if (! empty($data['password'])) {
                activity('users')->performedOn($user)->causedBy($actor)->log('Mot de passe réinitialisé');
            }

            return $user;
        });
    }

    public function roleOf(User $user): ?Role
    {
        $name = $user->getRoleNames()->first();

        return $name ? Role::tryFrom($name) : null;
    }

    private function activeAdministratorCount(): int
    {
        return User::role(Role::Admin->value)->where('is_active', true)->count();
    }

    private function ensureRolesExist(): void
    {
        if (! RoleModel::where('name', Role::Admin->value)->exists()) {
            app(RolesAndPermissionsSeeder::class)->run();
        }
    }
}
