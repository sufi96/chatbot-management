<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\BotProfileController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ConnectorController;
use App\Http\Controllers\McpKeyController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\WebSearchKeyController;
use App\Http\Controllers\ExplainabilityController;
use App\Http\Controllers\LogController;
use App\Http\Controllers\KnowledgeBaseController;
use App\Http\Controllers\BotBrainController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AdminSettingsController;
use App\Http\Controllers\AdminBotController;
use App\Http\Controllers\AiProviderController;
use App\Http\Controllers\AdminProviderController;
use App\Http\Controllers\DbConnectionController;
use App\Http\Controllers\DbPlaygroundController;
use App\Http\Controllers\DbSchemaController;

// Authentication Routes
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Authenticated Application Routes with System Context RBAC
Route::middleware(['auth', 'system.access'])->group(function () {
    // Dashboard
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    // System Switcher
    Route::post('/systems/switch', [SystemController::class, 'switch'])->name('systems.switch');

    // Systems Management
    Route::get('/systems', [SystemController::class, 'index'])->name('systems.index');
    Route::post('/systems', [SystemController::class, 'store'])->name('systems.store');
    Route::put('/systems/{id}', [SystemController::class, 'update'])->name('systems.update');
    Route::delete('/systems/{id}', [SystemController::class, 'destroy'])->name('systems.destroy');

    // System User Assignments (Super Admin)
    Route::get('/systems/{id}/users', [SystemController::class, 'users'])->name('systems.users');
    Route::post('/systems/{id}/users', [SystemController::class, 'assignUser'])->name('systems.users.assign');
    Route::put('/systems/{id}/users/{userId}', [SystemController::class, 'updateUserRole'])->name('systems.users.update');
    Route::delete('/systems/{id}/users/{userId}', [SystemController::class, 'removeUser'])->name('systems.users.remove');

    // Bot Profiles
    Route::get('/bots', [BotProfileController::class, 'index'])->name('bots.index');
    Route::get('/bots/create', [BotProfileController::class, 'create'])->name('bots.create');
    Route::post('/bots', [BotProfileController::class, 'store'])->name('bots.store');
    Route::get('/bots/{id}/edit', [BotProfileController::class, 'edit'])->name('bots.edit');
    Route::put('/bots/{id}', [BotProfileController::class, 'update'])->name('bots.update');
    Route::post('/bots/{id}/welcome-image', [BotProfileController::class, 'welcomeImage'])->name('bots.welcome-image');
    Route::delete('/bots/{id}', [BotProfileController::class, 'destroy'])->name('bots.destroy');
    // A bot's settings after Appearance, a tab each: see BotBrainController::TAB_NAMES.
    // The Connectors tab was called Agents at first.
    Route::get('/bots/{id}/settings/agents', fn (string $id) => redirect()->route('bots.settings', [$id, 'connectors']));
    Route::get('/bots/{id}/settings/{section}', [BotBrainController::class, 'edit'])
        ->whereIn('section', array_keys(BotBrainController::TAB_NAMES))->name('bots.settings');
    Route::get('/bots/{id}/brain', [BotBrainController::class, 'behaviour'])->name('bots.brain');
    Route::put('/bots/{id}/brain', [BotBrainController::class, 'update'])->name('bots.brain.update');
    Route::delete('/bots/{id}/brain/cache', [BotBrainController::class, 'clearCache'])->name('bots.brain.cache.clear');
    Route::post('/bots/{id}/brain/voice-preview', [BotBrainController::class, 'voicePreview'])->name('bots.brain.voice-preview');
    Route::get('/bots/{id}/embed', [BotProfileController::class, 'embed'])->name('bots.embed');

    // Knowledge base
    Route::get('/knowledge', [KnowledgeBaseController::class, 'index'])->name('kb.index');
    Route::post('/knowledge', [KnowledgeBaseController::class, 'store'])->name('kb.store');
    // Distinct path, so it cannot be mistaken for /knowledge/{id}
    Route::get('/knowledge-playground', [KnowledgeBaseController::class, 'playground'])->name('kb.playground');
    Route::post('/knowledge-playground', [KnowledgeBaseController::class, 'runPlayground'])->name('kb.playground.run');
    Route::get('/knowledge/{id}', [KnowledgeBaseController::class, 'show'])->name('kb.show');
    Route::delete('/knowledge/{id}', [KnowledgeBaseController::class, 'destroy'])->name('kb.destroy');
    Route::post('/knowledge/{id}/sources', [KnowledgeBaseController::class, 'storeSource'])->name('kb.sources.store');
    Route::post('/knowledge/{id}/upload', [KnowledgeBaseController::class, 'uploadSource'])->name('kb.sources.upload');
    Route::get('/knowledge/sources/{sourceId}', [KnowledgeBaseController::class, 'showSource'])->name('kb.sources.show');
    Route::put('/knowledge/sources/{sourceId}', [KnowledgeBaseController::class, 'updateSource'])->name('kb.sources.update');
    Route::get('/knowledge/sources/{sourceId}/download', [KnowledgeBaseController::class, 'downloadSource'])->name('kb.sources.download');
    Route::post('/knowledge/sources/{sourceId}/reindex', [KnowledgeBaseController::class, 'reindexSource'])->name('kb.sources.reindex');
    Route::delete('/knowledge/sources/{sourceId}', [KnowledgeBaseController::class, 'destroySource'])->name('kb.sources.destroy');

    // AI providers. Managed from inside the bot form, so every action
    // answers JSON and nothing here renders a page of its own.
    Route::post('/providers', [AiProviderController::class, 'store'])->name('providers.store');
    // Named by provider id, so a key never travels through the browser.
    Route::post('/providers/models', [AiProviderController::class, 'models'])->name('providers.models');
    Route::post('/providers/test', [AiProviderController::class, 'test'])->name('providers.test');
    Route::put('/providers/{id}', [AiProviderController::class, 'update'])->name('providers.update');
    Route::delete('/providers/{id}', [AiProviderController::class, 'destroy'])->name('providers.destroy');
    // A workspace's own web search keys, from the Behaviour tab's modal.
    Route::post('/web-search-keys', [WebSearchKeyController::class, 'store'])->name('web-search-keys.store');
    Route::post('/web-search-keys/test', [WebSearchKeyController::class, 'test'])->name('web-search-keys.test');
    Route::put('/web-search-keys/{id}', [WebSearchKeyController::class, 'update'])->name('web-search-keys.update');
    Route::delete('/web-search-keys/{id}', [WebSearchKeyController::class, 'destroy'])->name('web-search-keys.destroy');

    // Connectors: outside APIs and the operations bots may call.
    Route::get('/connectors', [ConnectorController::class, 'index'])->name('connectors.index');
    Route::post('/connectors', [ConnectorController::class, 'store'])->name('connectors.store');
    Route::post('/connectors/test', [ConnectorController::class, 'test'])->name('connectors.test');
    Route::put('/connectors/{id}', [ConnectorController::class, 'update'])->name('connectors.update');
    Route::delete('/connectors/{id}', [ConnectorController::class, 'destroy'])->name('connectors.destroy');
    Route::post('/connectors/{id}/import', [ConnectorController::class, 'import'])->name('connectors.import');
    Route::put('/connector-tools/{id}', [ConnectorController::class, 'updateTool'])->name('connector-tools.update');
    // Keys for other AI tools to use this workspace's bots over MCP.
    Route::post('/mcp-keys', [McpKeyController::class, 'store'])->name('mcp-keys.store');
    Route::delete('/mcp-keys/{id}', [McpKeyController::class, 'destroy'])->name('mcp-keys.destroy');

    // Skills: packaged know-how agentic bots load when a request matches.
    Route::get('/skills', [SkillController::class, 'index'])->name('skills.index');
    Route::post('/skills', [SkillController::class, 'store'])->name('skills.store');
    Route::post('/skills/draft', [SkillController::class, 'draft'])->name('skills.draft');
    Route::post('/skills/upload', [SkillController::class, 'upload'])->name('skills.upload');
    Route::put('/skills/{id}', [SkillController::class, 'update'])->name('skills.update');
    Route::delete('/skills/{id}', [SkillController::class, 'destroy'])->name('skills.destroy');
    Route::put('/skills/{id}/mode', [SkillController::class, 'mode'])->name('skills.mode');
    Route::post('/skills/{id}/copy', [SkillController::class, 'copy'])->name('skills.copy');
    Route::get('/skills/{id}/download', [SkillController::class, 'download'])->name('skills.download');

    // Database connections
    // Distinct path, so it cannot be mistaken for /databases/{id}
    Route::get('/database-playground', [DbPlaygroundController::class, 'show'])->name('databases.playground');
    Route::post('/database-playground', [DbPlaygroundController::class, 'run'])->name('databases.playground.run');
    Route::get('/databases', [DbConnectionController::class, 'index'])->name('databases.index');
    Route::post('/databases', [DbConnectionController::class, 'store'])->name('databases.store');
    // Ahead of the {id} routes, and on a path they cannot match, so testing an
    // unsaved form is never read as testing a connection called "test".
    Route::post('/databases/test-draft', [DbConnectionController::class, 'testDraft'])->name('databases.test-draft');
    Route::put('/databases/{id}', [DbConnectionController::class, 'update'])->name('databases.update');
    Route::delete('/databases/{id}', [DbConnectionController::class, 'destroy'])->name('databases.destroy');
    Route::post('/databases/{id}/test', [DbConnectionController::class, 'test'])->name('databases.test');
    Route::post('/databases/{id}/toggle', [DbConnectionController::class, 'toggle'])->name('databases.toggle');

    // Schema editor. Table and column ids are integers, so they get their own
    // path prefixes rather than nesting under /databases/{id}, where a numeric
    // id could be read as a connection.
    Route::get('/databases/{id}/schema', [DbSchemaController::class, 'show'])->name('databases.schema');
    Route::post('/databases/{id}/introspect', [DbSchemaController::class, 'introspect'])->name('databases.introspect');
    Route::post('/databases/{id}/tables', [DbSchemaController::class, 'storeTable'])->name('databases.tables.store');
    Route::post('/databases/{id}/tables/readable', [DbSchemaController::class, 'bulkSetReadable'])->name('databases.tables.readable');
    Route::put('/database-tables/{tableId}', [DbSchemaController::class, 'updateTable'])->name('databases.tables.update');
    Route::delete('/database-tables/{tableId}', [DbSchemaController::class, 'destroyTable'])->name('databases.tables.destroy');
    Route::post('/database-tables/{tableId}/columns', [DbSchemaController::class, 'storeColumn'])->name('databases.columns.store');
    Route::put('/database-columns/{columnId}', [DbSchemaController::class, 'updateColumn'])->name('databases.columns.update');
    Route::delete('/database-columns/{columnId}', [DbSchemaController::class, 'destroyColumn'])->name('databases.columns.destroy');

    // Analytics across the bots of every workspace the user can open
    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');

    // Conversation Logs & Transcripts
    Route::get('/logs', [LogController::class, 'index'])->name('logs.index');
    Route::get('/logs/{id}/transcript', [LogController::class, 'transcript'])->name('logs.transcript');
    Route::get('/logs/files/{id}', [LogController::class, 'file'])->name('logs.file');

    // Global User Management (Super Admin)
    Route::middleware('super_admin')->group(function () {
        // Explainability: why answers said what they said, across every bot.
        Route::get('/admin/explainability', [ExplainabilityController::class, 'index'])->name('admin.explainability');
        Route::post('/logs/messages/{id}/influence', [LogController::class, 'influence'])->name('logs.influence');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{id}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{id}', [UserController::class, 'destroy'])->name('users.destroy');

        // Platform-wide settings, one page per category. The POST routes
        // below share the prefix, which is safe because this one answers GET
        // only, and only for a known category.
        Route::get('/admin/settings/{section?}', [AdminSettingsController::class, 'edit'])
            ->whereIn('section', array_keys(AdminSettingsController::SECTIONS))
            ->name('admin.settings');
        Route::put('/admin/settings', [AdminSettingsController::class, 'update'])->name('admin.settings.update');
        Route::post('/admin/settings/voice-test', [AdminSettingsController::class, 'voiceTest'])->name('admin.settings.voice-test');
        Route::post('/admin/settings/speech-server', [AdminSettingsController::class, 'speechServer'])->name('admin.settings.speech-server');
        Route::post('/admin/settings/test', [AdminSettingsController::class, 'test'])->name('admin.settings.test');
        Route::post('/admin/settings/models', [AdminSettingsController::class, 'models'])->name('admin.settings.models');
        Route::post('/admin/settings/reindex', [AdminSettingsController::class, 'reindex'])->name('admin.settings.reindex');

        // Platform providers: the endpoints model jobs link to. JSON, like the
        // workspace ones, because the modal sits over an unsaved form.
        Route::post('/admin/providers', [AdminProviderController::class, 'store'])->name('admin.providers.store');
        Route::put('/admin/providers/{id}', [AdminProviderController::class, 'update'])->name('admin.providers.update');
        Route::delete('/admin/providers/{id}', [AdminProviderController::class, 'destroy'])->name('admin.providers.destroy');

        // Every bot in every workspace, deleted ones included. Restoring and
        // erasing a deleted bot happen only here.
        Route::get('/admin/bots', [AdminBotController::class, 'index'])->name('admin.bots.index');
        Route::delete('/admin/bots/{id}', [AdminBotController::class, 'destroy'])->name('admin.bots.destroy');
        Route::post('/admin/bots/{id}/restore', [AdminBotController::class, 'restore'])->name('admin.bots.restore');
        Route::delete('/admin/bots/{id}/purge', [AdminBotController::class, 'purge'])->name('admin.bots.purge');
    });
});
