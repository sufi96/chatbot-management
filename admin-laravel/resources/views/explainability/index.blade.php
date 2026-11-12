@extends('layouts.app')

@section('page-title', 'Explainability')

@section('content')
@php
    $t = $totals;
    $pct = fn ($part, $whole) => $whole ? round($part / $whole * 100) . '%' : '—';
    $leveled = $t['high'] + $t['medium'] + $t['low'];

    // NIST IR 8312, the four principles of explainable AI, each with what
    // this platform does for it and the number that shows it.
    $principles = [
        ['Explanation', 'bi-quote', 'Every answer from a source names it, and keeps the passages and scores that chose them.',
            $pct($t['cited'], $t['sourced']), 'of sourced answers cite their sources'],
        ['Meaningful', 'bi-people', 'Visitors see source chips; operators see why in the transcript; super admins see this page.',
            $pct($leveled, $t['sourced']), 'of sourced answers carry a confidence level'],
        ['Explanation accuracy', 'bi-patch-check', 'The grounding check tests each answer against its sources; influence measures which passage drove it.',
            $pct($t['checked'] - $t['unsupported'], $t['checked']), 'of checked answers fully backed (' . number_format($t['checked']) . ' checked)'],
        ['Knowledge limits', 'bi-sign-stop', 'A weak match is refused rather than guessed, and harmful requests are declined.',
            number_format($t['gaps'] + $t['refused']), 'said they did not know, or declined'],
    ];
@endphp

<div class="page-head page-head-wide mb-3">
    <div>
        <h1>Explainability</h1>
        <p>Why the bots answered the way they did, across every workspace, measured against the four principles of explainable AI (NIST IR 8312). Open any answer below for its full explanation.</p>
    </div>
    <div class="btn-group btn-group-sm flex-shrink-0" role="group" aria-label="Time window">
        @foreach(\App\Http\Controllers\ExplainabilityController::RANGES as $key => $days)
            <a href="{{ route('admin.explainability', ['range' => $key]) }}"
               class="btn {{ $range === $key ? 'btn-brand' : 'btn-outline-secondary' }}"
               @if($range === $key) aria-current="page" @endif>{{ $key }}</a>
        @endforeach
    </div>
</div>

<div class="row g-3 mb-4">
    @foreach($principles as [$name, $icon, $what, $figure, $figureLabel])
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted small mb-1"><i class="bi {{ $icon }}"></i> {{ $name }}</div>
                    <div class="fs-4 fw-semibold figure-mono">{{ $figure }}</div>
                    <div class="small text-muted mb-2">{{ $figureLabel }}</div>
                    <div class="small">{{ $what }}</div>
                </div>
            </div>
        </div>
    @endforeach
</div>

<div class="row g-3 mb-4">
    <div class="col-12 col-lg-5">
        <div class="card h-100">
            <div class="card-header">Confidence</div>
            <div class="card-body">
                @if($leveled === 0)
                    <div class="text-muted small">No answer in this window carries a confidence level yet. Answers get one from their retrieval scores and the grounding check.</div>
                @else
                    @foreach(['high' => 'success', 'medium' => 'warning', 'low' => 'danger'] as $level => $tone)
                        <div class="d-flex justify-content-between small mb-1">
                            <span class="text-capitalize">{{ $level }}</span>
                            <span class="figure-mono">{{ number_format($t[$level]) }} · {{ $pct($t[$level], $leveled) }}</span>
                        </div>
                        <div class="progress mb-3" style="height: 6px;" role="progressbar" aria-label="{{ $level }} confidence"
                             aria-valuenow="{{ $leveled ? round($t[$level] / $leveled * 100) : 0 }}" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar bg-{{ $tone }}" style="width: {{ $leveled ? $t[$level] / $leveled * 100 : 0 }}%"></div>
                        </div>
                    @endforeach
                    <div class="small text-muted">High: a strong match and every claim backed. Low: a weak match left unchecked, or a claim its sources do not back.</div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-7">
        <div class="card h-100">
            <div class="card-header">Low confidence, newest first</div>
            @if($doubtful->isEmpty())
                <div class="card-body text-muted small">No low-confidence answers in this window.</div>
            @else
                <div class="list-group list-group-flush">
                    @foreach($doubtful as $message)
                        <button type="button" class="list-group-item list-group-item-action small" onclick="viewTranscript('{{ $message->conversation_id }}')">
                            <div class="text-truncate">{{ \Illuminate\Support\Str::limit($message->content, 140) }}</div>
                            <div class="text-muted">
                                @if($message->conversation?->bot)<b>{{ $message->conversation->bot->name }}</b> · @endif
                                {{ implode('; ', $message->evidence['confidence']['reasons'] ?? []) }}
                                · <span class="figure-mono">{{ $message->created_at->format('M j, H:i') }}</span>
                            </div>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">Passage influence measured</div>
    @if($measured->isEmpty())
        <div class="card-body text-muted small">
            None yet. Open an answer from a conversation, expand <b>Why this answer</b> and press <b>Measure passage influence</b>:
            the answer is written again with each passage left out, and the one it cannot do without is the one that drove it.
        </div>
    @else
        <div class="list-group list-group-flush">
            @foreach($measured as $message)
                @php $top = \App\Http\Controllers\ExplainabilityController::strongest($message->attribution); @endphp
                <button type="button" class="list-group-item list-group-item-action small" onclick="viewTranscript('{{ $message->conversation_id }}')">
                    <div class="text-truncate">{{ \Illuminate\Support\Str::limit($message->content, 140) }}</div>
                    <div class="text-muted">
                        @if($message->conversation?->bot)<b>{{ $message->conversation->bot->name }}</b> · @endif
                        @if($top)
                            driven by [{{ $top['n'] }}] {{ $top['title'] ?? 'Untitled' }}, {{ round($top['share'] * 100) }}% of the influence
                        @else
                            no passage changed the answer measurably
                        @endif
                        @isset($message->attribution['reliance'])
                            · {{ round($message->attribution['reliance'] * 100) }}% change with no sources
                        @endisset
                    </div>
                </button>
            @endforeach
        </div>
    @endif
</div>

<div class="card mb-4">
    <div class="card-header">By bot profile</div>
    @if($rows->isEmpty())
        <div class="card-body text-muted small">No answers in this window.</div>
    @else
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                    <tr>
                        <th>Bot profile</th>
                        <th class="text-end">Answers</th>
                        <th class="text-end">From sources</th>
                        <th class="text-end">High</th>
                        <th class="text-end">Medium</th>
                        <th class="text-end">Low</th>
                        <th class="text-end">Checked</th>
                        <th class="text-end">Unsupported</th>
                        <th class="text-end">Did not know</th>
                        <th class="text-end">Measured</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <td>
                                <span class="fw-semibold">{{ $row['bot']->name }}</span>
                                @if($row['bot']->trashed())<span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Deleted</span>@endif
                                <div class="small text-muted">{{ $row['bot']->system->name ?? '' }}</div>
                            </td>
                            @foreach(['answers', 'sourced', 'high', 'medium', 'low', 'checked', 'unsupported', 'gaps', 'measured'] as $key)
                                <td class="text-end figure-mono">{{ number_format($row[$key]) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

@include('logs._transcript')
@endsection
