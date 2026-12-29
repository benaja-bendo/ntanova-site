@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Enums\RubriquePublique')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
@php
    $pourQui = implode(' · ', array_unique(array_filter([$site->institution->name, $site->nomEtVille(), $site->public_number ? 'nº '.$site->public_number : null])));
    $seulAujourdhui = $seul && ! $attente;
    $desaccord = DesaccordOuvert::sur($site);
    $modeDirect = $site->peutPublierDirectement($mandat->estIntervention());
@endphp
<x-mise-en-page :mandat="$mandat" :titre="$rubrique->titre()" :retour="['adresse' => AdressesEcole::maPage($site, $mandat), 'libelle' => 'Page publique']">
    <x-contexte :mandat="$mandat" :site="$site"/>
    @unless ($seulAujourdhui)<h2>{{ $site->displayName() }}</h2>@endunless
    @if ($rubrique === RubriquePublique::Telephone)
        <p>Votre accord concerne uniquement ce numéro, sur ce site. Il prend la date de votre envoi. Un changement demande un nouvel accord.</p>
    @endif
    @if ($aConfirmer->isNotEmpty())
        <section id="a-confirmer" aria-labelledby="titre-a-confirmer">
            <h2 id="titre-a-confirmer">À confirmer</h2>
            <p>Vous avez donné cet accord à NTanova avant d’avoir un compte.</p>
            @foreach ($aConfirmer as $item)
                <x-accord-a-confirmer :item="$item" :site="$site" :mandat="$mandat"/>
            @endforeach
        </section>
    @endif
    @if ($seulAujourdhui || ($rubrique === RubriquePublique::Frais && ! $attente))
        {{-- Un seul sujet par écran : le prix qu'on écrit, ou la liste, où les prix en ligne se lisent et se changent. --}}
    @elseif ($ancienne)
        <x-ecole-en-ligne :lignes="$ancienne['lignes']" :rubrique="$rubrique" :action="$rubrique === RubriquePublique::Frais ? AdressesEcole::retirerAncienPrix($site, $mandat) : null" champ="ancienne" :valeur="$ancienne['preuve']" :urgent="$retraitUrgent">
            <p>Repris de l’ancien site NTanova · Publication autorisée le {{ collect($ancienne['dates'])->map(fn (string $jour): string => Enseignement::date($jour))->join(', ', ' et le ') }}.</p>
        </x-ecole-en-ligne>
    @elseif ($enLigne)
        <x-ecole-en-ligne :lignes="$enLigne->lignes()" :rubrique="$rubrique" :action="AdressesEcole::accordsRetirer($site, $rubrique, $enLigne, $mandat)" champ="revision" :valeur="$enLigne->revision" :enseigne="$enseigne">
            <p>Publication autorisée le {{ Enseignement::date($enLigne->jour()) }}.</p>
            @isset($enLigne->payload['fin'])<p>Dernier jour autorisé : {{ Enseignement::date($enLigne->payload['fin']) }}</p>@endisset
        </x-ecole-en-ligne>
    @endif
    @if (!$attente)
        <x-avant-envoi :desaccord="$desaccord"/>
        @if ($reprise)<x-reprise id="donner" :le="$reprise->closed_at" :motif="$reprise->raisonPourEcole()"/>@endif
        @if ($rubrique === RubriquePublique::Frais)
            @include('ecole.frais', ['pourQui' => $pourQui])
        @else
        <form method="post" action="{{ AdressesEcole::accordsDonner($site, $rubrique, $mandat) }}">
            @csrf
            <input type="hidden" name="preuve" value="{{ $preuve }}">
            <label for="numero">Numéro de l’établissement</label>
            <input id="numero" type="tel" name="numero" maxlength="32" required value="{{ old('numero', $reprise ? $rubrique->affichage($reprise->payload['numero']) : null) }}" placeholder="06 000 00 00">
            <x-erreur champ="numero" viser/>
            <p class="indication">Un numéro du Congo s’écrit sans indicatif. Ne donnez aucun numéro privé.</p>
            <label for="fin">Dernier jour de publication autorisé, si votre accord est limité dans le temps</label>
            <input id="fin" name="fin" type="date" min="{{ now('Africa/Brazzaville')->toDateString() }}" value="{{ old('fin') }}">
            <x-erreur champ="fin" viser/>
            @if ($enseigne !== null)
                <p>Un numéro relevé sur l’enseigne peut rester affiché avec sa provenance. Pour signaler son retrait, contactez NTanova.</p>
            @endif
            <label><input type="checkbox" name="accord"  value="1" required> J’autorise NTanova à publier ces informations pour {{ $pourQui }}, au nom de l’établissement.</label>
            <x-erreur champ="accord" viser/>
            <button>{{ $modeDirect ? 'Enregistrer et publier' : 'Donner mon accord' }}</button>
        </form>
        @endif
    @elseif ($aConfirmer->isEmpty())
        <p><strong>{{ $rubrique === RubriquePublique::Frais ? 'Vos prix sont chez NTanova.' : 'Votre numéro est chez NTanova.' }}</strong> Pour corriger, retirez d’abord cet envoi, plus bas.</p>
    @endif
    @unless ($seulAujourdhui || ($rubrique === RubriquePublique::Frais && $historique->isEmpty() && ! $ancienne))
    @php($replie = $rubrique === RubriquePublique::Frais && ! $attente && $historique->isNotEmpty() && $historique->first()->status !== 'refuse')
    @if ($replie)<details class="vos-envois"><summary>Vos envois ({{ $historique->total() }})</summary>@else<h2>Vos envois</h2>@endif
    @forelse ($historique as $item)
        <article class="dossier">
            <x-version-accord :item="$item" :desaccord="$desaccord" ecole/>
            @if ($item->raisonPourEcole())<p>{{ $item->raisonPourEcole() }}</p>@endif
            @unless ($item->closed_at || $item->attendEcole() || $item->is($enLigne))
                <form method="post" action="{{ AdressesEcole::accordsRetirer($site, $rubrique, $item, $mandat) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    <x-ui.confirmation name="retrait" value="on">Je retire cet envoi. Il n’est pas en ligne : rien ne quitte ma page.</x-ui.confirmation>
                    <button class="secondaire">Retirer cet envoi</button>
                </form>
            @endunless
        </article>
    @empty
        <x-ui.vide>{{ $ancienne ? 'Aucun accord donné dans cet espace.' : 'Aucun accord enregistré.' }}</x-ui.vide>
    @endforelse
    {{ $historique->links() }}
    @if ($replie)</details>@endif
    @endunless
</x-mise-en-page>
