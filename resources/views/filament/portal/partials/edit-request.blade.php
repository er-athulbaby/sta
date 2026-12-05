{{-- Submitted entry: the association's "Request to edit" (HandlesSubmission::requestEditAction), or the open request waiting for STA. --}}
@php $editRequest = $this->submission->edit_requested_at; @endphp
@if ($editRequest)
    <div role="status" style="display: flex; flex-direction: column; gap: 4px; padding: 12px 16px; border-radius: 12px; background: var(--sta-bg-surface-alt, #F8FAFC); border: 1px solid var(--sta-bd-line, #E2E8F0)">
        <span style="font-weight: 600">Edit requested on {{ \App\Support\Sta::date($editRequest) }} — waiting for STA</span>
        <span class="whitespace-pre-line" style="font-size: 13px; color: var(--sta-fg-muted, #475569)">{{ $this->submission->edit_request_reason }}</span>
    </div>
@elseif ($this->requestEditAction->isVisible())
    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 12px">
        {{ $this->requestEditAction }}
        <span style="font-size: 13px; color: var(--sta-fg-muted, #475569)">Need a change? Ask STA to re-open this entry.</span>
    </div>
@endif
