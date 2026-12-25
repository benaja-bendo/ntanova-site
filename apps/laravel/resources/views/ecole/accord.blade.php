@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
<x-mise-en-page :mandat="$mandat" :titre="$rubrique->titre()">
    <x-contexte :mandat="$mandat" :site="$site"/>
    <h2>{{ $site->displayName() }}</h2>
    <p>Votre accord concerne uniquement cette information sur ce site. Il prend la date de votre envoi. Un changement demande un nouvel accord.</p>
    @if ($aConfirmer->isNotEmpty())
        <section id="a-confirmer" aria-labelledby="titre-a-confirmer">
            <h2 id="titre-a-confirmer">À confirmer</h2>
            <p>Vous avez donné cet accord à NTanova avant d’avoir un compte.</p>
            @foreach ($aConfirmer as $item)
                <x-accord-a-confirmer :item="$item" :site="$site" :mandat="$mandat"/>
            @endforeach
        </section>
    @endif
    @if ($ancienne)
        <x-ecole-en-ligne :lignes="$ancienne['lignes']" :rubrique="$rubrique" :action="$rubrique === \App\Enums\RubriquePublique::Frais ? AdressesEcole::retirerAncienPrix($site, $mandat) : null" champ="ancienne" :valeur="$ancienne['preuve']" :urgent="$retraitUrgent">
            <p>Repris de l’ancien site NTanova · Publication autorisée le {{ collect($ancienne['dates'])->map(fn (string $jour): string => Enseignement::date($jour))->join(', ', ' et le ') }}.</p>
        </x-ecole-en-ligne>
    @elseif ($enLigne)
        <x-ecole-en-ligne :lignes="$enLigne->lignes()" :rubrique="$rubrique" :action="AdressesEcole::accordsRetirer($site, $rubrique, $enLigne, $mandat)" champ="revision" :valeur="$enLigne->revision" :enseigne="$enseigne">
            <p>Publication autorisée le {{ Enseignement::date($enLigne->jour()) }}.</p>
            @isset($enLigne->payload['fin'])<p>Dernier jour autorisé : {{ Enseignement::date($enLigne->payload['fin']) }}</p>@endisset
        </x-ecole-en-ligne>
    @endif
    @if (!$attente)
        @if ($reprise)<x-reprise id="donner" :le="$reprise->closed_at" :motif="$reprise->raisonPourEcole()"/>@endif
        @if ($rubrique === \App\Enums\RubriquePublique::Frais)
            <p>La nouvelle grille remplacera l’ensemble des tarifs de ce site après vérification et publication. Préparez une ligne par tarif. Les montants sont en FCFA, sans séparateurs.</p>
            <form method="get">
                <label>Nombre de lignes
                    <input type="number" name="lignes" min="1" max="60" required value="{{ $nombre }}">
                </label>
                <button class="secondaire">Préparer une grille vide</button>
            </form>
            <p>Choisissez ce nombre avant de saisir les montants. Ne mentionnez aucune personne dans les champs publics.</p>
        @endif
        <form method="post" action="{{ AdressesEcole::accordsDonner($site, $rubrique, $mandat) }}">
            @csrf
            <input type="hidden" name="preuve" value="{{ $preuve }}">
            @if ($rubrique === \App\Enums\RubriquePublique::Telephone)
                <label>Numéro de l’établissement, avec indicatif
                    <input type="tel" name="numero" maxlength="32" required value="{{ old('numero', $reprise ? $rubrique->affichage($reprise->payload['numero']) : null) }}" placeholder="+242 …">
                </label>
                <p>Pour le Congo, indiquez +242 puis neuf chiffres. Ne donnez aucun numéro privé.</p>
            @else
                @for ($i=0;$i<$nombre;$i++)
                    <x-tarif :index="$i" :valeurs="old('tarifs.'.$i, $reprise->payload['tarifs'][$i] ?? null)"/>
                @endfor
            @endif
            <label for="fin">Dernier jour de publication autorisé, si votre accord est limité dans le temps</label>
            <input id="fin" name="fin" type="date" min="{{ now('Africa/Brazzaville')->toDateString() }}">
            @if ($enseigne !== null)
                <p>Un numéro relevé sur l’enseigne peut rester affiché avec sa provenance. Pour signaler son retrait, contactez NTanova.</p>
            @endif
            <label><input type="checkbox" name="accord"  value="1" required> J’autorise NTanova à publier ces informations pour {{ implode(' · ', array_unique(array_filter([$site->institution->name, $site->nomEtVille(), $site->public_number ? 'nº '.$site->public_number : null]))) }}, au nom de l’établissement.</label>
            <button>Donner mon accord</button>
        </form>
    @elseif ($aConfirmer->isEmpty())
        <p>Une version est en attente. Pour la corriger, retirez-la puis transmettez une nouvelle version.</p>
    @endif
    <h2>Suivi des accords</h2>
    @forelse ($historique as $item)
        <article class="dossier">
            <x-version-accord :item="$item" ecole/>
            @if ($item->raisonPourEcole())<p>{{ $item->raisonPourEcole() }}</p>@endif
            @unless ($item->closed_at || $item->attendEcole() || $item->is($enLigne))
                <form method="post" action="{{ AdressesEcole::accordsRetirer($site, $rubrique, $item, $mandat) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    <x-ui.confirmation name="retrait" value="on">Je retire cette version. Elle n’est pas en ligne : rien ne quitte ma page.</x-ui.confirmation>
                    <button class="secondaire">Retirer cette version</button>
                </form>
            @endunless
        </article>
    @empty
        <x-ui.vide>{{ $ancienne ? 'Aucun accord donné dans cet espace.' : 'Aucun accord enregistré.' }}</x-ui.vide>
    @endforelse
    {{ $historique->links() }}
</x-mise-en-page>
