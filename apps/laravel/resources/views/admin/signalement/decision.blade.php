@use('App\Support\Demandes\Place')
@php
    $ouvert = in_array($item->status, ['soumis', 'precision', 'examen'], true);
    $geste = old('geste');
    // Un seul choix ouvert à la fois : celui qu'on vient d'essayer, sinon celui qu'annonce l'adresse, sinon aucun.
    $choix = match (true) {
        in_array($geste, ['creer', 'ajouter'], true), $ecole !== null, request()->boolean('creer') => 'creer',
        $geste === 'rattacher', $site !== null, $chercheNom, request()->has('page') => 'rattacher',
        $geste === 'preciser' => 'preciser',
        default => null,
    };
    $choix = $errors->has('reponse') || $errors->has('raison') ? 'creer' : $choix;
@endphp
@foreach ($item->dialogue as $entree)
    <p class="echange-releve"><strong>{{ $entree['action'] === 'repondre' ? ($releve ? 'Le relais' : 'Déclarant') : 'NTanova' }}</strong> · {{ $entree['texte'] }}</p>
@endforeach

@if ($ouvert)
    <section id="decision" class="decisions-releve" aria-labelledby="titre-decision">
        <h2 id="titre-decision">Ta décision</h2>
        @if ($site)
            {{-- La fiche reconnue est comparée ; la création s'ouvre à sa place, jamais à côté. --}}
            <p class="dossier"><a href="{{ Place::garder(route('admin.signalements.examiner', [$item, 'creer' => 1])) }}#decision">Créer plutôt une nouvelle école</a></p>
        @else
        <details name="decision" class="dossier" id="creer" @if ($choix === 'creer') open @endif>
            <summary>{{ $ecole ? 'Ajouter un lieu à '.$ecole->name : 'Créer l’école' }}</summary>
            @if ($ecole)
                <p><a class="lien-compte" href="{{ Place::garder(route('admin.signalements.examiner', [$item, 'creer' => 1])) }}#decision">Créer plutôt une nouvelle école</a></p>
            @endif
            @include('admin.signalement.creer')
        </details>
        @endif
        <details name="decision" class="dossier" id="deja" @if ($choix === 'rattacher') open @endif>
            <summary>{{ $site ? 'C’est '.$site->institution->name : 'C’est une école déjà enregistrée' }}</summary>
            @if ($site)
                @include('admin.signalement.rapprocher')
                <p><a class="lien-compte" href="{{ Place::garder(route('admin.signalements.examiner', [$item, 'nom' => $item->school_name])) }}#decision">Chercher une autre école</a></p>
            @else
                @include('admin.signalement.chercher')
            @endif
        </details>
        <details name="decision" class="dossier" id="preciser" @if ($choix === 'preciser') open @endif>
            <summary>Demander une précision</summary>
            @include('admin.signalement.repondre', ['valeur' => 'preciser', 'libelle' => 'Ta question', 'bouton' => 'Envoyer la question',
                'aide' => $releve ? 'Le relais la lit mot pour mot dans son application.' : 'La personne la lit mot pour mot dans son compte.'])
        </details>
    </section>
    <section class="decisions-rares" aria-label="Autres réponses">
        <details @if ($geste === 'refuser') open @endif>
            <summary>Refuser {{ $releve ? 'ce relevé' : 'ce signalement' }}</summary>
            @include('admin.signalement.repondre', ['valeur' => 'refuser', 'libelle' => 'Motif du refus', 'bouton' => 'Refuser',
                'aide' => ($releve ? 'Le relais' : 'La personne').' lira ce motif. Ce refus ne se reprend pas.'])
        </details>
        <details @if ($geste === 'examen') open @endif>
            <summary>Signaler un transfert à examiner</summary>
            @include('admin.signalement.repondre', ['valeur' => 'examen', 'libelle' => 'Ton explication', 'bouton' => 'Signaler un transfert à examiner',
                'aide' => 'Rare : l’école a peut-être déménagé ou changé de main. '.($releve ? 'Le relevé' : 'Le signalement').' reste à examiner.'])
        </details>
    </section>
@endif
