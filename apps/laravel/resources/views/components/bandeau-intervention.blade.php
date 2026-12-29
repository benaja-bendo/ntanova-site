@props(['intervention'])
@php
    $actionQuitter = config('espaces.hotes.ecole') && request()->getHost() === config('espaces.hotes.ecole')
        ? route('ecole.intervention.quitter')
        : route('admin.intervention.quitter');
@endphp
<aside @class(['bandeau-intervention', 'mode-support' => $intervention->estSupport()]) role="status" aria-label="Session d’intervention NTanova">
    <div class="bandeau-intervention-corps">
        <span class="bandeau-intervention-badge">
            <x-public.icone :nom="$intervention->estSupport() ? 'alerte' : 'acces'"/>
            {{ $intervention->titreBandeau() }}
        </span>
        <p class="bandeau-intervention-texte">
            <strong>{{ $intervention->institution->name }}</strong> — {{ $intervention->texteBandeau() }}
        </p>
        <span class="bandeau-intervention-meta">Expire dans {{ $intervention->minutesRestantes() }} min</span>
    </div>
    <div class="bandeau-intervention-actions">
        <form method="post" action="{{ $actionQuitter }}">
            @csrf
            <button type="submit" class="bandeau-intervention-quitter">
                <x-public.icone nom="retour"/>
                Quitter · Retour admin
            </button>
        </form>
    </div>
</aside>
