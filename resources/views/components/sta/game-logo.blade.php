{{-- The game's logo through a 5-minute signed link, contained in a square; nothing when the game has none. --}}
@props(['game', 'size' => 40])
@if ($game?->logo_path)
    <img src="{{ \App\Filament\Shared\AttachmentActions::url($game->logo_path) }}" alt="{{ $game->name }} logo" loading="lazy" onerror="this.remove()"
        {{ $attributes->merge(['style' => "width: {$size}px; height: {$size}px; flex-shrink: 0; object-fit: contain; border-radius: 8px"]) }}>
@endif
