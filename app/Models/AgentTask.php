<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Appel d'outil de l'assistant, enregistré avec ses paramètres et son résultat.
 */
class AgentTask extends Model
{
    protected $fillable = ['message_id', 'tool_use_id', 'tool', 'parameters', 'preview', 'result', 'status', 'confirmed_by', 'confirmed_at'];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'preview' => 'array',
            'result' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
