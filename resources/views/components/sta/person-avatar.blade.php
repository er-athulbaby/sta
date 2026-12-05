{{-- Round avatar: the photo (signed 5-minute link to the private disk, or $src as given, e.g. an upload preview) or the initials circle. --}}
@props(['name', 'size' => 'md', 'photo' => null, 'src' => null])
@php $src ??= filled($photo) ? \App\Filament\Shared\AttachmentActions::url($photo) : null; @endphp
@if ($src)
    <img src="{{ $src }}" alt="Photo of {{ $name }}" loading="lazy" {{ $attributes->class(['sta-avatar', 'sta-avatar-'.$size => $size !== 'md'])->merge(['style' => 'object-fit: cover']) }}>
@else
    <span {{ $attributes->class(['sta-avatar', 'sta-avatar-'.$size => $size !== 'md']) }} role="img" aria-label="{{ $name }}">{{ \App\Support\Sta::initials($name) }}</span>
@endif
