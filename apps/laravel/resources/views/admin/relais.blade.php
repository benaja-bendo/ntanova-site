@use('App\Actions\Pages\FraisPublics')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
<x-mise-en-page titre="Relais" :retour="Place::versATraiter()">
    @if ($decider && $acces && $du['relais'] > 0)
        <p><a class="lien-compte" href="#a-payer">À payer · {{ FraisPublics::argent($du['reste']) }}</a></p>
    @endif
    @if ($acces)
        <h2 id="candidatures">Candidatures à décider</h2>
        @forelse ($candidatures as $demande)
            @php($sienne = old('formulaire') === $demande->id)
            <article @class(['dossier', 'dossier-vise' => $demande->id === $visee]) aria-labelledby="candidat-{{ $demande->id }}">
                <h3 id="candidat-{{ $demande->id }}">{{ $demande->user->name }}</h3>
                <p>{{ $demande->user->email }}<br><span class="indication">Candidature du {{ Enseignement::date($demande->created_at) }}</span></p>
                @if ($demande->user_id === auth()->id())
                    <p><strong>Une autre personne doit décider.</strong></p>
                @else
                    <form method="post" action="{{ Place::garder(route('admin.relais.traiter', $demande)) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $demande->revision }}">
                        <p class="indication">En acceptant, {{ $demande->user->name }} pourra relever des écoles tout de suite.</p>
                        <x-ui.bouton name="geste" value="accepter">Accepter la candidature</x-ui.bouton>
                    </form>
                    <details class="detail-fiche" @if ($sienne) open @endif>
                        <summary>Refuser</summary>
                        <form method="post" action="{{ Place::garder(route('admin.relais.traiter', $demande)) }}" @if ($sienne) id="saisie" data-non-envoye @endif>
                            @csrf
                            <input type="hidden" name="revision" value="{{ $demande->revision }}">
                            <input type="hidden" name="formulaire" value="{{ $demande->id }}">
                            <x-ui.champ nom="message" id="motif-{{ $demande->id }}" libelle="Motif du refus" aide="La personne le lira dans son compte." :lignes="3" minlength="3" maxlength="300" required :fautif="$sienne">{{ $sienne ? old('message') : '' }}</x-ui.champ>
                            <x-ui.bouton name="geste" value="refuser" second>Refuser la candidature</x-ui.bouton>
                        </form>
                    </details>
                @endif
            </article>
        @empty
            <x-ui.vide>Aucune candidature en attente.</x-ui.vide>
        @endforelse
        {{ $candidatures->links() }}
    @endif

    @php([$aPayer, $autres] = $decider ? $relais->getCollection()->partition(fn ($un): bool => $un->reste > 0) : [collect(), $relais->getCollection()])
    @if ($decider)
        <h2 id="a-payer">À payer</h2>
        @if ($du['relais'] === 0)
            <x-ui.vide>Aucun paiement en attente.</x-ui.vide>
        @else
            <p>Il reste <strong>{{ FraisPublics::argent($du['reste']) }}</strong> à verser à {{ Enseignement::nombre($du['relais'], 'relais', 'relais') }}. L’argent part de ton téléphone, jamais de NTanova.</p>
            @include('admin.relais-lignes', ['lignes' => $aPayer])
        @endif
    @endif
    @if ($autres->isNotEmpty())
        <h2>{{ $decider ? 'Les autres relais' : 'Les relais' }}</h2>
        @include('admin.relais-lignes', ['lignes' => $autres])
    @elseif ($relais->total() === 0)
        <h2>Les relais</h2>
        <x-ui.vide>Personne n’est encore relais.</x-ui.vide>
    @endif
    {{ $relais->links() }}
</x-mise-en-page>
