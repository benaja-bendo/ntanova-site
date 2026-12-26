@props(['demande', 'alerte' => null, 'champs' => null, 'suite' => null, 'rouge' => true, 'question' => null])
{{--
    Une demande, dans le même ordre partout : ce que c'est, son état, l'école, avant et après, depuis quand, d'où ça vient,
    puis un seul bouton principal, ou qui doit agir. Tout arrive prêt : ce fichier ne lit rien en base et ne décide d'aucun droit.
    « alerte » passe avant la comparaison, « suite » après elle, « champs » dans le formulaire du bouton principal. « rouge » : faux quand la page montre déjà son seul rouge.
    « question » : NTanova attend une réponse de l'école ; la question et le champ passent devant, la demande se relit dessous.
--}}
<article {{ $attributes->class(['dossier', 'demande']) }} id="demande-{{ $demande->id }}" aria-labelledby="titre-{{ $demande->id }}">
    <div class="demande-titre">
        <h3 id="titre-{{ $demande->id }}">{{ $demande->titre }}</h3>
        <x-ui.etat :ton="$rouge ? $demande->pastille : str_replace('urgent', 'attente', $demande->pastille)">{{ $demande->etat }}</x-ui.etat>
        @if ($demande->urgence)<x-ui.etat :ton="$rouge ? 'urgent' : 'attente'">{{ $demande->urgence }}</x-ui.etat>@endif
    </div>
    @if ($question !== null)
        <p class="geste-motif question-ntanova"><strong>Précision demandée</strong><br>{{ $question }}</p>
        <x-ui.geste :demande="$demande" :champs="$champs"/>
        <h4>Votre demande</h4>
    @endif
    @if ($demande->ecole)<p><strong>{{ $demande->ecole }}</strong>@if ($demande->lieu)<br>{{ $demande->lieu }}@endif</p>@endif
    @if ($demande->detail)<p class="comparaison-texte">{{ $demande->detail }}</p>@endif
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
    @if ($question === null)<x-ui.geste :demande="$demande" :champs="$champs"/>@endif
    {{ $slot }}
</article>
