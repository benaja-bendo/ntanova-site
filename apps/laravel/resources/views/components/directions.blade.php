@use('App\Support\Demandes\Place')
@props(['ecole','portees','titre'=>null])
@foreach ($portees as $p)
    <article class="dossier">
        <h3>{{ $p['site']?->nomEtVille(collect($portees)->pluck('site')) ?? 'Direction générale' }}</h3>
        @if ($p['sortant'])
            <p>Titulaire · {{ $p['sortant']->user->name }} @if($p['sortant']->status->value === 'suspendu') (mandat suspendu) @endif</p>
            @if ($p['sortant']->ends_at)
                <p>Fin du mandat le {{ $p['sortant']->ends_at->copy()->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}.</p>
            @endif
        @elseif ($p['vacance'])
            <x-ui.message>Direction vacante. Aucun autre rôle ne prend automatiquement sa place.</x-ui.message>
        @else
            <p>Aucune direction désignée sur ce périmètre.</p>
        @endif
        @if ($p['suivant'])
            <p>{{ $p['suivant']->user->name }} prendra ses fonctions le {{ $p['suivant']->starts_at->copy()->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}.</p>
        @elseif ($p['attente'])
            <p>Une invitation de direction attend une réponse.</p>
        @endif
        @switch ($p['mode'])
            @case('gele') <x-ui.message>Nomination gelée. Un dossier de désaccord est ouvert.</x-ui.message> @break
            @case('confirmation') <p>Un promoteur doit encore confirmer sa fonction.</p> @break
            @case('collectif') <p>NTanova doit vérifier l’accord des promoteurs.</p> @break
            @case('public') <p>NTanova doit vérifier la décision de l’autorité publique.</p> @break
            @case('promoteur') <p>La désignation revient au promoteur vérifié.</p> @break
            @default <p>Sans promoteur vérifié, NTanova examine la nomination.</p>
        @endswitch
        @if ($p['peutNommer'])
            <details>
                <summary>{{ $p['sortant'] ? 'Préparer la passation' : 'Nommer la direction' }}</summary>
                <form method="post" action="{{ $titre ? route('promoteur.nommer',$titre) : Place::garder(route('admin.gouvernance.nommer', $ecole)) }}">
                    @csrf
                    <input type="hidden" name="site" value="{{ $p['site']?->id }}">
                    <input type="hidden" name="sortant" value="{{ $p['sortant']?->id }}">
                    <label>Adresse de la personne <input name="email" type="email" maxlength="254" required></label>
                    <label>Date d’effet, heure de Brazzaville <input name="effet" type="datetime-local"></label>
                    <p class="indication">Sans date, la passation a lieu à l’acceptation. Avec une date, le mandat sortant prendra fin à cette heure même si la personne désignée n’a pas encore accepté.</p>
                    <x-verification-direction :promoteur="(bool)$titre" :mode="$p['mode']"/>
                    <button>Inviter la personne désignée</button>
                </form>
            </details>
        @endif
        @if ($p['mode'] !== 'gele')
            <details>
                <summary>Signaler un désaccord</summary>
                <form method="post" action="{{ $titre ? route('promoteur.ouvrir',$titre) : Place::garder(route('admin.gouvernance.ouvrir', $ecole)) }}">
                    @csrf
                    <input type="hidden" name="site" value="{{ $p['site']?->id }}">
                    <p>Les nominations à venir seront annulées. La direction en poste conserve ses fonctions.</p>
                    <label>Motif du désaccord <textarea name="motif" minlength="3" maxlength="500" required></textarea></label>
                    <button class="secondaire">Geler la nomination et ouvrir un dossier</button>
                </form>
            </details>
        @endif
    </article>
@endforeach
