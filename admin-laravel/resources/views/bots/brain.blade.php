@extends('layouts.app')

@section('page-title', $tabName)

@section('content')
<div style="max-width: 1200px;">

    <div class="page-head mb-3">
        <div>
            <a href="{{ route('bots.edit', $bot->id) }}" class="d-inline-flex align-items-center gap-1.5 mb-2" style="font-size: 0.8125rem;">
                <i class="bi bi-arrow-left"></i> {{ $bot->name }}
            </a>
            <h1>{{ $tabName }}</h1>
            <p>{{ [
                'behaviour' => 'How this bot talks: its prompt, model, generation and voice.',
                'brain' => 'What this bot knows: where its answers come from, in what order, and what it may search.',
                'connectors' => 'What this bot can reach: MCP servers and other agents, APIs, its built-in tools and its skills.',
                'files' => 'What this bot can see and hand back: files from visitors, files it makes, and drawn visuals.',
                'safety' => 'What keeps this bot in line: checks on messages and answers, and what it says when it refuses.',
            ][$section] }}</p>
        </div>
    </div>

    @include('bots._tabs')

    <form action="{{ route('bots.brain.update', $bot->id) }}" method="POST" id="brainForm">
        @csrf
        @method('PUT')
        {{-- Which tab this is: the save changes only this tab's settings. --}}
        <input type="hidden" name="section" value="{{ $section }}">
        {{-- The Brain tab's source rows. Here, ahead of every one-line php directive in
             this file: Blade reads a php block after one of those as part of it. --}}
        @php
                    $sourceLabels = [
                        'documents' => ['Knowledge base', 'The written material attached below.', $bot->retrieval_enabled],
                        'database' => ['Database', 'Live records from a connected database.', $bot->db_query_enabled],
                        'tools' => ['Connected systems', 'Operations on the workspace\'s connectors, chosen on the Connectors tab.', $bot->agentic_enabled],
                        'web' => ['Web search', 'A public search of the open internet.', $bot->web_search_enabled],
                    ];
                @endphp

        {{-- One tab's cards. Two columns on a wide screen where a tab has
             more than one card; a tab with one card keeps it readable. --}}
        <div class="row g-3">
            @if($section === 'behaviour')
            <div class="col-12 col-xl-6">

                <div class="card mb-3">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-system-prompt"
                            aria-expanded="true" aria-controls="bcard-system-prompt">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-chat-left-text"></i> System prompt</span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-system-prompt" data-card-collapse="system-prompt">
                    <div class="p-3">
                        <div class="d-flex align-items-center gap-1.5 mb-2 flex-wrap">
                            <span class="text-muted" style="font-size: 0.75rem;">Start from</span>
                            <button type="button" onclick="setPromptPreset('support')" class="btn btn-sm btn-outline-secondary">Support</button>
                            <button type="button" onclick="setPromptPreset('sales')" class="btn btn-sm btn-outline-secondary">Sales</button>
                            <button type="button" onclick="setPromptPreset('technical')" class="btn btn-sm btn-outline-secondary">Technical</button>
                            <x-info-tip text="Sent ahead of every conversation. Retrieved material is appended to it automatically." label="About the system prompt" />
                        </div>

                        <label for="system_prompt" class="visually-hidden">System prompt</label>
                        <textarea name="system_prompt" id="system_prompt" rows="8" class="form-control font-monospace">{{ old('system_prompt', $bot->system_prompt) }}</textarea>
                    </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-voice"
                            aria-expanded="false" aria-controls="bcard-voice">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-soundwave"></i> Voice</span>
                        <span class="d-flex align-items-center gap-2">
                            @php($botEngine = old('voice_engine', $bot->voice_engine ?: 'default'))
                            @php($effectiveEngine = $botEngine === 'default' ? ($speechEngine ?: 'browser') : $botEngine)
                            <span class="text-muted" style="font-size: 0.75rem;" id="voice_engine_badge">
                            {{ ['server' => 'Speech server', 'azure' => 'Azure Speech'][$effectiveEngine] ?? "Visitor's browser" }}
                        </span>
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-voice" data-card-collapse="voice">
                    <div class="p-3">
                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-1">
                            <input class="form-check-input" type="checkbox" role="switch" name="voice_output" value="1"
                                   id="voice_output" {{ old('voice_output', $bot->voice_output) ? 'checked' : '' }}>
                            <label class="form-check-label" for="voice_output">Read answers aloud</label>
                            <x-info-tip text="A speaker on every answer, and a voice menu in the chat header where visitors pick English or Malay, female or male." />
                        </div>

                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-1 ms-4">
                            <input class="form-check-input" type="checkbox" role="switch" name="voice_autoplay" value="1"
                                   id="voice_autoplay" {{ old('voice_autoplay', $bot->voice_autoplay) ? 'checked' : '' }}>
                            <label class="form-check-label" for="voice_autoplay">Start with every answer read as it arrives</label>
                            <x-info-tip text="A visitor can turn it off in the voice menu. Browsers allow sound only after the visitor has clicked, and sending a message counts." />
                        </div>
                        <div class="mb-3"></div>

                        @php($voiceGender = old('voice_gender', $bot->voice_gender ?: 'female'))
                        @php($voiceLanguage = old('voice_language', $bot->voice_language ?: 'auto'))
                        <div class="row g-3 mb-3">
                            <div class="col-6">
                                <label for="voice_language" class="form-label">Starting language</label>
                                <select name="voice_language" id="voice_language" class="form-select form-select-sm">
                                    <option value="auto" @selected($voiceLanguage === 'auto')>Follow each answer</option>
                                    <option value="en" @selected($voiceLanguage === 'en')>English</option>
                                    <option value="ms" @selected($voiceLanguage === 'ms')>Malay</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <label for="voice_gender" class="form-label">Starting voice</label>
                                <select name="voice_gender" id="voice_gender" class="form-select form-select-sm">
                                    <option value="female" @selected($voiceGender === 'female')>Female</option>
                                    <option value="male" @selected($voiceGender === 'male')>Male</option>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="voice_engine" class="form-label">Speaks with</label>
                            <x-info-tip text="The speech server and Azure, and which voice each of the four is, are set for the whole install by a super admin under Voice in admin settings. This bot only chooses which of them speaks." />
                            @if(auth()->user()->isSuperAdmin())
                                <a href="{{ route('admin.settings', 'voice') }}" class="ms-2" style="font-size: 0.75rem;">Voice settings</a>
                            @endif
                            <select name="voice_engine" id="voice_engine" class="form-select form-select-sm"
                                    data-install-engine="{{ $speechEngine ?: 'browser' }}">
                                @foreach($voiceEngines as $value => $label)
                                    <option value="{{ $value }}" @selected($botEngine === $value)>{{ $label }}</option>
                                @endforeach
                                @unless(array_key_exists($botEngine, $voiceEngines))
                                    <option value="{{ $botEngine }}" selected>{{ ucfirst($botEngine) }} (no longer set up)</option>
                                @endunless
                            </select>
                            @error('voice_engine')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            <div class="form-text" id="voice_engine_hint"></div>
                        </div>

                        <div class="mb-3" id="voicePreview"
                             data-engine="{{ $effectiveEngine }}"
                             data-url="{{ route('bots.brain.voice-preview', $bot->id) }}">
                            <label for="voice_preview_text" class="form-label">Hear it</label>
                            <textarea id="voice_preview_text" rows="2" maxlength="300" class="form-control form-control-sm"
                                      placeholder="Type anything, in English or Malay, and press Play.">Hello! Selamat datang. How can I help you today?</textarea>
                            <div class="d-flex align-items-center gap-2 mt-2">
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="voice_preview_play">
                                    <i class="bi bi-play-fill"></i> Play
                                </button>
                                <span class="small text-muted" id="voice_preview_status" aria-live="polite">
                                    Uses the starting language and voice above.
                                </span>
                            </div>
                        </div>

                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-1 pt-3" style="border-top: 1px solid var(--border);">
                            <input class="form-check-input" type="checkbox" role="switch" name="voice_input" value="1"
                                   id="voice_input" {{ old('voice_input', $bot->voice_input) ? 'checked' : '' }}>
                            <label class="form-check-label" for="voice_input">Let visitors speak their questions</label>
                            @php($voiceInputTip = 'A microphone beside the message box. What is heard is sent as if it were typed, through the same checks. ' . ($listenEngine === 'server' ? 'Heard by the transcription server.' : "Heard by the visitor's browser; best in Chrome and Edge."))
                            <x-info-tip :text="$voiceInputTip" />
                        </div>
                    </div>
                    </div>
                </div>

            </div>
            <div class="col-12 col-xl-6">

                @include('bots._model-endpoint')

                <div class="card mb-3">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-generation"
                            aria-expanded="true" aria-controls="bcard-generation">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-sliders"></i> Generation</span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-generation" data-card-collapse="generation">
                    <div class="p-3">
                        {{-- Thinking first: it changes speed and length more than any
                             sampling setting below. One short line per level. One-line
                             php directives, since Blade misreads a block form in a file
                             that already uses the one-line form. --}}
                        @php($thinking = old('thinking_level', $bot->thinking_level ?: 'off'))
                        @php($thinkingHints = ['off' => 'Answers straight away. Fastest.', 'low' => 'Thinks briefly first.', 'medium' => 'Thinks through harder questions.', 'high' => 'Thinks longest. Slowest, most careful.'])
                        <div class="mb-3">
                            <div class="form-label" id="thinkingLabel">Thinking level <x-info-tip text="Thinking shows folded above each answer. Some providers treat Low, Medium and High alike." /></div>
                            <div class="segmented" role="radiogroup" aria-labelledby="thinkingLabel">
                                    <input type="radio" class="visually-hidden" name="thinking_level" id="thinking_off" value="off"
                                           data-hint="Answers straight away. Fastest." @checked($thinking === 'off')>
                                    <label for="thinking_off" class="segmented-opt"><i class="bi bi-lightning-charge"></i> Off</label>
                                    <input type="radio" class="visually-hidden" name="thinking_level" id="thinking_low" value="low"
                                           data-hint="Thinks briefly first." @checked($thinking === 'low')>
                                    <label for="thinking_low" class="segmented-opt"><i class="bi bi-lightbulb"></i> Low</label>
                                    <input type="radio" class="visually-hidden" name="thinking_level" id="thinking_medium" value="medium"
                                           data-hint="Thinks through harder questions." @checked($thinking === 'medium')>
                                    <label for="thinking_medium" class="segmented-opt"><i class="bi bi-lightbulb-fill"></i> Medium</label>
                                    <input type="radio" class="visually-hidden" name="thinking_level" id="thinking_high" value="high"
                                           data-hint="Thinks longest. Slowest, most careful." @checked($thinking === 'high')>
                                    <label for="thinking_high" class="segmented-opt"><i class="bi bi-stars"></i> High</label>
                            </div>
                            <div class="form-text help-keep" id="thinkingHint">{{ $thinkingHints[$thinking] ?? $thinkingHints['off'] }}</div>
                        </div>

                        <div class="row g-3 pt-1 mt-2" style="border-top: 1px solid var(--border);">
                            <div class="col-12 col-sm-6">
                                {{-- 0 to 1, the range where a change is felt. A value saved
                                     above 1 before the cap shows at 1 and saves as 1. --}}
                                @include('bots._slider', [
                                    'name' => 'temperature', 'label' => 'Temperature',
                                    'min' => 0, 'max' => 1, 'step' => 0.05,
                                    'value' => old('temperature', $bot->temperature ?? 0.7),
                                    'ends' => ['Predictable', 'Creative'],
                                ])
                            </div>
                            <div class="col-12 col-sm-6">
                                <label for="max_tokens" class="form-label slider-label"><span>Max tokens</span></label><x-info-tip text="Ceiling on one reply." />
                                <input type="number" step="64" min="64" max="8192" name="max_tokens" id="max_tokens"
                                       class="form-control form-control-sm font-monospace" style="max-width: 140px;"
                                       value="{{ old('max_tokens', $bot->max_tokens ?? 1024) }}">
                            </div>
                            <div class="col-12 col-sm-6">
                                @include('bots._slider', [
                                    'name' => 'top_p', 'label' => 'Top p',
                                    'min' => 0, 'max' => 1, 'step' => 0.05,
                                    'value' => old('top_p', $bot->top_p ?? 1),
                                    'ends' => ['Focused', 'Varied'],
                                ])
                            </div>
                            <div class="col-12 col-sm-6">
                                <label for="top_k_sampling" class="form-label slider-label">
                                    <span>Top k</span>
                                    <span class="text-faint" style="font-size: 0.75rem;">optional</span>
                                </label><x-info-tip text="Blank leaves it to the model." />
                                <input type="number" min="1" max="200" name="top_k_sampling" id="top_k_sampling"
                                       class="form-control form-control-sm font-monospace" style="max-width: 140px;"
                                       value="{{ old('top_k_sampling', $bot->top_k_sampling) }}" placeholder="Auto">
                            </div>
                            <div class="col-12 col-sm-6">
                                @include('bots._slider', [
                                    'name' => 'presence_penalty', 'label' => 'Presence penalty',
                                    'min' => -2, 'max' => 2, 'step' => 0.1, 'decimals' => 1,
                                    'value' => old('presence_penalty', $bot->presence_penalty ?? 0),
                                    'ends' => ['Stay on topic', 'New topics'],
                                ])
                            </div>
                            <div class="col-12 col-sm-6">
                                @include('bots._slider', [
                                    'name' => 'frequency_penalty', 'label' => 'Frequency penalty',
                                    'min' => -2, 'max' => 2, 'step' => 0.1, 'decimals' => 1,
                                    'value' => old('frequency_penalty', $bot->frequency_penalty ?? 0),
                                    'ends' => ['Allow repeats', 'Avoid repeats'],
                                ])
                            </div>
                        </div>
                    </div>
                    </div>
                </div>

            </div>
            @elseif($section === 'brain')
            <div class="col-12 col-xl-6">


                <div class="card mb-3">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-sources"
                            aria-expanded="false" aria-controls="bcard-sources">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-signpost-2"></i> Answer sources</span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-sources" data-card-collapse="sources">
                    <div class="p-3">
                        @php($combine = (bool) old('combine_sources', $bot->combine_sources))
                        <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
                            <div class="segmented" role="radiogroup" aria-label="Answer sources">
                                <input type="radio" class="visually-hidden" name="combine_sources" value="1"
                                       id="combine_sources_on" {{ $combine ? 'checked' : '' }}>
                                <label for="combine_sources_on" class="segmented-opt"><i class="bi bi-intersect"></i> Combined</label>
                                <input type="radio" class="visually-hidden" name="combine_sources" value="0"
                                       id="combine_sources_off" {{ $combine ? '' : 'checked' }}>
                                <label for="combine_sources_off" class="segmented-opt"><i class="bi bi-sort-numeric-down"></i> Source order</label>
                            </div>
                            <x-info-tip label="About answer sources" text="Combined: the knowledge base and database are asked together and the answer draws on both, so “is my order still inside the return window?” gets the policy and the order. Web search is asked only when both have nothing. Every question runs a database query, and each source gets half the context budget. Source order: each question goes to the sources in turn, and the first with something to say answers it. Cheaper and faster, but a question needing two sources gets one. A source that is switched off is passed over." />
                        </div>

                        {{-- Shown only in Source order mode; still submitted either way, so switching back keeps it. --}}
                        <div id="sourceOrderList" class="{{ $combine ? 'd-none' : '' }}">
                        <input type="hidden" name="source_order" id="source_order"
                               value="{{ old('source_order', $bot->source_order) }}">

                        <ol class="source-order list-unstyled mb-0" id="sourceOrder">
                            @foreach(\App\Support\SourceOrder::toList(old('source_order', $bot->source_order)) as $token)
                                @php([$label, $blurb, $on] = $sourceLabels[$token])
                                <li class="source-order-row d-flex align-items-center gap-2" data-token="{{ $token }}">
                                    <span class="source-order-rank figure-mono"></span>
                                    <span class="flex-grow-1">
                                        <span class="fw-semibold">{{ $label }}</span>
                                        @unless($on)
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">switched off</span>
                                        @endunless
                                        <br>
                                        <span class="text-muted" style="font-size: 0.75rem;">{{ $blurb }}</span>
                                    </span>
                                    <span class="btn-group btn-group-sm">
                                        <button type="button" class="btn btn-outline-secondary" data-move="up"
                                                aria-label="Move {{ $label }} earlier">
                                            <i class="bi bi-arrow-up"></i>
                                        </button>
                                        <button type="button" class="btn btn-outline-secondary" data-move="down"
                                                aria-label="Move {{ $label }} later">
                                            <i class="bi bi-arrow-down"></i>
                                        </button>
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                        </div>

                        {{-- With the order rather than inside one source: it changes
                             what every source is asked. --}}
                        <div class="mt-3 pt-3" style="border-top: 1px solid var(--border);">
                            <div class="form-check form-switch d-flex align-items-center gap-2 mb-1">
                                <input class="form-check-input" type="checkbox" role="switch" name="intent_enabled" value="1"
                                       id="intent_enabled" {{ old('intent_enabled', $bot->intent_enabled) ? 'checked' : '' }}>
                                <label class="form-check-label" for="intent_enabled">Understand follow-up questions</label>
                                <x-info-tip text="Reads each question with the conversation before it, so “and the warranty?” is searched as the whole question, and small talk is answered without searching. Adds one model call to every question; which model is set in admin settings." />
                            </div>
                        </div>

                        {{-- This governs the end of the cascade, not the knowledge
                             base alone, so it belongs with the order rather than
                             inside one source's settings. --}}
                        <div class="mt-3 pt-3" style="border-top: 1px solid var(--border); max-width: 380px;">
                            <label for="retrieval_fallback" class="form-label">When no source has an answer</label>
                            <x-info-tip text="A greeting is never treated as a question, so it is answered whatever this says." />
                            <select name="retrieval_fallback" id="retrieval_fallback" class="form-select">
                                <option value="say_unknown" {{ old('retrieval_fallback', $bot->retrieval_fallback) === 'say_unknown' ? 'selected' : '' }}>Say the answer is not available</option>
                                <option value="answer_anyway" {{ old('retrieval_fallback', $bot->retrieval_fallback) === 'answer_anyway' ? 'selected' : '' }}>Answer from general knowledge</option>
                            </select>
                        </div>
                    </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-web-search"
                            aria-expanded="false" aria-controls="bcard-web-search">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-globe2"></i> Web search</span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-web-search" data-card-collapse="web-search">
                    <div class="p-3">
                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" name="web_search_enabled" value="1"
                                   id="web_search_enabled" {{ old('web_search_enabled', $bot->web_search_enabled) ? 'checked' : '' }}>
                            <label class="form-check-label" for="web_search_enabled">Search the web</label>
                            <x-info-tip text="Asked only when the knowledge base and database both had nothing when combined, or at its place in the source order otherwise." />
                        </div>
                        <div class="mb-3"></div>

                        {{-- Which search, and on whose account. One-line php
                             directives only, for the reason given at the top. --}}
                        @php($searchMode = old('web_search_mode', $bot->web_search_mode ?: 'platform'))
                        @php($searchKeyId = old('web_search_key_id', $bot->web_search_key_id))
                        @php($platformUsable = $platformLent || auth()->user()->isSuperAdmin() || $bot->is_platform)
                        <div class="mb-3" id="webSearchPicker"
                             data-system-id="{{ $bot->system_id }}"
                             data-can-manage="{{ $canManageKeys ? '1' : '0' }}"
                             data-keys='@json($webSearchKeys)'
                             data-store-url="{{ route('web-search-keys.store') }}"
                             data-test-url="{{ route('web-search-keys.test') }}"
                             data-key-url="{{ url('/web-search-keys') }}">
                            @php($platformName = $platformUsable ? $platformSearch : 'DuckDuckGo')
                            @php($searchTip = "Platform: {$platformName}, set by a super admin in admin settings, on the platform's account. DuckDuckGo: free and needs no key, but rate limited; a way to try the feature, not to rely on. Own key: Tavily returns page text, Brave returns snippets; billed to the workspace's account.")
                            <div class="form-label" id="webSearchModeLabel">Search with
                                <x-info-tip label="About search engines" :text="$searchTip" />
                            </div>
                            <div class="segmented" role="radiogroup" aria-label="Search with">
                                <input type="radio" class="visually-hidden" name="web_search_mode" value="platform"
                                       id="web_search_mode_platform" @checked($searchMode === 'platform')>
                                <label for="web_search_mode_platform" class="segmented-opt"><i class="bi bi-hdd-network"></i> Platform</label>
                                <input type="radio" class="visually-hidden" name="web_search_mode" value="duckduckgo"
                                       id="web_search_mode_duckduckgo" @checked($searchMode === 'duckduckgo')>
                                <label for="web_search_mode_duckduckgo" class="segmented-opt"><i class="bi bi-search"></i> DuckDuckGo</label>
                                <input type="radio" class="visually-hidden" name="web_search_mode" value="own"
                                       id="web_search_mode_own" @checked($searchMode === 'own')>
                                <label for="web_search_mode_own" class="segmented-opt"><i class="bi bi-key"></i> Own key</label>
                            </div>
                            @unless($platformUsable)
                                <div class="form-text help-keep">The platform does not lend its search to workspaces, so Platform is DuckDuckGo.</div>
                            @endunless

                            <div class="d-flex align-items-center gap-2 mt-2" id="webSearchOwn">
                                <select name="web_search_key_id" id="web_search_key_id" aria-label="Web search key"
                                        class="form-select form-select-sm @error('web_search_key_id') is-invalid @enderror" style="max-width: 280px;">
                                    <option value="">Choose a key…</option>
                                    @foreach($webSearchKeys as $key)
                                        <option value="{{ $key['id'] }}" @selected($searchKeyId === $key['id'])>
                                            {{ $key['name'] }} · {{ $key['provider_label'] }} {{ $key['hint'] }}
                                        </option>
                                    @endforeach
                                </select>
                                @if($canManageKeys)
                                    <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" data-key-action="edit" title="Edit the chosen key">
                                        <i class="bi bi-pencil"></i>
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" data-key-action="new">
                                        <i class="bi bi-plus-lg"></i> New key
                                    </button>
                                @endif
                                @unless($canManageKeys)
                                    <x-info-tip text="A system admin of this workspace adds keys." />
                                @endunless
                            </div>
                            @error('web_search_key_id')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                        </div>

                        <div class="row g-3">
                            <div class="col-6">
                                <label for="web_search_max_results" class="form-label">Results used</label>
                                <x-info-tip text="More results cost more and crowd the prompt." />
                                <input type="number" name="web_search_max_results" id="web_search_max_results"
                                       class="form-control font-monospace" min="1" max="10"
                                       value="{{ old('web_search_max_results', $bot->web_search_max_results) }}" required>
                            </div>
                            <div class="col-6">
                                <label for="web_search_country" class="form-label">Favour country</label>
                                <x-info-tip text="Two-letter code. Leave empty for no bias." />
                                <input type="text" name="web_search_country" id="web_search_country"
                                       class="form-control font-monospace text-uppercase" maxlength="2" placeholder="MY"
                                       value="{{ old('web_search_country', $bot->web_search_country) }}">
                            </div>
                        </div>
                    </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-cache"
                            aria-expanded="false" aria-controls="bcard-cache">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-lightning-charge"></i> Answer cache</span>
                        <span class="d-flex align-items-center gap-2">
                            @if($cacheStats)
                            <span class="text-muted figure-mono" style="font-size: 0.75rem;">
                                {{ $cacheStats['answers'] }} kept · {{ $cacheStats['hits'] }} reused
                            </span>
                        @endif
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-cache" data-card-collapse="cache">
                    <div class="p-3">
                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-1">
                            <input class="form-check-input" type="checkbox" role="switch" name="cache_enabled" value="1"
                                   id="cache_enabled" {{ old('cache_enabled', $bot->cache_enabled) ? 'checked' : '' }}>
                            <label class="form-check-label" for="cache_enabled">Reuse answers to questions already answered</label>
                            <x-info-tip text="A question worded close enough to one answered from the knowledge base before gets that answer back at once, without searching or asking the model. Answers that used the database or the web are never kept, since records and pages change. Saving this page, or re-indexing a collection this bot reads, starts the cache afresh." />
                        </div>
                        <div class="mb-3"></div>

                        <div class="row g-3">
                            <div class="col-12 col-md-7">
                                @include('bots._slider', [
                                    'name' => 'cache_min_similarity', 'label' => 'How close a question must be',
                                    'min' => 0.8, 'max' => 1, 'step' => 0.01,
                                    'value' => old('cache_min_similarity', $bot->cache_min_similarity ?? 0.95),
                                    'ends' => ['Looser', 'Same question'],
                                    'hint' => '0.95 suits most bots. Lower starts answering different questions.',
                                ])
                            </div>
                            <div class="col-12 col-md-5">
                                <label for="cache_ttl_hours" class="form-label slider-label"><span>Keep for <x-info-tip text="Up to 30 days." /></span></label>
                                <div class="input-group input-group-sm" style="max-width: 160px;">
                                    <input type="number" min="1" max="720" name="cache_ttl_hours" id="cache_ttl_hours"
                                           class="form-control font-monospace"
                                           value="{{ old('cache_ttl_hours', $bot->cache_ttl_hours ?? 24) }}">
                                    <span class="input-group-text">hours</span>
                                </div>
                            </div>
                        </div>

                        @if($cacheStats && $cacheStats['answers'] > 0)
                            <button type="submit" form="clearCacheForm" class="btn btn-sm btn-outline-secondary mt-3">
                                <i class="bi bi-trash3"></i> Clear cached answers
                            </button>
                        @endif
                    </div>
                    </div>
                </div>

            </div>
            <div class="col-12 col-xl-6">

                {{-- Documents and databases are the two stores this bot reads,
                     so they are one card with a tab each rather than two boxes
                     sitting apart. Web search has no store to pick from and
                     keeps its own card below. --}}
                <div class="card mb-3">
                    <div class="card-header p-0">
                        <div class="px-3 pt-2 d-flex align-items-center gap-1.5"><i class="bi bi-database"></i> Knowledge base &amp; databases</div>
                        <ul class="nav nav-tabs px-2 pt-2" role="tablist" style="border-bottom: 0;">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#pane-kb"
                                        type="button" role="tab" aria-controls="pane-kb" aria-selected="true">
                                    <i class="bi bi-journal-text"></i> Knowledge base
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#pane-db"
                                        type="button" role="tab" aria-controls="pane-db" aria-selected="false">
                                    <i class="bi bi-database"></i> Databases
                                </button>
                            </li>
                        </ul>
                    </div>

                    <div class="tab-content">

                        {{-- Knowledge base --}}
                        <div class="tab-pane fade show active" id="pane-kb" role="tabpanel">
                            <div class="p-3">
                                <div class="form-check form-switch d-flex align-items-center gap-2 mb-2">
                                    <input class="form-check-input" type="checkbox" role="switch" name="retrieval_enabled" value="1"
                                           id="retrieval_enabled" {{ old('retrieval_enabled', $bot->retrieval_enabled) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="retrieval_enabled">
                                        Search the knowledge base before answering
                                    </label>
                                    <x-info-tip text="Greetings, thanks and goodbyes never trigger a search, so a hello stays a hello." />
                                </div>
                                <div class="mb-3"></div>

                                @if($collections->isEmpty())
                                    <p class="text-muted mb-0" style="font-size: 0.8125rem;">
                                        This workspace has no collections yet.
                                        <a href="{{ route('kb.index') }}">Create one</a> before switching retrieval on.
                                    </p>
                                @else
                                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                                        <span class="text-muted" style="font-size: 0.75rem;">Collections this bot reads</span>
                                        <a href="{{ route('kb.index') }}" class="d-inline-flex align-items-center gap-1" style="font-size: 0.75rem;">
                                            Manage collections <i class="bi bi-box-arrow-up-right"></i>
                                        </a>
                                    </div>
                                    <div class="ws-list">
                                        @foreach($collections as $collection)
                                            <div class="ws-row" style="grid-template-columns: auto minmax(0, 1fr) 110px;">
                                                <input class="form-check-input mt-0" type="checkbox" name="collections[]"
                                                       value="{{ $collection->id }}" id="col_{{ $collection->id }}"
                                                       {{ in_array($collection->id, old('collections', $attached)) ? 'checked' : '' }}>
                                                <label for="col_{{ $collection->id }}" class="text-truncate mb-0" style="cursor: pointer;">
                                                    {{ $collection->name }}
                                                </label>
                                                <span class="figure-mono text-muted text-end" style="font-size: 0.75rem;">
                                                    {{ $collection->sources_count }} sources
                                                </span>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif

                                <div class="mt-3 pt-3" style="border-top: 1px solid var(--border);">
                                    <div class="fw-semibold mb-2" style="font-size: 0.8125rem;">How the search runs</div>

                                    <div class="row g-3">
                                        <div class="col-12">
                                            <label for="retrieval_mode" class="form-label">Search mode</label>
                                            <x-info-tip text="Hybrid suits most content. Keywords only helps when exact codes matter." />
                                            <select name="retrieval_mode" id="retrieval_mode" class="form-select">
                                                <option value="hybrid" {{ old('retrieval_mode', $bot->retrieval_mode) === 'hybrid' ? 'selected' : '' }}>Hybrid, meaning and keywords</option>
                                                <option value="vector" {{ old('retrieval_mode', $bot->retrieval_mode) === 'vector' ? 'selected' : '' }}>Meaning only</option>
                                                <option value="keyword" {{ old('retrieval_mode', $bot->retrieval_mode) === 'keyword' ? 'selected' : '' }}>Keywords only</option>
                                            </select>
                                        </div>
                                        <div class="col-12 col-md-6">
                                            @include('bots._slider', [
                                                'name' => 'retrieval_keyword_weight', 'label' => 'Keyword weight',
                                                'min' => 0, 'max' => 3, 'step' => 0.1, 'decimals' => 1,
                                                'value' => old('retrieval_keyword_weight', $bot->retrieval_keyword_weight ?? 1),
                                                'ends' => ['Meaning', 'Keywords'],
                                                'hint' => 'In hybrid search, how much keywords count against meaning. 1 is equal.',
                                            ])
                                        </div>
                                        <div class="col-12 col-md-6">
                                            @include('bots._slider', [
                                                'name' => 'context_neighbours', 'label' => 'Neighbouring passages',
                                                'min' => 0, 'max' => 2, 'step' => 1, 'decimals' => 0,
                                                'value' => old('context_neighbours', $bot->context_neighbours ?? 0),
                                                'hint' => 'Passages either side of each hit, same section only. More context per hit.',
                                            ])
                                        </div>
                                        <div class="col-12">
                                            @php($expansionChoice = old('query_expansion', $bot->query_expansion ?: 'off'))
                                            <label for="query_expansion" class="form-label">Query expansion</label>
                                            <x-info-tip text="For visitors who ask in different words from your documents. Adds one model call before each search; the model is Query expansion in admin settings, or this bot's own. The question as asked is always searched too." />
                                            <select name="query_expansion" id="query_expansion" class="form-select">
                                                <option value="off" @selected($expansionChoice === 'off')>Off, search the question as asked</option>
                                                <option value="multi_query" @selected($expansionChoice === 'multi_query')>Multi-query, also search rephrasings</option>
                                                <option value="hyde" @selected($expansionChoice === 'hyde')>HyDE, also search a hypothetical answer</option>
                                                <option value="both" @selected($expansionChoice === 'both')>Both</option>
                                            </select>
                                        </div>
                                        <div class="col-6">
                                            @include('bots._slider', [
                                                'name' => 'retrieval_top_k', 'label' => 'Passages used',
                                                'min' => 1, 'max' => 20, 'step' => 1, 'decimals' => 0,
                                                'value' => old('retrieval_top_k', $bot->retrieval_top_k),
                                                'hint' => 'More context, slower answers.',
                                            ])
                                        </div>
                                        <div class="col-6">
                                            @include('bots._slider', [
                                                'name' => 'retrieval_candidates', 'label' => 'Candidates per branch',
                                                'min' => 5, 'max' => 100, 'step' => 5, 'decimals' => 0,
                                                'value' => old('retrieval_candidates', $bot->retrieval_candidates),
                                                'hint' => 'How deep each search looks.',
                                            ])
                                        </div>

                                        {{-- The floors. Short hints here; the playground shows real
                                             scores to tune against. Relevance scores sit near 0.016
                                             for an unrelated hit and 0.033 for a good one, so its
                                             track stops at 0.1 unless a saved value is higher. --}}
                                        <div class="col-12">
                                            @php($relevance = (float) old('retrieval_min_score', $bot->retrieval_min_score))
                                            @include('bots._slider', [
                                                'name' => 'retrieval_min_score', 'label' => 'Relevance floor',
                                                'min' => 0, 'max' => max(0.1, $relevance), 'step' => 0.001, 'decimals' => 3,
                                                'value' => $relevance,
                                                'ends' => ['Keeps more', 'Stricter'],
                                                'hint' => 'Drops weak passages. Keep it above 0.017; 0.020 suits most bots.',
                                            ])
                                        </div>
                                        <div class="col-12 col-md-6">
                                            @include('bots._slider', [
                                                'name' => 'retrieval_min_similarity', 'label' => 'Similarity floor',
                                                'min' => 0, 'max' => 1, 'step' => 0.01, 'offAt' => 0,
                                                'value' => old('retrieval_min_similarity', $bot->retrieval_min_similarity),
                                                'hint' => 'Below this, ask the next source. 0.65 suits nomic-embed-text.',
                                            ])
                                        </div>
                                        <div class="col-12 col-md-6">
                                            @include('bots._slider', [
                                                'name' => 'rerank_min_score', 'label' => 'Reranker floor',
                                                'min' => 0, 'max' => 1, 'step' => 0.01,
                                                'value' => old('rerank_min_score', $bot->rerank_min_score),
                                                'hint' => 'Replaces the floors above when a reranker is set.',
                                            ])
                                        </div>
                                        <div class="col-12">
                                            <div class="form-text">
                                                <i class="bi bi-lightbulb"></i>
                                                Not sure? Try values in the <a href="{{ route('kb.playground') }}">retrieval playground</a> first.
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Databases --}}
                        <div class="tab-pane fade" id="pane-db" role="tabpanel">
                            <div class="p-3">
                                <div class="form-check form-switch d-flex align-items-center gap-2 mb-2">
                                    <input class="form-check-input" type="checkbox" role="switch"
                                           name="db_query_enabled" value="1" id="db_query_enabled"
                                           {{ old('db_query_enabled', $bot->db_query_enabled) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="db_query_enabled">Query the database</label>
                                    <x-info-tip text="Consulted in its turn from the source order. If no readable table can answer the question it is passed over, and if a query fails the next source gets its turn." />
                                </div>
                                <div class="mb-3"></div>

                                @if($dbConnections->isEmpty())
                                    <p class="text-muted mb-0" style="font-size: 0.8125rem;">
                                        This workspace has no database connections yet.
                                        <a href="{{ route('databases.index') }}">Add one</a>, then come back.
                                    </p>
                                @else
                                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                                        <span class="text-muted" style="font-size: 0.75rem;">Connections this bot may read</span>
                                        <a href="{{ route('databases.index') }}" class="d-inline-flex align-items-center gap-1" style="font-size: 0.75rem;">
                                            Manage connections <i class="bi bi-box-arrow-up-right"></i>
                                        </a>
                                    </div>
                                    <div class="ws-list">
                                        @foreach($dbConnections as $connection)
                                            <div class="ws-row" style="grid-template-columns: auto minmax(0, 1fr) auto;">
                                                <input class="form-check-input mt-0" type="checkbox" name="db_connections[]"
                                                       value="{{ $connection->id }}" id="db_{{ $connection->id }}"
                                                       {{ in_array($connection->id, old('db_connections', $attachedDbs)) ? 'checked' : '' }}>
                                                <label for="db_{{ $connection->id }}" class="text-truncate mb-0" style="cursor: pointer;">
                                                    {{ $connection->name }}
                                                </label>
                                                <span class="text-end">
                                                    @if($connection->is_enabled)
                                                        <a href="{{ route('databases.schema', $connection->id) }}"
                                                           style="font-size: 0.75rem;">Schema</a>
                                                    @else
                                                        <span class="badge bg-secondary-subtle text-secondary-emphasis">switched off</span>
                                                    @endif
                                                </span>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif

                                <div class="mt-3 pt-3" style="border-top: 1px solid var(--border);">
                                    <div class="fw-semibold mb-2" style="font-size: 0.8125rem;">How the query runs</div>

                                    <div class="row g-3">
                                        <div class="col-6">
                                            <label for="db_max_rows" class="form-label">Rows returned at most</label>
                                            <x-info-tip text="Every query is capped at this, whatever it asks for." />
                                            <input type="number" name="db_max_rows" id="db_max_rows" min="1" max="1000"
                                                   class="form-control font-monospace" value="{{ old('db_max_rows', $bot->db_max_rows) }}" required>
                                        </div>
                                        <div class="col-6">
                                            <label for="db_query_timeout" class="form-label">Query timeout, seconds</label>
                                            <x-info-tip text="The visitor is waiting, so keep this short." />
                                            <input type="number" name="db_query_timeout" id="db_query_timeout" min="1" max="120"
                                                   class="form-control font-monospace" value="{{ old('db_query_timeout', $bot->db_query_timeout) }}" required>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>

            </div>
            @elseif($section === 'connectors')
            @include('bots._tab-connectors')
            @elseif($section === 'files')
                @php($fs = $bot->fileSettings())
                <input type="hidden" name="files_present" value="1">
            {{-- Files in and out side by side; visuals and keeping below. --}}
            <div class="col-12 col-xl-6">
                <div class="card mb-3 h-100">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-files-in"
                            aria-expanded="true" aria-controls="bcard-files-in">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-box-arrow-in-down"></i> Files in</span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-files-in" data-card-collapse="files-in">
                    <div class="p-3">
                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-1">
                            <input class="form-check-input" type="checkbox" role="switch" name="files_in_enabled" value="1"
                                   id="files_in_enabled" @checked(old('files_in_enabled', $fs['in_enabled']))>
                            <label class="form-check-label fw-semibold" for="files_in_enabled">People can attach files</label>
                            <x-info-tip text="Documents are read as text; pictures are read by the Vision model in admin settings. Every file's real type is checked, and it is virus-scanned when ClamAV is set up." />
                        </div>
                        <div class="mb-2"></div>
                        @php($inTypes = old('files_in_types', $fs['in_types']))
                        <div class="d-flex flex-wrap gap-3 mb-2">
                            @foreach(\App\Models\BotProfile::FILE_IN_TYPES as $type)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="files_in_types[]" value="{{ $type }}"
                                           id="files_in_{{ $type }}" @checked(in_array($type, $inTypes, true))>
                                    <label class="form-check-label small figure-mono" for="files_in_{{ $type }}">{{ $type }}</label>
                                </div>
                            @endforeach
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-sm-4">
                                <label class="form-label small" for="files_max_mb">Largest file (MB)</label>
                                <input type="number" class="form-control form-control-sm" name="files_max_mb" id="files_max_mb"
                                       min="1" max="50" value="{{ old('files_max_mb', $fs['max_mb']) }}">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label small" for="files_per_message">Files per message</label>
                                <input type="number" class="form-control form-control-sm" name="files_per_message" id="files_per_message"
                                       min="1" max="10" value="{{ old('files_per_message', $fs['per_message']) }}">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label small" for="files_daily">Per visitor per day</label>
                                <input type="number" class="form-control form-control-sm" name="files_daily" id="files_daily"
                                       min="1" max="500" value="{{ old('files_daily', $fs['daily']) }}">
                            </div>
                        </div>
                        @foreach(['files_in_types.*', 'files_max_mb', 'files_per_message', 'files_daily'] as $field)
                            @error($field)<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                        @endforeach
                    </div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-xl-6">
                <div class="card mb-3 h-100">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-files-out"
                            aria-expanded="true" aria-controls="bcard-files-out">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-box-arrow-up"></i> Files out</span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-files-out" data-card-collapse="files-out">
                    <div class="p-3">
                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-1">
                            <input class="form-check-input" type="checkbox" role="switch" name="files_out_enabled" value="1"
                                   id="files_out_enabled" @checked(old('files_out_enabled', $fs['out_enabled']))>
                            <label class="form-check-label fw-semibold" for="files_out_enabled">The bot can hand back files</label>
                            <x-info-tip text="Every answer gets a “Download as” row. With Agentic on, the bot can also make a file itself." />
                        </div>
                        <div class="mb-2"></div>
                        @php($outFormats = old('files_out_formats', $fs['out_formats']))
                        <div class="d-flex flex-wrap gap-3 mb-2">
                            @foreach(\App\Models\BotProfile::FILE_OUT_FORMATS as $format)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="files_out_formats[]" value="{{ $format }}"
                                           id="files_out_{{ $format }}" @checked(in_array($format, $outFormats, true))>
                                    <label class="form-check-label small figure-mono" for="files_out_{{ $format }}">{{ $format }}</label>
                                </div>
                            @endforeach
                        </div>
                        @php($outMode = old('files_out_mode', $fs['out_mode']))
                        <div class="mb-3">
                            <div class="form-label small" id="filesOutModeLabel">The bot makes a file
                                <x-info-tip text="When asked: only when the visitor asks for a file. When it helps: also when the bot judges a file would help." />
                            </div>
                            <div class="segmented" role="radiogroup" aria-label="Make files">
                                <input type="radio" class="visually-hidden" name="files_out_mode" value="on_request"
                                       id="files_out_mode_on_request" @checked($outMode !== 'own_initiative')>
                                <label for="files_out_mode_on_request" class="segmented-opt">When asked</label>
                                <input type="radio" class="visually-hidden" name="files_out_mode" value="own_initiative"
                                       id="files_out_mode_own_initiative" @checked($outMode === 'own_initiative')>
                                <label for="files_out_mode_own_initiative" class="segmented-opt">When it helps</label>
                            </div>
                        </div>
                        @error('files_out_formats.*')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                    </div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-xl-6">
                <div class="card mb-3 h-100">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-visuals"
                            aria-expanded="true" aria-controls="bcard-visuals">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-bar-chart"></i> Visuals</span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-visuals" data-card-collapse="visuals">
                    <div class="p-3">
                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-1">
                            <input class="form-check-input" type="checkbox" role="switch" name="visuals_enabled" value="1"
                                   id="visuals_enabled" @checked(old('visuals_enabled', $fs['visuals']))>
                            <label class="form-check-label fw-semibold" for="visuals_enabled">Draw visuals</label>
                            <x-info-tip text="Charts, flowcharts, timelines and simple drawings, drawn in the chat. No image model needed." />
                        </div>
                    </div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-xl-6">
                <div class="card mb-3 h-100">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-files-keep"
                            aria-expanded="true" aria-controls="bcard-files-keep">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-clock-history"></i> Keeping files</span>
                        <span class="d-flex align-items-center gap-2">
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-files-keep" data-card-collapse="files-keep">
                    <div class="p-3">
                        <div style="max-width: 200px;">
                            <label class="form-label small" for="files_retention_days">Keep files for (days)</label>
                            <input type="number" class="form-control form-control-sm" name="files_retention_days" id="files_retention_days"
                                   min="1" max="365" value="{{ old('files_retention_days', $fs['retention_days']) }}">
                            @error('files_retention_days')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                        </div>
                        <div class="form-text help-keep">Files in and out are deleted after this many days.</div>
                    </div>
                    </div>
                </div>
            </div>
            @elseif($section === 'safety')
            @php($isSuper = auth()->user()->isSuperAdmin())
            @php($exempt = $bot->guard_exemptions ?? [])
            @php($customOn = (bool) old('guard_custom_enabled', $bot->guard_custom_enabled))
            <div class="col-12 col-xl-9">

                {{-- Layer one: the platform's guardrail, on every bot. Only a
                     super admin may let this bot skip a category. --}}
                <div class="card mb-3">
                    <button type="button" class="card-header card-toggle d-flex align-items-center justify-content-between gap-2"
                            data-bs-toggle="collapse" data-bs-target="#bcard-admin-guard"
                            aria-expanded="true" aria-controls="bcard-admin-guard">
                        <span class="d-flex align-items-center gap-1.5"><i class="bi bi-shield-check"></i> Admin guardrail</span>
                        <span class="d-flex align-items-center gap-2">
                            <span class="badge rounded-pill text-bg-secondary">{{ $bot->is_platform ? 'not applied' : 'always on' }}</span>
                            <i class="bi bi-chevron-down card-toggle-chevron" aria-hidden="true"></i>
                        </span>
                    </button>
                    <div class="collapse show" id="bcard-admin-guard" data-card-collapse="admin-guard">
                    <div class="p-3">
                        @if($bot->is_platform)
                        <p class="mb-0 help-keep" style="font-size: 0.8125rem;" data-admin-guard-skipped>The console assistant skips it: only signed-in console users talk to it.</p>
                        @else
                        <div class="d-flex align-items-center gap-2 mb-2" style="font-size: 0.8125rem;">
                            <span>Checked on every message and answer</span>
                            <x-info-tip text="Set by a super admin for the whole platform. It is checked first; if it blocks, this bot's own rules do not run. If the check cannot run, messages go through as usual." />
                            @if($isSuper)
                                <a href="{{ route('admin.settings', 'guard') }}" class="ms-auto" style="font-size: 0.75rem;">Guard in admin settings</a>
                            @endif
                        </div>
                        @if($isSuper)
                            <input type="hidden" name="guard_exempt_present" value="1">
                        @endif
                        <div class="d-flex flex-wrap gap-2 guard-chips">
                            @forelse($guardActive as $key => $meta)
                                @php($isExempt = array_key_exists($key, $exempt))
                                @if($isSuper)
                                    <span class="d-inline-flex align-items-center">
                                        <input type="checkbox" class="btn-check guard-exempt-box" name="guard_exempt[]" value="{{ $key }}"
                                               id="guard_exempt_{{ $key }}" @checked($isExempt) autocomplete="off">
                                        <label class="chip guard-chip {{ $isExempt ? 'is-exempt' : '' }}" for="guard_exempt_{{ $key }}"
                                               title="Click to let this bot skip it, or to check it again">
                                            {{ $meta['label'] }}
                                            @if($isExempt)<span class="guard-chip-who">exempt · by {{ $exempt[$key]['by_name'] ?? 'a super admin' }}</span>@endif
                                        </label>
                                        <x-info-tip :text="$meta['hint']" :label="'About ' . $meta['label']" />
                                    </span>
                                @else
                                    <span class="d-inline-flex align-items-center">
                                        <span class="chip guard-chip {{ $isExempt ? 'is-exempt' : '' }}">
                                            {{ $meta['label'] }}
                                            @if($isExempt)<span class="guard-chip-who">exempt · by {{ $exempt[$key]['by_name'] ?? 'a super admin' }}</span>@endif
                                        </span>
                                        <x-info-tip :text="$meta['hint']" :label="'About ' . $meta['label']" />
                                    </span>
                                @endif
                            @empty
                                <span class="text-muted" style="font-size: 0.8125rem;">The platform has every category switched off.</span>
                            @endforelse
                        </div>
                        @endif
                    </div>
                    </div>
                </div>

                {{-- Layer two: the bot's own rules, its add-on. Fields stay
                     editable while it is off, so rules can be written first. --}}
                <div class="card mb-3 bot-power connectors-master {{ $customOn ? 'is-on' : 'is-off' }}" id="bcard-bot-guard">
                    <div class="p-3 d-flex flex-wrap align-items-center justify-content-between gap-3">
                        <div class="d-flex align-items-center gap-2">
                            <span class="bot-power-icon"><i class="bi bi-shield-lock"></i></span>
                            <div class="bot-power-title">
                                Bot guardrail is <span data-power-label>{{ $customOn ? 'On' : 'Off' }}</span>
                                <x-info-tip text="This bot's own rules, on top of the admin guardrail. Off: only the admin guardrail runs. If a check of these rules cannot run, the bot refuses rather than risk breaking one." />
                            </div>
                        </div>
                        <div class="bot-power-toggle" role="radiogroup" aria-label="Bot guardrail">
                            <input type="radio" class="visually-hidden" name="guard_custom_enabled" value="1" id="guard_custom_on" @checked($customOn)>
                            <label for="guard_custom_on" class="bot-power-opt is-opt-on"><i class="bi bi-shield-fill-check"></i> On</label>
                            <input type="radio" class="visually-hidden" name="guard_custom_enabled" value="0" id="guard_custom_off" @checked(! $customOn)>
                            <label for="guard_custom_off" class="bot-power-opt is-opt-idle"><i class="bi bi-pause-fill"></i> Off</label>
                        </div>
                    </div>
                </div>

                <div class="row g-3 mb-3 bot-guard-part">
                    <div class="col-12 col-md-6">
                        <div class="card h-100">
                            <div class="p-3">
                                <div class="d-flex align-items-center gap-1.5 fw-semibold mb-2" style="font-size: 0.875rem;">
                                    <i class="bi bi-box-arrow-in-right"></i> Input
                                </div>
                                <label for="guard_topics" class="form-label">Input rules</label>
                                <x-info-tip text="What visitors can't ask about, one per line, in plain words. A message that asks about one gets the input refusal and is never searched or answered." />
                                <textarea name="guard_topics" id="guard_topics" rows="4" maxlength="2000"
                                          class="form-control @error('guard_topics') is-invalid @enderror"
                                          placeholder="competitor pricing&#10;legal advice">{{ old('guard_topics', $bot->guard_topics) }}</textarea>
                                @error('guard_topics')<div class="invalid-feedback">{{ $message }}</div>@enderror

                                <label for="guard_refusal" class="form-label mt-3">Input refusal</label>
                                <x-info-tip text="Sent in place of an answer when a message is refused, by either guardrail. Leave blank for the default. Write it in the language your visitors use." />
                                <textarea name="guard_refusal" id="guard_refusal" rows="2" maxlength="500"
                                          class="form-control @error('guard_refusal') is-invalid @enderror"
                                          placeholder="Sorry, I can't help with that. Is there something else I can help you with?">{{ old('guard_refusal', $bot->guard_refusal) }}</textarea>
                                @error('guard_refusal')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-md-6">
                        <div class="card h-100">
                            <div class="p-3">
                                <div class="d-flex align-items-center gap-1.5 fw-semibold mb-2" style="font-size: 0.875rem;">
                                    <i class="bi bi-box-arrow-right"></i> Output
                                </div>
                                <label for="guard_output_rules" class="form-label">Output rules</label>
                                <x-info-tip text="What the bot must never say, one per line. The bot is told to avoid them, and each answer is checked before it is sent; one that breaks a rule is replaced by the output refusal and kept for you in Conversations." />
                                <textarea name="guard_output_rules" id="guard_output_rules" rows="4" maxlength="2000"
                                          class="form-control @error('guard_output_rules') is-invalid @enderror"
                                          placeholder="staff salaries&#10;expense figures from the database">{{ old('guard_output_rules', $bot->guard_output_rules) }}</textarea>
                                @error('guard_output_rules')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-text help-keep">With output rules on, answers arrive all at once, a moment later.</div>

                                <label for="guard_output_refusal" class="form-label mt-3">Output refusal</label>
                                <x-info-tip text="Sent in place of an answer that broke an output rule. Leave blank for the default." />
                                <textarea name="guard_output_refusal" id="guard_output_refusal" rows="2" maxlength="500"
                                          class="form-control @error('guard_output_refusal') is-invalid @enderror"
                                          placeholder="Sorry, I can't share that. Is there something else I can help you with?">{{ old('guard_output_refusal', $bot->guard_output_refusal) }}</textarea>
                                @error('guard_output_refusal')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Tells the controller this form has the switches below,
                     so an unticked one can mean off. --}}
                <input type="hidden" name="upgrades_present" value="1">

                <div class="card mb-3">
                    <div class="p-3">
                        <div class="form-check form-switch d-flex align-items-center gap-2 mb-0">
                            <input class="form-check-input" type="checkbox" role="switch" name="grounding_check" value="1"
                                   id="grounding_check" {{ old('grounding_check', $bot->grounding_check) ? 'checked' : '' }}>
                            <label class="form-check-label" for="grounding_check">Check answers against their sources</label>
                            <x-info-tip text="After an answer drawn from the knowledge base, database or web has been sent, a model reads it beside the material it was given. A claim the material does not support, such as an invented price, is flagged in conversations, and the answer is never cached. Adds one model call per sourced answer; the model is Answer check in admin settings." />
                        </div>
                    </div>
                </div>

            </div>
            @push('scripts')
            <script>
                // The bot guardrail's power card: its fields fade while it is off,
                // still editable, as the Connectors tab does.
                (function () {
                    var card = document.getElementById('bcard-bot-guard');
                    var on = document.getElementById('guard_custom_on');
                    if (!card || !on) { return; }
                    var label = card.querySelector('[data-power-label]');
                    function paint() {
                        card.classList.toggle('is-on', on.checked);
                        card.classList.toggle('is-off', !on.checked);
                        label.textContent = on.checked ? 'On' : 'Off';
                        document.querySelectorAll('.bot-guard-part').forEach(function (part) {
                            part.style.opacity = on.checked ? '' : '0.55';
                        });
                    }
                    card.querySelectorAll('input[name="guard_custom_enabled"]').forEach(function (radio) {
                        radio.addEventListener('change', paint);
                    });
                    // A super admin's chip shows its new state before saving.
                    document.querySelectorAll('.guard-exempt-box').forEach(function (box) {
                        box.addEventListener('change', function () {
                            var chip = document.querySelector('label[for="' + box.id + '"]');
                            if (chip) { chip.classList.toggle('is-exempt', box.checked); }
                        });
                    });
                    paint();
                })();
            </script>
            @endpush
            @endif
        </div>

        {{-- Same bar on every tab so they read as one bot's settings; only
             the button names which tab it saves. --}}
        @include('bots._save-bar', [
            'formId' => 'brainForm',
            'saveLabel' => 'Save ' . strtolower($tabName) . ' changes',
            'track' => true,
        ])
    </form>

    {{-- Outside the settings form: a form cannot hold another. The button in
         the Answer cache card submits this one by its id. --}}
    <form action="{{ route('bots.brain.cache.clear', $bot->id) }}" method="POST" id="clearCacheForm" class="d-none">
        @csrf
        @method('DELETE')
    </form>

    {{-- A workspace's web search key, added or changed without leaving the
         page: it saves over JSON, so the Behaviour form keeps its edits. --}}
    @if($canManageKeys)
        <div class="modal fade" id="webSearchKeyModal" tabindex="-1" aria-labelledby="webSearchKeyTitle" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="webSearchKeyTitle">New web search key</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <label for="wsk_name" class="form-label">Name</label>
                        <input type="text" id="wsk_name" class="form-control form-control-sm mb-3" maxlength="120"
                               placeholder="Marketing Brave key">
                        <label for="wsk_provider" class="form-label">Provider</label>
                        <select id="wsk_provider" class="form-select form-select-sm mb-3">
                            @foreach(\App\Models\WebSearchKey::PROVIDERS as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <label for="wsk_key" class="form-label">API key</label>
                        <input type="password" id="wsk_key" class="form-control form-control-sm font-monospace" autocomplete="off">
                        <div class="form-text" id="wsk_key_hint">From your Tavily or Brave account. It is never shown again once saved.</div>
                        <div class="small fw-medium mt-2" id="wsk_status" aria-live="polite"></div>
                    </div>
                    <div class="modal-footer justify-content-between">
                        <button type="button" class="btn btn-sm btn-outline-danger" id="wsk_delete">Delete</button>
                        <span class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="wsk_test">Test</button>
                            <button type="button" class="btn btn-sm btn-primary" id="wsk_save">Save key</button>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    @endif

</div>

{{-- The real bot, floating over this page the way it floats over a customer's
     site. It runs the last saved settings, so a prompt change has to be saved
     before the widget will show it. --}}
<script
    src="{{ $apiHost }}/widget.js"
    data-bot-id="{{ $bot->id }}"
    data-api-host="{{ $apiHost }}"
    @if($traceToken) data-trace-token="{{ $traceToken }}" @endif
    defer>
</script>
@endsection

@push('scripts')
<script>
    // Thinking level: one line that follows the chosen level.
    document.querySelectorAll('input[name="thinking_level"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            document.getElementById('thinkingHint').textContent = radio.dataset.hint;
        });
    });

    function setPromptPreset(type) {
        var el = document.getElementById('system_prompt');
        if (type === 'support') {
            el.value = "You are a professional customer support assistant. Answer clearly, politely and concisely.";
        } else if (type === 'sales') {
            el.value = "You are a knowledgeable sales concierge. Help customers find products and explain features and pricing.";
        } else if (type === 'technical') {
            el.value = "You are a technical support engineer. Give step-by-step diagnostics and clean code snippets.";
        }
    }
</script>

<script>
(function () {
    var list = document.getElementById('sourceOrder');
    var field = document.getElementById('source_order');
    if (!list || !field) { return; }

    function sync() {
        var rows = Array.prototype.slice.call(list.querySelectorAll('.source-order-row'));
        field.value = rows.map(function (row) { return row.dataset.token; }).join(',');
        rows.forEach(function (row, i) {
            row.querySelector('.source-order-rank').textContent = (i + 1) + '.';
            row.querySelector('[data-move="up"]').disabled = i === 0;
            row.querySelector('[data-move="down"]').disabled = i === rows.length - 1;
        });
    }

    list.addEventListener('click', function (event) {
        var button = event.target.closest('[data-move]');
        if (!button) { return; }

        var row = button.closest('.source-order-row');
        if (button.dataset.move === 'up' && row.previousElementSibling) {
            list.insertBefore(row, row.previousElementSibling);
        } else if (button.dataset.move === 'down' && row.nextElementSibling) {
            list.insertBefore(row.nextElementSibling, row);
        }
        sync();
    });

    sync();

    // The order only decides who answers in Source order mode, so it is shown
    // only there. Still submitted either way, so switching back keeps it.
    var orderBox = document.getElementById('sourceOrderList');
    function showOrder() {
        orderBox.classList.toggle('d-none', !document.getElementById('combine_sources_off').checked);
    }
    document.querySelectorAll('input[name="combine_sources"]').forEach(function (radio) {
        radio.addEventListener('change', showOrder);
    });
    showOrder();
})();
</script>

<script>
(function () {
    // A required field in a folded tab cannot be focused, and the browser
    // refuses to submit without saying why. Open the tab it is in first, so
    // the complaint lands somewhere the operator can see it.
    var form = document.getElementById('brainForm');
    if (!form) { return; }

    form.addEventListener('invalid', function (event) {
        var pane = event.target.closest('.tab-pane');
        if (!pane || pane.classList.contains('active')) { return; }

        var trigger = document.querySelector('[data-bs-target="#' + pane.id + '"]');
        if (trigger) { bootstrap.Tab.getOrCreateInstance(trigger).show(); }
    }, true);
})();
</script>
@endpush

@push('scripts')
<script>
    // The web search picker: the key list shows only when the bot uses its
    // workspace's own key, and the modal adds, edits and deletes keys over
    // JSON so the Behaviour form keeps its unsaved edits.
    (function () {
        var picker = document.getElementById('webSearchPicker');
        if (!picker) { return; }

        var own = document.getElementById('webSearchOwn');
        var select = document.getElementById('web_search_key_id');
        var keys = JSON.parse(picker.dataset.keys || '[]');

        function showOwn() {
            var chosen = picker.querySelector('input[name="web_search_mode"]:checked');
            own.classList.toggle('d-none', !chosen || chosen.value !== 'own');
        }
        picker.addEventListener('change', function (event) {
            if (event.target.name === 'web_search_mode') { showOwn(); }
        });
        showOwn();

        function label(key) {
            return key.name + ' · ' + key.provider_label + (key.hint ? ' ' + key.hint : '');
        }

        function redraw(selectedId) {
            var current = selectedId !== undefined ? selectedId : select.value;
            select.innerHTML = '';
            var blank = document.createElement('option');
            blank.value = '';
            blank.textContent = 'Choose a key…';
            select.appendChild(blank);
            keys.forEach(function (key) {
                var option = document.createElement('option');
                option.value = key.id;
                option.textContent = label(key);
                select.appendChild(option);
            });
            select.value = keys.some(function (k) { return k.id === current; }) ? current : '';
            // Tell the save bar the form changed.
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }

        if (picker.dataset.canManage !== '1') { return; }

        var modalEl = document.getElementById('webSearchKeyModal');
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        var nameInput = document.getElementById('wsk_name');
        var providerInput = document.getElementById('wsk_provider');
        var keyInput = document.getElementById('wsk_key');
        var keyHint = document.getElementById('wsk_key_hint');
        var status = document.getElementById('wsk_status');
        var deleteBtn = document.getElementById('wsk_delete');
        var editing = null;

        function say(text, ok) {
            status.textContent = text || '';
            status.className = 'small fw-medium mt-2 ' + (ok === true ? 'text-success' : ok === false ? 'text-danger' : 'text-muted');
        }

        function send(method, url, body) {
            return fetch(url, {
                method: method,
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: body ? JSON.stringify(body) : undefined
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok && data.errors) {
                        data.message = Object.values(data.errors)[0][0];
                    }
                    if (response.status === 403) {
                        data.message = 'Only a system admin of this workspace can change its keys.';
                    }
                    data.success = response.ok && data.success !== false;
                    return data;
                });
            });
        }

        function open(key) {
            editing = key;
            document.getElementById('webSearchKeyTitle').textContent = key ? 'Edit ' + key.name : 'New web search key';
            nameInput.value = key ? key.name : '';
            providerInput.value = key ? key.provider : 'brave';
            keyInput.value = '';
            keyInput.placeholder = key ? 'Leave blank to keep the saved key ' + (key.hint || '') : '';
            keyHint.textContent = key
                ? 'Used by ' + key.bots + (key.bots === 1 ? ' bot.' : ' bots.') + ' A new key replaces the saved one for all of them.'
                : 'From your Tavily or Brave account. It is never shown again once saved.';
            deleteBtn.classList.toggle('d-none', !key);
            say('');
            modal.show();
        }

        picker.querySelector('[data-key-action="new"]').addEventListener('click', function () { open(null); });
        picker.querySelector('[data-key-action="edit"]').addEventListener('click', function () {
            var key = keys.find(function (k) { return k.id === select.value; });
            if (key) { open(key); } else { open(null); }
        });

        document.getElementById('wsk_test').addEventListener('click', function () {
            say('Searching…');
            send('POST', picker.dataset.testUrl, {
                key_id: editing ? editing.id : null,
                system_id: picker.dataset.systemId,
                provider: providerInput.value,
                api_key: keyInput.value
            }).then(function (data) { say(data.message || (data.success ? 'It works.' : 'The test failed.'), data.success); });
        });

        document.getElementById('wsk_save').addEventListener('click', function () {
            var body = { system_id: picker.dataset.systemId, name: nameInput.value.trim(),
                         provider: providerInput.value, api_key: keyInput.value };
            var request = editing
                ? send('PUT', picker.dataset.keyUrl + '/' + encodeURIComponent(editing.id), body)
                : send('POST', picker.dataset.storeUrl, body);
            say('Saving…');
            request.then(function (data) {
                if (!data.success) { say(data.message || 'Could not save the key.', false); return; }
                keys = keys.filter(function (k) { return k.id !== data.key.id; }).concat([data.key])
                    .sort(function (a, b) { return a.name.localeCompare(b.name); });
                document.getElementById('web_search_mode_own').checked = true;
                showOwn();
                redraw(data.key.id);
                modal.hide();
            });
        });

        deleteBtn.addEventListener('click', function () {
            if (!editing) { return; }
            say('Deleting…');
            send('DELETE', picker.dataset.keyUrl + '/' + encodeURIComponent(editing.id)).then(function (data) {
                if (!data.success) { say(data.message || 'Could not delete the key.', false); return; }
                var gone = editing.id;
                keys = keys.filter(function (k) { return k.id !== gone; });
                redraw(select.value === gone ? '' : select.value);
                modal.hide();
            });
        });
    })();
