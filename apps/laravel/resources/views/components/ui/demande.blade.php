@props(['demande', 'alerte' => null, 'champs' => null, 'suite' => null, 'rouge' => true])
{{--
    Une demande, dans le même ordre partout : ce que c'est, son état, l'école, avant et après, depuis quand, d'où ça vient,
    puis un seul bouton principal, ou qui doit agir. Tout arrive prêt : ce fichier ne lit rien en base et ne décide d'aucun droit.
    « alerte » passe avant la comparaison, « suite » après elle, « champs » dans le formulaire du bouton principal. « rouge » : faux quand la page montre déjà son seul rouge.
--}}
@php($geste = $demande->principal)
<article {{ $attributes->class(['dossier', 'demande']) }} id="demande-{{ $demande->id }}" aria-labelledby="titre-{{ $demande->id }}">
    <div class="demande-titre">
        <h3 id="titre-{{ $demande->id }}">{{ $demande->titre }}</h3>
        <x-ui.etat :ton="$rouge ? $demande->pastille : str_replace('urgent', 'attente', $demande->pastille)">{{ $demande->etat }}</x-ui.etat>
        @if ($demande->urgence)<x-ui.etat :ton="$rouge ? 'urgent' : 'attente'">{{ $demande->urgence }}</x-ui.etat>@endif
    </div>
    @if ($demande->ecole)<p><strong>{{ $demande->ecole }}</strong>@if ($demande->lieu)<br>{{ $demande->lieu }}@endif</p>@endif
    @if ($demande->detail)<p>{{ $demande->detail }}</p>@endif
    {{ $alerte }}
    @if ($demande->comparaison && $demande->ouverte)
        <x-comparaison :comparaison="$demande->comparaison"/>
    @elseif ($demande->comparaison)
        <details>
            <summary>Lire cette demande en entier</summary>
            <x-comparaison :comparaison="$demande->comparaison"/>
        </details>
    @endif
    {{ $suite }}
    <p class="indication">{{ implode(' · ', array_filter([$demande->depuis, $demande->reponse, $demande->origine])) }}</p>
    @if ($demande->prive)<p class="indication">Gardé en privé : {{ $demande->prive }}</p>@endif
    @if ($geste?->lien)
        @if ($geste->annonce)<p>{{ $geste->annonce }}</p>@endif
        <p data-principal><x-ui.bouton :href="$geste->adresse">{{ $geste->libelle }}</x-ui.bouton></p>
    @elseif ($geste)
        {{-- Au téléphone, le bouton qui publie tient au-dessus de la barre : ce qui se lit reste dans la demande. --}}
        @if ($geste->ancre)
            @if ($geste->annonce)<p>{{ $geste->annonce }}</p>@endif
            {{ $champs }}
        @endif
        <form method="post" action="{{ $geste->adresse }}" autocomplete="off" data-principal @if ($geste->ancre) id="{{ $geste->ancre }}" @if ($attente = \App\Http\Middleware\RetourATraiter::attente(request())) data-attente="{{ $attente }}" @endif @endif>
            @csrf
            @foreach ($geste->champs as $nom => $valeur)
                <input type="hidden" name="{{ $nom }}" value="{{ $valeur }}">
            @endforeach
            @unless ($geste->ancre)
                @if ($geste->annonce)<p>{{ $geste->annonce }}</p>@endif
                {{ $champs }}
            @endunless
            <x-ui.bouton :value="$geste->retrait ? 'retirer' : null">{{ $geste->libelle }}</x-ui.bouton>
            @if ($geste->ensuite)<p class="indication">{{ $geste->ensuite }}</p>@endif
        </form>
    @elseif ($demande->attend)
        <p data-attend><strong>{{ $demande->attend }}</strong></p>
    @endif
    {{ $slot }}
</article>
