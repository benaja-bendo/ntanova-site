@use('App\Models\RelayApplication')
{{-- Fermer ou rouvrir la collecte d'un relais : sur sa page, et sur la page de la personne. Rien ne s'écrit avant la relecture. --}}
@if ($actif)
    @php($existant = $candidature?->status !== 'acceptee')
    @php($repris = old('formulaire') === 'collecte')
    <details class="detail-fiche" @if ($repris) open @endif>
        <summary>Suspendre la collecte</summary>
        <form method="post" action="{{ $existant ? route('admin.relais.suspendre', $relais) : route('admin.relais.traiter', $candidature) }}" @if ($repris) id="saisie" data-non-envoye @endif>
            @csrf
            <input type="hidden" name="formulaire" value="collecte">
            @unless ($existant)<input type="hidden" name="revision" value="{{ $candidature->revision }}"><input type="hidden" name="geste" value="suspendre">@endunless
            <x-ui.champ nom="message" id="motif-collecte" libelle="Motif de la suspension" aide="La personne le lira. Ce qu’elle a gagné reste dû." :lignes="3" minlength="3" maxlength="300" required :fautif="$repris">{{ $repris ? old('message') : '' }}</x-ui.champ>
            <x-ui.bouton second>Relire avant de suspendre</x-ui.bouton>
        </form>
    </details>
@elseif ($candidature?->status === 'suspendue')
    <form method="post" action="{{ route('admin.relais.traiter', $candidature) }}">
        @csrf
        <input type="hidden" name="revision" value="{{ $candidature->revision }}">
        @if ($candidature->answer)<p>Motif de la suspension : {{ $candidature->answer }}</p>@endif
        <x-ui.bouton name="geste" value="retablir" second>Rétablir la collecte</x-ui.bouton>
    </form>
@endif
