@use('App\Support\Demandes\Place')
@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Models\ProgramProposal')
@use('App\Support\Enseignement')
@php
    $initial = request()->isMethod('get') && ! $reprise;
    // Venue de « À traiter » ou d'un dossier, la personne garde ce retour en haut ; la liste des formations reste à portée.
    $formations = 'Formations et groupes de cours';
    $haut = $mandat ? ['adresse' => $retour, 'libelle' => $formations] : Place::retour($retour, $formations);
    $titre = $manque ? 'Préparer une question' : ProgramProposal::OPERATIONS[$operation];
    $modeDirect = $mandat !== null && $site->peutPublierDirectement($mandat->estIntervention());
@endphp
<x-mise-en-page :mandat="$mandat" :titre="$titre" :ecole="$mandat ? $site->institution : null" :retour="$haut">
    @if ($mandat)<x-contexte :mandat="$mandat" :site="$site"/>@endif
    @unless ($haut)<a class="lien-compte" href="{{ $retour }}">{{ $formations }}</a>@endunless
    @unless ($mandat)<p class="contexte"><strong>{{ $site->institution->name }}</strong> · @include('formations.lieu')</p>@endunless
    @if ($formation)
        <p><strong>{{ $formation->title }}</strong>@if ($session) · {{ $session['title'] }}@endif</p>
    @endif
    @if ($reprise)<x-reprise :le="$reprise->decided_at" :motif="collect($reprise->dialogue)->where('geste', 'refuser')->last()['texte'] ?? ''"/>@endif
    @if ($demande)
        <p>Réponse recueillie le {{ Enseignement::date($demande->evidence['recu']) }}</p>
        <p>{{ $demande->evidence['reponse'] }}</p>
    @endif
    <x-avant-envoi :desaccord="$mandat && DesaccordOuvert::sur($site)"/>
    @if ($apercu)
        <x-ui.bloc>
            <h2 class="mt-0">{{ $mandat ? 'Vérifiez votre demande' : 'Vérifie ta proposition' }}</h2>
            @php
                // Un groupe se relit seul, sans les autres groupes de la formation.
                $trouver = fn (?array $offre): ?array => collect($offre['sessions'] ?? [])->firstWhere('code', $contexte['groupe']);
                $vise = str_ends_with($operation, '_groupe') ? ['groupe' => ['formation' => $formation->title, 'avant' => $trouver($apercu['contenu']['avant']),
                    'apres' => $operation === 'ajouter_groupe' ? collect($apercu['contenu']['apres']['sessions'])->last() : $trouver($apercu['contenu']['apres'])]] : [];
            @endphp
            @include('formations.resume',['contenu'=>$vise + $apercu['contenu']])
            <p>{{ match (true) {
                $modeDirect => 'Cette modification sera publiée immédiatement sur la page publique.',
                (bool) $mandat => 'NTanova vérifiera cette demande. Elle ne modifie pas encore la page publique.',
                default => 'NTanova relira cette proposition. Elle ne modifie pas encore la page publique.',
            } }}</p>
            <form method="post" action="{{ $action }}">
                @csrf
                <input type="hidden" name="preuve" value="{{ $apercu['preuve'] }}">
                <x-ui.confirmation name="accord">
                    {{ $mandat ? 'Je confirme ces renseignements pour cette page.' : 'L’établissement a autorisé cette modification de sa page.' }}
                </x-ui.confirmation>
                <button name="geste" value="envoyer">{{ $modeDirect ? 'Enregistrer et publier' : ($mandat ? 'Envoyer pour vérification' : 'Envoyer en relecture') }}</button>
            </form>
        </x-ui.bloc>
        {{-- Relire d'abord : le formulaire attend, replié, avec tout ce qui a été écrit. --}}
        <details>
            <summary>Modifier ma saisie</summary>
    @endif
    <form class="dossier" id="modifier" method="post" action="{{ $action }}" autocomplete="off">
        @csrf
        <input type="hidden" name="preuve" value="{{ $preuve }}">
        @if ($manque)
            <p><strong>{{ ProgramProposal::OPERATIONS[$operation] }}</strong></p>
            <label for="origine">D’où vient la demande ?</label>
            <select id="origine" name="origine" required>
                <option value="">Choisir l’origine</option>
                @foreach (['relecture'=>'Relecture de la fiche','ecole'=>'Établissement','signalement'=>'Signalement'] as $cle=>$libelle)
                    <option value="{{ $cle }}" @selected(($saisie['origine'] ?? null) === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="origine" viser/>
            <label for="manque">Quel renseignement manque ?</label>
            <select id="manque" name="manque" required>
                <option value="">Choisir un renseignement</option>
                @foreach (ProgramProposal::MANQUES as $cle=>$libelle)
                    <option value="{{ $cle }}" @selected(($saisie['manque'] ?? null) === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="manque" viser/>
            <label for="question">Question à poser à l’établissement</label>
            <textarea id="question" name="question" required rows="3" maxlength="400" placeholder="Quels jours et à quelles heures ont lieu les cours du soir ?">{{ $saisie['question'] ?? '' }}</textarea>
            <x-erreur champ="question" viser/>
            <label for="suivi">Quand reprendre contact ?</label>
            <input id="suivi" type="date" name="suivi" required min="{{ $jour }}" value="{{ $saisie['suivi'] ?? $jour }}">
            <x-erreur champ="suivi" viser/>
            <p class="indication">Tu assures le suivi. Aucune question ne sera envoyée automatiquement.</p>
            <button name="geste" value="demander">Enregistrer la question</button>
        @else
            @if (in_array($operation,['creer','corriger'],true))
                @include('formations.champs-formation')
            @elseif (in_array($operation,['ajouter_groupe','modifier_groupe'],true))
                @include('formations.champs-groupe')
            @else
                <x-ui.message>{{ $operation === 'retirer' ? 'Si le retrait est publié, la formation, ses groupes et ses tarifs disparaîtront de cette page.' : 'Si le retrait est publié, ce groupe ne sera plus proposé. La formation restera visible.' }}</x-ui.message>
                <label for="motif">Pourquoi demander ce retrait ?</label>
                <textarea id="motif" name="motif" rows="3" required maxlength="400">{{ $saisie['motif'] ?? '' }}</textarea>
                <x-erreur champ="motif" viser/>
                <p class="indication">Ce motif ne sera pas publié.</p>
            @endif
            {{-- L'école parle d'aujourd'hui : ces dates sont déjà bonnes, elles restent à portée. --}}
            @if ($mandat)<details @if ($errors->hasAny(['date', 'revoir']) || filled($saisie['revoir'] ?? null)) open @endif><summary>Date du renseignement et prochaine vérification</summary>@endif
            @if ($demande)
                <input type="hidden" name="date" value="{{ $demande->evidence['recu'] }}">
            @else
                <label for="date">Date du renseignement</label>
                <input id="date" name="date" type="date" max="{{ $jour }}" value="{{ $saisie['date'] ?? $jour }}" required>
            @endif
            <x-erreur champ="date" viser/>
            @unless (in_array($operation,['retirer','retirer_groupe'],true))
                <label for="revoir">Prochaine vérification, si prévue</label>
                <input id="revoir" name="revoir" type="date" value="{{ $saisie['revoir'] ?? '' }}">
                <x-erreur champ="revoir" viser/>
            @endunless
            @if ($mandat)</details>@endif
            <button name="geste" value="apercu">{{ $mandat ? 'Voir le résumé' : 'Vérifier avant l’envoi' }}</button>
        @endif
    </form>
    @if ($apercu)</details>@endif
</x-mise-en-page>