</script>
@endpush

@push('scripts')
<script>
    // Each tab's cards fold to their headers. A first visit opens them all;
    // after that, each card stays as this person left it. A card holding a field that failed validation always opens,
    // so an error is never hidden in a closed card.
    (function () {
        var key = 'bot-tab-cards';
        var saved = {};
        try { saved = JSON.parse(localStorage.getItem(key) || '{}') || {}; } catch (e) { saved = {}; }

        function place(panel, open) {
            panel.classList.toggle('show', open);
            var toggle = document.querySelector('[data-bs-target="#' + panel.id + '"]');
            if (toggle) {
                toggle.classList.toggle('collapsed', !open);
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            }
        }

        document.querySelectorAll('[data-card-collapse]').forEach(function (panel) {
            var name = panel.dataset.cardCollapse;
            var failed = panel.querySelector('.is-invalid, .invalid-feedback, .text-danger');
            if (failed) {
                place(panel, true);
            } else if (Object.prototype.hasOwnProperty.call(saved, name)) {
                place(panel, !!saved[name]);
            }

            panel.addEventListener('shown.bs.collapse', function () { remember(name, true); });
            panel.addEventListener('hidden.bs.collapse', function () { remember(name, false); });
        });

        function remember(name, open) {
            saved[name] = open;
            try { localStorage.setItem(key, JSON.stringify(saved)); } catch (e) { /* not kept */ }
        }
    })();
