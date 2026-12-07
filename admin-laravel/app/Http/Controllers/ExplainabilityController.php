<?php

namespace App\Http\Controllers;

use App\Models\BotProfile;
use App\Models\ChatMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Explainability across every bot, for super admins: how well answers can be
 * explained, laid out against the four principles of explainable AI in NIST
 * IR 8312. One answer at a time is explained in the transcript's
 * "Why this answer" panel; this page is the patterns across many.
 */
class ExplainabilityController extends Controller
{
    public const RANGES = ['7d' => 7, '30d' => 30, '90d' => 90];

    /** Answers that came from no source have nothing to explain from. */
    private const SOURCELESS = ['model', 'refused'];

    public function index(Request $request)
    {
        $range = array_key_exists($request->query('range'), self::RANGES) ? $request->query('range') : '30d';
        $from = Carbon::now()->subDays(self::RANGES[$range]);

        $answers = fn () => ChatMessage::query()->where('chat_messages.sender', 'assistant')
            ->where('chat_messages.created_at', '>=', $from);

        $byBot = $answers()
            ->join('chat_conversations', 'chat_conversations.id', '=', 'chat_messages.conversation_id')
            ->groupBy('chat_conversations.bot_id')
            ->select('chat_conversations.bot_id')
            ->selectRaw('count(*) as answers')
            ->selectRaw("sum(case when source_kind is not null and source_kind not in ('model','refused','none') then 1 else 0 end) as sourced")
            ->selectRaw("sum(case when citations is not null then 1 else 0 end) as cited")
            ->selectRaw("sum(case when confidence = 'high' then 1 else 0 end) as high")
            ->selectRaw("sum(case when confidence = 'medium' then 1 else 0 end) as medium")
            ->selectRaw("sum(case when confidence = 'low' then 1 else 0 end) as low")
            ->selectRaw('sum(case when grounded is not null then 1 else 0 end) as checked')
            ->selectRaw('sum(case when grounded = ? then 1 else 0 end) as unsupported', [false])
            ->selectRaw("sum(case when source_kind = 'none' then 1 else 0 end) as gaps")
            ->selectRaw("sum(case when source_kind = 'refused' then 1 else 0 end) as refused")
            ->selectRaw('sum(case when attribution is not null then 1 else 0 end) as measured')
            ->get();

        $bots = BotProfile::withTrashed()->whereIn('id', $byBot->pluck('bot_id'))->with('system')->get()->keyBy('id');
        $rows = $byBot->map(fn ($row) => ['bot' => $bots[$row->bot_id] ?? null] + array_map('intval', $row->only([
            'answers', 'sourced', 'cited', 'high', 'medium', 'low', 'checked', 'unsupported', 'gaps', 'refused', 'measured',
        ])))->filter(fn ($row) => $row['bot'])->sortByDesc('answers')->values();

        $totals = collect(['answers', 'sourced', 'cited', 'high', 'medium', 'low', 'checked', 'unsupported', 'gaps', 'refused', 'measured'])
            ->mapWithKeys(fn ($key) => [$key => $rows->sum($key)])->all();

        return view('explainability.index', [
            'range' => $range,
            'from' => $from,
            'totals' => $totals,
            'rows' => $rows,
            // The answers worth a second look: low confidence, newest first.
            'doubtful' => $answers()->where('confidence', 'low')
                ->with(['conversation.bot' => fn ($q) => $q->withTrashed()])
                ->latest()->limit(15)->get(),
            // Answers whose passage influence has been measured.
            'measured' => $answers()->whereNotNull('attribution')
                ->with(['conversation.bot' => fn ($q) => $q->withTrashed()])
                ->latest()->limit(10)->get(),
        ]);
    }

    /** The passage that carried most of an answer, from its measured influence. */
    public static function strongest(?array $attribution): ?array
    {
        return collect($attribution['passages'] ?? [])->filter(fn ($p) => isset($p['share']))
            ->sortByDesc('share')->first();
    }
}
