<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    use HasFactory;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'conversation_id',
        'sender',
        'content',
        'reasoning',
        'tokens_used',
        // Prompt and completion, the two halves of tokens_used. Null when the
        // endpoint reported no usage or the answer predates them.
        'tokens_in',
        'tokens_out',
        // The statement that answered, when live data did. Null on every
        // message the database did not answer.
        'db_sql',
        'db_row_count',
        // Which model did each job, as JSON. Null on messages written before
        // the column existed, and on visitor messages.
        'model_trace',
        // What the intent step decided, on the visitor's own row.
        'intent',
        'intent_query',
        // What the guard named, when it refused a message or flagged an answer.
        'guard_flag',
        // The real answer an output rule replaced with the refusal.
        'withheld_content',
        // On an answer, for the analytics page: which source answered, the
        // citations as JSON, and the visitor's wait. Null before tracking began.
        'source_kind',
        'citations',
        'first_token_ms',
        'response_ms',
        // Served from the answer cache rather than written by the model.
        'cache_hit',
        // The grounding check: null when it did not run, false with the
        // unsupported claim in the note when it found one.
        'grounded',
        'grounding_note',
        // Why the answer said what it said, see the engine's explain.py: the
        // passages and their scores, a confidence level, and the passage
        // influence a super admin measured. Never sent to a visitor.
        'evidence',
        'confidence',
        'attribution',
    ];

    protected function casts(): array
    {
        return [
            'cache_hit' => 'boolean',
            'grounded' => 'boolean',
            'evidence' => 'array',
            'attribution' => 'array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }

    /** Files the visitor attached to this message, or the bot handed back with it. */
    public function files(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ChatFile::class, 'message_id')->orderBy('created_at');
    }

    /** The connector tools called for this answer, in order. */
    public function toolCalls(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ChatToolCall::class, 'message_id')->orderBy('created_at');
    }
}
