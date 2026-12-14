<?php

use App\Enums\Role;
use App\Models\User;
use App\Services\Users\UserManager;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/*
 * Gestion des utilisateurs (section 3), réservée à l'administrateur.
 * Les droits sont aussi vérifiés à chaque action, pas seulement à l'ouverture de l'écran.
 */
new #[Layout('layouts.app')] class extends Component
{
    /** null : formulaire fermé ; 0 : nouveau compte ; sinon id du compte modifié. */
    public ?int $editing = null;

    public string $name = '';
    public string $email = '';
    public string $role = 'accountant';
    public bool $is_active = true;
    public string $password = '';

    public function create(): void
    {
        $this->authorizeManage();
        $this->resetForm();
        $this->editing = 0;
    }

    public function edit(int $id, UserManager $users): void
    {
        $this->authorizeManage();
        $user = User::findOrFail($id);

        $this->resetErrorBag();
        $this->editing = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->role = $users->roleOf($user)?->value ?? Role::Viewer->value;
        $this->is_active = $user->is_active;
        $this->password = '';
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function save(UserManager $users): void
    {
        $this->authorizeManage();
        $isNew = $this->editing === 0;

        $data = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')->ignore($isNew ? null : $this->editing)],
            'role' => ['required', Rule::enum(Role::class)],
            'is_active' => ['boolean'],
            'password' => [$isNew ? 'required' : 'nullable', 'string', Rules\Password::defaults()],
        ]);

        if ($isNew) {
            $users->create(auth()->user(), $data);
            session()->flash('status', 'Compte créé. Communiquez le mot de passe à son titulaire.');
        } else {
            $users->update(auth()->user(), User::findOrFail($this->editing), $data);
            session()->flash('status', 'Compte modifié.');
        }

        $this->resetForm();
    }

    public function with(): array
    {
        return [
            'users' => User::with('roles')->orderBy('name')->get(),
            'roles' => Role::cases(),
        ];
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()->can(\App\Enums\Permission::ManageUsersAndSettings->value), 403);
    }

    private function resetForm(): void
    {
        $this->resetErrorBag();
        $this->editing = null;
        $this->name = $this->email = $this->password = '';
        $this->role = Role::Accountant->value;
        $this->is_active = true;
    }
}; ?>

<x-slot name="header">
    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Utilisateurs</h2>
</x-slot>

<div class="py-10">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('status'))
            <div class="rounded-md bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif

        <div class="flex justify-end">
            <x-primary-button wire:click="create">Nouveau compte</x-primary-button>
        </div>

        @if ($editing !== null)
            <form wire:submit="save" class="bg-white shadow-sm sm:rounded-lg p-6 space-y-4">
                <h3 class="font-medium text-gray-900">{{ $editing === 0 ? 'Nouveau compte' : 'Modifier le compte' }}</h3>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <x-input-label for="name" value="Nom" />
                        <x-text-input wire:model="name" id="name" class="block mt-1 w-full" required />
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="email" value="Adresse e-mail" />
                        <x-text-input wire:model="email" id="email" type="email" class="block mt-1 w-full" required />
                        <x-input-error :messages="$errors->get('email')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="role" value="Rôle" />
                        <select wire:model="role" id="role" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            @foreach ($roles as $r)
                                <option value="{{ $r->value }}">{{ $r->label() }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('role')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="password" :value="$editing === 0 ? 'Mot de passe provisoire' : 'Nouveau mot de passe (laisser vide pour ne pas changer)'" />
                        <x-text-input wire:model="password" id="password" type="password" class="block mt-1 w-full" autocomplete="new-password" />
                        <x-input-error :messages="$errors->get('password')" class="mt-2" />
                    </div>
                </div>

                @if ($editing !== 0)
                    <label class="inline-flex items-center">
                        <input type="checkbox" wire:model="is_active" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500">
                        <span class="ms-2 text-sm text-gray-700">Compte actif</span>
                    </label>
                    <x-input-error :messages="$errors->get('is_active')" class="mt-2" />
                @endif

                <div class="flex justify-end gap-3">
                    <x-secondary-button wire:click="cancel">Annuler</x-secondary-button>
                    <x-primary-button>Enregistrer</x-primary-button>
                </div>
            </form>
        @endif

        <div class="bg-white shadow-sm sm:rounded-lg overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-gray-600">
                    <tr>
                        <th class="px-4 py-3 font-medium">Nom</th>
                        <th class="px-4 py-3 font-medium">Adresse e-mail</th>
                        <th class="px-4 py-3 font-medium">Rôle</th>
                        <th class="px-4 py-3 font-medium">Statut</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($users as $user)
                        <tr wire:key="user-{{ $user->id }}">
                            <td class="px-4 py-3">{{ $user->name }}</td>
                            <td class="px-4 py-3">{{ $user->email }}</td>
                            <td class="px-4 py-3">{{ Role::tryFrom($user->roles->first()?->name ?? '')?->label() ?? '—' }}</td>
                            <td class="px-4 py-3">
                                @if ($user->is_active)
                                    <span class="text-green-700">Actif</span>
                                @else
                                    <span class="text-gray-500">Désactivé</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                <button wire:click="edit({{ $user->id }})" class="text-indigo-600 hover:text-indigo-800">Modifier</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
