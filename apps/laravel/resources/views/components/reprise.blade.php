@props(['le', 'motif', 'photo' => false])
{{-- Un formulaire rouvert après un refus : la raison d'abord, puis ce qui avait été écrit. --}}
<div {{ $attributes->class(['attention', 'reprise']) }}>
    <p><strong>NTanova n’a pas accepté cette demande le {{ \App\Support\Enseignement::date($le) }}.</strong></p>
    @if (filled($motif))<p>{{ $motif }}</p>@endif
    <p>Ce que vous aviez écrit est repris ci-dessous. Corrigez-le, puis renvoyez-le.@if ($photo) Choisissez aussi la photo de nouveau.@endif</p>
</div>
