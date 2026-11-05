<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChatConversation extends Model
{
    use HasFactory;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'bot_id',
        'session_id',
        'origin',
    ];

    /** What the visitor gave on the welcome screen; the engine writes it. */
    protected function casts(): array
    {
        return ['visitor_details' => 'array'];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(BotProfile::class, 'bot_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'conversation_id')->orderBy('created_at', 'asc');
    }
}
