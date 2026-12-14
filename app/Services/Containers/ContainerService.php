<?php

namespace App\Services\Containers;

use App\Enums\ContainerStatus;
use App\Models\Container;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Création, modification, statuts et archivage des conteneurs (module 2).
 * Les droits sont vérifiés par ContainerPolicy avant d'appeler ce service.
 */
final class ContainerService
{
    /**
     * @param  array<string, mixed>  $data  Champs validés de la fiche
     */
    /** Prochaine référence interne libre : CONT-2026-001, -002… */
    public static function suggestReference(): string
    {
        $prefix = 'CONT-'.now()->format('Y').'-';
        $last = Container::withTrashed()->where('internal_reference', 'like', $prefix.'%')
            ->pluck('internal_reference')
            ->map(fn ($r) => (int) substr($r, strlen($prefix)))
            ->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
    }

    public function create(User $actor, array $data): Container
    {
        return Container::create([
            ...$this->normalize($data),
            'status' => ContainerStatus::Preparing,
            'created_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Container $container, array $data): Container
    {
        $this->ensureEditable($container);

        $container->update($this->normalize($data));

        return $container;
    }

    /**
     * Passe le conteneur à l'un des statuts manuels. Les dates d'arrivée et de réception
     * sont renseignées à la date du jour si elles sont vides.
     */
    public function changeStatus(Container $container, ContainerStatus $status): Container
    {
        $this->ensureEditable($container);

        if (! in_array($status, ContainerStatus::manual(), true)) {
            throw ValidationException::withMessages([
                'status' => "Le statut « {$status->label()} » ne se choisit pas directement.",
            ]);
        }

        $changes = ['status' => $status];

        $reached = fn (ContainerStatus $s) => array_search($status, ContainerStatus::manual(), true)
            >= array_search($s, ContainerStatus::manual(), true);

        if ($reached(ContainerStatus::Arrived) && $container->arrived_at === null) {
            $changes['arrived_at'] = today();
        }
        if ($status === ContainerStatus::Received && $container->received_at === null) {
            $changes['received_at'] = today();
        }

        $container->update($changes);

        return $container;
    }

    public function archive(Container $container, User $actor): Container
    {
        if ($container->status === ContainerStatus::Archived) {
            return $container;
        }

        return DB::transaction(function () use ($container, $actor) {
            $container->update([
                'status_before_archive' => $container->status,
                'status' => ContainerStatus::Archived,
            ]);

            activity('finance')->performedOn($container)->causedBy($actor)->log('Conteneur archivé');

            return $container;
        });
    }

    public function unarchive(Container $container, User $actor): Container
    {
        if ($container->status !== ContainerStatus::Archived) {
            return $container;
        }

        return DB::transaction(function () use ($container, $actor) {
            $container->update([
                'status' => $container->status_before_archive ?? ContainerStatus::Preparing,
                'status_before_archive' => null,
            ]);

            activity('finance')->performedOn($container)->causedBy($actor)->log('Conteneur désarchivé');

            return $container;
        });
    }

    private function ensureEditable(Container $container): void
    {
        if (! $container->isEditable()) {
            throw ValidationException::withMessages([
                'status' => "Le conteneur est verrouillé ({$container->status->label()}).",
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        $data['number'] = strtoupper(preg_replace('/\s+/', '', (string) $data['number']));
        $data['internal_reference'] = trim((string) $data['internal_reference']);
        $data['currency'] = strtoupper((string) $data['currency']);

        // En francs CFA, le taux est toujours 1.
        if ($data['currency'] === 'XOF') {
            $data['exchange_rate'] = '1';
            $data['exchange_rate_date'] = null;
        }

        foreach (['supplier_id', 'origin_country', 'ordered_at', 'arrived_at', 'received_at', 'exchange_rate_date', 'notes'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === '') {
                $data[$key] = null;
            }
        }

        return $data;
    }
}
