{{-- Phase pages, below the header band: read-only reason and the signed PDF link. Pass $pdfKey (pdf_paths key or null) and $pdfLabel.
     With $canvas (Phase 1 and 2) the Phase2.dc.html deadline banner is drawn too; the Long List / Short List canvases have none. --}}
@if ($canvas ?? false)
    @php $deadline = $this->submission->gamePhase()->effectiveDeadline($this->submission); @endphp
    @if ($deadline)
        <div role="status" style="display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 14px 18px; border-radius: 12px; background: var(--sta-bg-orange-50, #FFF7ED); color: var(--sta-fg-orange-800, #9A3412); border: 1px solid var(--sta-bd-orange-200, #FED7AA)">
            <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
            <span style="font-weight: 600">Deadline {{ \App\Support\Sta::date($deadline) }} · {{ \App\Support\Sta::daysLeft($deadline) }}</span>
            @if (! $readOnlyReason && filament()->getId() === 'portal' && $this->submission->status !== \App\Enums\SubmissionStatus::Submitted)
                <span style="color: var(--sta-fg-orange-900, #7C2D12)">Reminder emails go out automatically until you submit.</span>
            @endif
        </div>
    @endif
@endif

@if ($readOnlyReason)
    <div class="sta-banner sta-banner-warn" role="status">{{ $readOnlyReason }}</div>
@endif
@include('filament.portal.partials.edit-request')

@php
    $paths = $this->submission->pdf_paths ?? [];
    // One file under $pdfKey, or (Long List / Short List) one per sport keyed by game_sport_id, labelled with the sport.
    $pdfLinks = ! $pdfKey || ! $paths ? [] : (isset($paths[$pdfKey]) ? [$pdfLabel => $paths[$pdfKey]]
        : \App\Models\GameSport::with('sport')->findMany(array_filter(array_keys($paths), 'is_int'))
            ->mapWithKeys(fn ($gs) => [$pdfLabel.' · '.$gs->sport->name => $paths[$gs->id]])->all());
@endphp
@if ($pdfKey && $this->submission->status === \App\Enums\SubmissionStatus::Submitted && $pdfLinks)
    <div style="display: flex; flex-wrap: wrap; gap: 8px">
        @foreach ($pdfLinks as $label => $path)
            <a class="sta-btn" target="_blank" href="{{ \App\Filament\Shared\AttachmentActions::url($path) }}">{{ $label }}</a>
        @endforeach
    </div>
@endif
