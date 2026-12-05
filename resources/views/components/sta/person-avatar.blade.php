{{-- Round avatar: the photo (signed 5-minute link to the private disk, or $src as given, e.g. an upload preview) or the initials circle.
     A photo that fails to load (file missing) swaps itself for the initials. --}}
@props(['name', 'size' => 'md', 'photo' => null, 'src' => null])
@php
    $src ??= filled($photo) ? \App\Filament\Shared\AttachmentActions::url($photo) : null;
    $classes = $attributes->class(['sta-avatar', 'sta-avatar-'.$size => $size !== 'md']);
@endphp
@if ($src)
    <img src="{{ $src }}" alt="Photo of {{ $name }}" loading="lazy" onerror="this.style.display='none';this.nextElementSibling.style.display=''" {{ $classes->merge(['style' => 'object-fit: cover']) }}><span {{ $classes->merge(['style' => 'display: none']) }} role="img" aria-label="{{ $name }}">{{ \App\Support\Sta::initials($name) }}</span>
@else
    <span {{ $classes }} role="img" aria-label="{{ $name }}">{{ \App\Support\Sta::initials($name) }}</span>
@endif
