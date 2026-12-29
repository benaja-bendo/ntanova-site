{{-- Ce qui attend une décision, et rien d'autre : la demande ouverte est la même qu'à l'accueil, avec les mêmes gestes. --}}
@php($enErreur = $errors->any())
<section id="decision" aria-labelledby="titre-decision">
    <h2 id="titre-decision" tabindex="-1" @if (request()->hasAny(['demande', 'suite']) && ! $enErreur && ! session('zones')) autofocus @endif>Ce qui attend ta décision
        @if ($lignes->total())<x-ui.etat>{{ $lignes->total() }}</x-ui.etat>@endif</h2>
    @if ($dejaTraitee)
        <x-ui.message role="status">Cette demande n’attend plus ta décision : elle est déjà traitée, ou elle attend l’école.</x-ui.message>
    @endif
    @if ($ouverte)
        <div class="demande-ouverte" data-ouverte="{{ $ouverte->cle }}" data-demande="{{ $ouverte->cle }}">
            @include($demande['vue'], $demande['donnees'] + ['rouge' => ! $enErreur])
        </div>
        @if ($lignes->reject(fn ($ligne) => $ligne->cle === $ouverte->cle)->isNotEmpty())
            <h3>Ensuite</h3>
            <ol class="liste-demandes" aria-label="Autres demandes de cette école">
                @foreach ($lignes as $ligne)
                    @continue($ligne->cle === $ouverte->cle)
                    <x-ui.ligne-demande :ligne="$ligne" :adresse="$choisir($ligne->cle)" dossier/>
                @endforeach
            </ol>
            {{ $lignes->links() }}
        @endif
    @else
        <x-ui.bloc data-ensuite>
            <p><strong>Rien n’attend ta décision ici.</strong></p>
            @if ($ensuite['phrase'])<p>{{ $ensuite['phrase'] }}</p>@endif
            @if ($ensuite['reprendre'])
                @include('admin.dossier.visibilite', ['mode' => 'reprendre', 'second' => false])
            @elseif ($ensuite['geste'])
                <p data-principal><x-ui.bouton :href="$ensuite['geste']->adresse">{{ $ensuite['geste']->libelle }}</x-ui.bouton></p>
            @elseif ($ensuite['attend'])
                <p data-attend><strong>{{ $ensuite['attend'] }}</strong></p>
            @endif
        </x-ui.bloc>
    @endif
    @if ($blocage && $ouverte && ! $gardees)
        <x-ui.message>{{ $blocage['motif'] }} @if ($blocage['lien'])<a href="{{ $blocage['lien']->adresse }}">{{ $blocage['lien']->libelle }}</a>@endif</x-ui.message>
    @endif
</section>

@include('admin.a-traiter.en-attente', ['dossier' => true, 'lien' => $ici->sur(...)])

@if ($chezEcole['reponses'] || $chezEcole['attente'])
    <section data-chez-ecole aria-labelledby="titre-chez-ecole">
        @if ($chezEcole['reponses'])
            <h2 id="titre-chez-ecole">L’école t’a répondu</h2>
            @foreach ($chezEcole['reponses'] as $reponse)
                <article class="dossier">
                    <h3>{{ $reponse['changement'] }}</h3>
                    <p><x-ui.etat>{{ $reponse['etat'] }}</x-ui.etat></p>
                    @if ($reponse['retire'])<p>{{ $reponse['retire'] }}</p>@endif
                    @if ($reponse['raison'])<p data-texte-envoye>Sa raison : « {{ $reponse['raison'] }} »</p>@endif
                    <p class="indication">{{ $reponse['quand'] }}. {{ $reponse['effet'] }}.</p>
                    @if ($reponse['suite'])
                        <p>Corrige, puis prépare la page de nouveau.</p>
                        <p class="ma-page-barre"><x-ui.bouton href="{{ $ici->sur($reponse['suite']) }}" :second="$repriseSeconde">Préparer la page de nouveau</x-ui.bouton></p>
                    @endif
                </article>
            @endforeach
        @endif
        @if ($chezEcole['attente'])
            <h2 @unless ($chezEcole['reponses']) id="titre-chez-ecole" @endunless>Ce que l’école doit faire</h2>
            @foreach ($chezEcole['attente'] as $attente)
                <article class="dossier">
                    <h3>@if ($attente['adresse'])<a href="{{ $ici->sur($attente['adresse']) }}">{{ $attente['titre'] }}</a>@else{{ $attente['titre'] }}@endif</h3>
                    <p><x-ui.etat>{{ $attente['etat'] }}</x-ui.etat></p>
                    @if ($attente['question'])<p data-texte-envoye>Ta question : « {{ $attente['question'] }} »</p>@endif
                    <p>{{ $attente['phrase'] }}</p>
                    <p class="indication">{{ $attente['quand'] }}</p>
                </article>
            @endforeach
        @endif
    </section>
@endif

@if (isset($interventions) && $interventions->isNotEmpty())
    <section class="mt-4" aria-labelledby="titre-interventions">
        <h2 id="titre-interventions">Interventions NTanova récentes</h2>
        <div class="dossier">
            <div class="admin-synthese-groupe">
                @foreach ($interventions as $intervention)
                    <div class="admin-synthese-ligne">
                        <strong>
                            {{ $intervention->admin?->name ?? 'Administrateur' }}
                            · <x-ui.etat :ton="$intervention->estSupport() ? 'attente' : 'publie'">{{ $intervention->estSupport() ? 'Support' : 'Gestion' }}</x-ui.etat>
                            @if ($intervention->estActive())<x-ui.etat ton="publie">En cours</x-ui.etat>@endif
                        </strong>
                        <span>
                            {{ $intervention->started_at?->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}
                            @if (filled($intervention->reason)) · « {{ $intervention->reason }} »@endif
                        </span>
                    </div>
                @endforeach
            </div>
        </div>
    </section>
@endif