</script>
@endpush

@push('scripts')
{{-- The widget's own voice helpers, so the preview picks a device voice
     exactly as the widget will for a visitor. --}}
<script src="{{ rtrim($apiHost, '/') }}/widget-voice.js"></script>
<script>
    // Voice card: hear typed text in the starting language and voice. In the
    // browser engine this device speaks, as a visitor's would; otherwise the
    // install's speech engine does, through the portal.
    (function () {
        var box = document.getElementById('voicePreview');
        if (!box) { return; }

        var text = document.getElementById('voice_preview_text');
        var play = document.getElementById('voice_preview_play');
        var status = document.getElementById('voice_preview_status');
        var kit = window.__ChatbotVoice || null;
        var audio = null;
        var busy = false;

        // Which engine speaks, as the card has it now: the bot's own choice,
        // or the install's when it follows the install.
        var engineSelect = document.getElementById('voice_engine');
        var engineBadge = document.getElementById('voice_engine_badge');
        var engineHint = document.getElementById('voice_engine_hint');
        var engineNames = { browser: "Visitor's browser", server: 'Speech server', azure: 'Azure Speech' };
        var engineHints = {
            browser: "Each visitor's own device speaks, so voices vary, and a device without a Malay voice reads Malay in its default voice.",
            server: 'The speech server speaks: the same four voices on every device.',
            azure: 'Azure Speech speaks: the same four voices on every device.'
        };
        function syncEngine() {
            if (!engineSelect) { return; }
            var picked = engineSelect.value === 'default' ? engineSelect.dataset.installEngine : engineSelect.value;
            box.dataset.engine = picked;
            if (engineBadge) { engineBadge.textContent = engineNames[picked] || engineNames.browser; }
            if (engineHint) { engineHint.textContent = engineHints[picked] || engineHints.browser; }
        }
        if (engineSelect) { engineSelect.addEventListener('change', function () { stop(); syncEngine(); }); }
        syncEngine();

        function say(message, tone) {
            status.className = 'small ' + (tone === 'bad' ? 'text-danger' : tone === 'good' ? 'text-success' : 'text-muted');
            status.textContent = message;
        }

        function setBusy(on) {
            busy = on;
            play.innerHTML = on ? '<i class="bi bi-stop-fill"></i> Stop' : '<i class="bi bi-play-fill"></i> Play';
        }

        function stop() {
            if (audio) { audio.pause(); audio = null; }
            if (window.speechSynthesis) { window.speechSynthesis.cancel(); }
            setBusy(false);
        }

        function chosen(words) {
            var language = document.getElementById('voice_language').value;
            var gender = document.getElementById('voice_gender').value;
            if (language === 'auto') {
                language = kit ? kit.detectLanguage(words, 'en') : 'en';
            }
            return { language: language, gender: gender };
        }

        var names = { en: 'English', ms: 'Malay' };

        function speakInBrowser(words, choice) {
            if (!window.speechSynthesis || !window.SpeechSynthesisUtterance) {
                say('This browser cannot read aloud. Visitors on it will not hear answers.', 'bad');
                return;
            }
            var voices = window.speechSynthesis.getVoices();
            var picked = kit ? kit.pickVoice(voices, choice.language, choice.gender) : { voice: null, match: 'none' };
            var utterance = new SpeechSynthesisUtterance(words);
            utterance.lang = choice.language === 'ms' ? 'ms-MY' : 'en-US';
            if (picked.voice) { utterance.voice = picked.voice; utterance.lang = picked.voice.lang; }
            utterance.onend = utterance.onerror = function () { setBusy(false); };

            var wanted = choice.gender + ' ' + names[choice.language];
            if (picked.match === 'exact') {
                say('Playing ' + picked.voice.name + '. A visitor hears their own device\'s ' + wanted + ' voice.', 'good');
            } else if (picked.voice) {
                say('This device has no ' + wanted + ' voice, so ' + picked.voice.name + ' is used. Visitors\' devices vary the same way.', 'bad');
            } else {
                say('This device has no ' + names[choice.language] + ' voice; the browser\'s default speaks instead.', 'bad');
            }
            setBusy(true);
            window.speechSynthesis.speak(utterance);
        }

        function speakOnServer(words, choice) {
            say('Asking the speech engine…');
            setBusy(true);
            fetch(box.dataset.url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'audio/mpeg, text/plain, application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify({ voice: choice.language + '_' + choice.gender, text: words,
                                       engine: engineSelect ? engineSelect.value : 'default' })
            }).then(function (response) {
                if (!response.ok) {
                    return response.text().then(function (body) {
                        var message = body;
                        try { var json = JSON.parse(body); message = json.message || body; } catch (e) { /* plain text */ }
                        throw new Error(message || ('HTTP ' + response.status));
                    });
                }
                return response.blob();
            }).then(function (blob) {
                if (!busy) { return; }
                audio = new Audio(URL.createObjectURL(blob));
                audio.onended = function () { setBusy(false); };
                audio.play();
                say('Playing the ' + choice.gender + ' ' + names[choice.language] + ' voice, as every visitor hears it.', 'good');
            }).catch(function (error) {
                setBusy(false);
                say(error.message, 'bad');
            });
        }

        play.addEventListener('click', function () {
            if (busy) { stop(); return; }
            var raw = text.value.trim();
            var words = kit ? kit.speakable(raw) : raw;
            if (!words) { say('Type something to hear.', 'bad'); return; }
            var choice = chosen(words);
            if (box.dataset.engine === 'browser') { speakInBrowser(words, choice); }
            else { speakOnServer(words.slice(0, 300), choice); }
        });

        // Some browsers load their voice list late; ask once early.
        if (window.speechSynthesis) { window.speechSynthesis.getVoices(); }
    })();
</script>
@endpush
