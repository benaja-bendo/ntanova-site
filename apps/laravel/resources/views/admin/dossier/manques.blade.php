{{-- Quatre renseignements que les familles cherchent d'abord : la même règle que les listes d'écoles. --}}
@if ($manques)
    <section data-bloc="manques" aria-labelledby="titre-manques">
        <h2 id="titre-manques">Ce qui manque aux familles</h2>
        @if ($blocage)<p>Rien ne s’ajoute tant que ce point n’est pas réglé.</p>@endif
        <ul class="dossier manques-dossier">
            @foreach ($manques as $cle => $manque)
                <li data-manque="{{ $cle }}">
                    <span><strong>{{ $manque['titre'] }}</strong>@if ($manque['accord'])<br><span class="indication">Avec l’accord de l’école</span>@endif</span>
                    @if ($manque['attente'])<x-ui.etat>{{ $manque['attente'] }}</x-ui.etat>@endif
                    {{-- Le premier manque a déjà le bouton plein, plus haut. --}}
                    @if ($manque['adresse'] && ($ensuite['geste'] ?? null)?->adresse !== $manque['adresse'] && $etat['enLigne'])<a href="{{ $manque['adresse'] }}">{{ $manque['bouton'] }}</a>@endif
                </li>
            @endforeach
        </ul>
    </section>
@endif
