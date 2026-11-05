<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BotProfile extends Model
{
    // Deleting from a workspace only marks the bot; see the migration that
    // added deleted_at. Only a super admin restores or purges one.
    use HasFactory, SoftDeletes;

    protected $keyType = 'string';
    public $incrementing = false;

    /**
     * The console's own assistant, created by a migration. It belongs to the
     * platform rather than a workspace, cannot be deleted, and is shown as the
     * chat widget to super admins inside the console. is_platform is left out
     * of $fillable on purpose: no form can make a bot into this one.
     */
    public const CONSOLE_ID = 'bot_console_assistant';

    /**
     * An unrelated top hit scores about 0.0164 from one retrieval branch, and
     * only reaches about 0.033 when both branches agree. A floor below 0.0164
     * therefore admits passages about the wrong subject on every question, and
     * leaves the knowledge base looking occupied so the web fallback never
     * runs. 0.02 sits clearly between the two levels.
     */
    protected $attributes = [
        'retrieval_min_score' => 0.02,
        // A reranker's score is a relevance judgement from 0 to 1, and an
        // unrelated passage sits far below a tenth. Read only when one is set.
        'rerank_min_score' => 0.1,
        // Where nomic-embed-text separated passages that answered from ones
        // that did not. See the migration that added it.
        'retrieval_min_similarity' => 0.65,
        // The database defaults, here too so a bot not yet reloaded reads them.
        'combine_sources' => true,
        'intent_enabled' => true,
        'retrieval_keyword_weight' => 1.0,
        'query_expansion' => 'off',
        'context_neighbours' => 0,
        'cache_enabled' => false,
        'cache_min_similarity' => 0.95,
        'cache_ttl_hours' => 24,
        'grounding_check' => false,
        'web_search_mode' => 'platform',
        'voice_output' => false,
        'voice_autoplay' => false,
        'voice_gender' => 'female',
        'voice_language' => 'auto',
        'voice_input' => false,
        'voice_engine' => 'default',
    ];

    protected $fillable = [
        'id',
        'system_id',
        'name',
        'system_prompt',
        'provider_id',
        'model_name',
        'temperature',
        'max_tokens',
        'widget_title',
        'widget_greeting',
        'widget_primary_color',
        'widget_header_color',
        'widget_header_text_color',
        'widget_header_image_url',
        'widget_header_image_opacity',
        'widget_background_color',
        'widget_background_image_url',
        'widget_background_image_opacity',
        'widget_position',
        // The welcome screen before a chat, and the picture beside it.
        // Blocks are cleaned by App\Support\WelcomeBlocks before they get here.
        'welcome_enabled',
        'welcome_layout',
        'welcome_start_label',
        'welcome_blocks',
        'widget_character_url',
        'launcher_icon_url',
        'launcher_shape',
        'launcher_size',
        'close_icon_url',
        'close_shape',
        'close_size',
        'bot_avatar_url',
        'avatar_shape',
        'is_active',
        'offline_mode',
        'offline_message',
        'offline_subtitle',
        'offline_hours',
        'offline_style',
        'offline_icon_url',
        'offline_launcher_shape',
        'offline_close_icon_url',
        'offline_close_shape',
        'retrieval_enabled',
        'retrieval_mode',
        'retrieval_top_k',
        'retrieval_candidates',
        'retrieval_min_score',
        'rerank_min_score',
        'retrieval_min_similarity',
        'retrieval_fallback',
        'web_search_enabled',
        'web_search_max_results',
        'web_search_country',
        'db_query_enabled',
        'db_max_rows',
        'db_query_timeout',
        'source_order',
        'combine_sources',
        'intent_enabled',
        'guard_enabled',
        'guard_refusal',
        'guard_topics',
        // A bot's own guardrail. guard_exemptions is set only by a super
        // admin, explicitly, so it is not mass-assignable.
        'guard_custom_enabled',
        'guard_output_rules',
        'guard_output_refusal',
        'top_p',
        'top_k_sampling',
        'presence_penalty',
        'frequency_penalty',
        'thinking_level',
        'retrieval_keyword_weight',
        'query_expansion',
        'context_neighbours',
        'cache_enabled',
        'cache_min_similarity',
        'cache_ttl_hours',
        'grounding_check',
        'web_search_mode',
        'web_search_key_id',
        'agentic_enabled',
        'agentic_max_calls',
        'builtin_tools',
        'file_settings',
        'voice_output',
        'voice_autoplay',
        'voice_gender',
        'voice_language',
        'voice_input',
        'voice_engine',
    ];

    protected function casts(): array
    {
        return [
            'temperature' => 'float',
            'max_tokens' => 'integer',
            'launcher_size' => 'integer',
            'close_size' => 'integer',
            'is_active' => 'boolean',
            'offline_style' => 'array',
            'is_platform' => 'boolean',
            'retrieval_enabled' => 'boolean',
            'db_query_enabled' => 'boolean',
            'intent_enabled' => 'boolean',
            'combine_sources' => 'boolean',
            'guard_enabled' => 'boolean',
            'guard_custom_enabled' => 'boolean',
            'welcome_enabled' => 'boolean',
            'welcome_blocks' => 'array',
            'guard_exemptions' => 'array',
            'db_max_rows' => 'integer',
            'db_query_timeout' => 'integer',
            'retrieval_top_k' => 'integer',
            'retrieval_candidates' => 'integer',
            'retrieval_min_score' => 'float',
            'rerank_min_score' => 'float',
            'retrieval_min_similarity' => 'float',
            'top_p' => 'float',
            'top_k_sampling' => 'integer',
            'presence_penalty' => 'float',
            'frequency_penalty' => 'float',
            'retrieval_keyword_weight' => 'float',
            'context_neighbours' => 'integer',
            'cache_enabled' => 'boolean',
            'cache_min_similarity' => 'float',
            'cache_ttl_hours' => 'integer',
            'grounding_check' => 'boolean',
            'agentic_enabled' => 'boolean',
            'agentic_max_calls' => 'integer',
            'builtin_tools' => 'array',
            'file_settings' => 'array',
            'voice_output' => 'boolean',
            'voice_autoplay' => 'boolean',
            'voice_input' => 'boolean',
        ];
    }

    /**
     * The bots this user may see. A deleted bot is described to everyone as
     * deleted for good, and only a super admin, who can restore it, still
     * finds it, with its conversations and analytics.
     */
    /** The console assistant, or null if its row has been removed by hand. */
    public static function console(): ?self
    {
        return static::query()->find(self::CONSOLE_ID);
    }

    public function scopeVisibleTo($query, User $user)
    {
        return $user->isSuperAdmin() ? $query->withTrashed() : $query;
    }

    public function system(): BelongsTo
    {
        return $this->belongsTo(System::class, 'system_id');
    }

    /**
     * The endpoint this bot talks to. A link rather than a copy, so an
     * operator who moves machines edits one provider instead of every bot.
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'provider_id');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(ChatConversation::class, 'bot_id');
    }

    public function collections(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(KbCollection::class, 'bot_kb_collection', 'bot_id', 'collection_id');
    }

    /** Answers this bot may give again; see api-engine/answer_cache.py. */
    public function cachedAnswers(): HasMany
    {
        return $this->hasMany(AnswerCache::class, 'bot_id');
    }

    /** The workspace key this bot searches the web with, when it uses its own. */
    public function webSearchKey(): BelongsTo
    {
        return $this->belongsTo(WebSearchKey::class, 'web_search_key_id');
    }

    /** Tools C⁴ carries itself, by name, with what each does. */
    /**
     * What a person may attach, and what the bot may hand back. The engine has
     * the same lists in files/settings.py; keep them in step.
     */
    public const FILE_IN_TYPES = ['pdf', 'docx', 'xlsx', 'csv', 'pptx', 'txt', 'md', 'png', 'jpg', 'webp'];
    public const FILE_OUT_FORMATS = ['txt', 'md', 'csv', 'docx', 'xlsx', 'pdf'];

    /** Files settings as the Behaviour page shows them: off, with the engine's defaults. */
    public const FILE_DEFAULTS = [
        'in_enabled' => false,
        'in_types' => self::FILE_IN_TYPES,
        'max_mb' => 10,
        'per_message' => 3,
        'daily' => 20,
        'out_enabled' => false,
        'out_formats' => self::FILE_OUT_FORMATS,
        'out_mode' => 'on_request',
        'visuals' => false,
        'retention_days' => 30,
    ];

    public function fileSettings(): array
    {
        return array_merge(self::FILE_DEFAULTS, is_array($this->file_settings) ? $this->file_settings : []);
    }

    public const BUILTIN_TOOLS = [
        'current_datetime' => "Today's date and the time in Malaysia.",
        'request_human' => 'Ask staff to follow up; the conversation is marked "Needs a person".',
    ];

    /** Names the engine uses for its own tools; no connector operation may take one. */
    public const RESERVED_TOOL_NAMES = ['load_skill', 'ask_visitor', 'current_datetime', 'request_human'];

    /** The skills this bot may load when it is agentic. */
    public function skills(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'bot_skills', 'bot_id', 'skill_id');
    }

    /** The connector operations this bot may call when it is agentic. */
    public function tools(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(ConnectorTool::class, 'bot_connector_tools', 'bot_id', 'connector_tool_id');
    }

    public function dbConnections(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(DbConnection::class, 'bot_db_connection', 'bot_id', 'connection_id');
    }
}
