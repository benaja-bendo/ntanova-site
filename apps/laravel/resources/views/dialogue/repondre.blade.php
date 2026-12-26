@use('App\Models\SchoolEnquiry')
@use('App\Support\AdressesEcole')
@use('App\Support\RetourQuestion')
{{-- La réponse sous la question, puis la page à corriger ; clore et signaler restent à part. --}}
@if ($message->abuse_reported_at)
    <p class="indication">Vous avez signalé cet échange à NTanova le {{ $jour($message->abuse_reported_at) }}. Il est terminé.</p>
@elseif ($message->closed_at)
    <p class="indication">Échange terminé le {{ $jour($message->closed_at) }}.</p>
@elseif ($message->peutRepondreEcole())
    <form method="post" action="{{ AdressesEcole::questionRepondre($mandat, $message) }}" autocomplete="off" class="repondre-fil">
        @csrf
        <label for="reponse">Votre réponse</label>
        <textarea id="reponse" name="reponse" rows="4" required maxlength="1200" aria-describedby="aide-reponse erreur-reponse"
            @isset($erreur) aria-invalid="true" autofocus @endisset>{{ $reponse ?? '' }}</textarea>
        <div id="erreur-reponse">
            @isset($erreur)
                <p class="erreur" role="alert">{{ $erreur }}</p>
            @endisset
        </div>
        <button type="submit">Envoyer la réponse</button>
        <p id="aide-reponse" class="indication">La personne la lira dans son compte. Une fois envoyée, elle ne se modifie plus.</p>
    </form>
@elseif ($message->nombreSuivis() >= SchoolEnquiry::MAX_SUIVIS)
    <p class="indication">Cet échange a atteint sa longueur maximale.</p>
@else
    <p class="indication">Vous avez répondu. Si la personne écrit de nouveau, sa question reviendra en haut de votre liste.</p>
@endif

@if ($liensMaPage !== [])
    <section class="corriger-page" aria-labelledby="titre-corriger">
        <h2 id="titre-corriger">La réponse manque sur votre page&nbsp;?</h2>
        <p>Ajoutez-la aussi pour les prochaines familles.@if ($message->peutRepondreEcole()) Envoyez d’abord votre réponse.@endif</p>
        @foreach ($liensMaPage as $lien)
            <p><x-ui.bouton href="{{ RetourQuestion::garder($lien['url'], $message) }}" second>{{ $lien['libelle'] === 'Ma page' ? 'Ouvrir' : 'Corriger' }} « {{ $lien['libelle'] }} »</x-ui.bouton></p>
        @endforeach
    </section>
@endif
@if (! empty($retourPage['url']))
    <p><a class="lien-compte" href="{{ $retourPage['url'] }}">{{ $retourPage['libelle_lien'] }}</a></p>
@endif

@if (! $message->estClos())
    <details>
        <summary>Terminer ou signaler cet échange</summary>
        <form method="post" action="{{ AdressesEcole::questionClore($mandat, $message) }}">
            @csrf
            <p>Personne ne pourra plus y écrire. Il reste lisible des deux côtés.</p>
            <x-ui.bouton second>Terminer l’échange</x-ui.bouton>
        </form>
        <form method="post" action="{{ AdressesEcole::questionSignaler($mandat, $message) }}" class="reponse-refus">
            @csrf
            <label for="motif-abus">Message insultant ou abusif&nbsp;: dites pourquoi (obligatoire)</label>
            <textarea id="motif-abus" name="motif" rows="3" minlength="3" maxlength="240" required></textarea>
            <p class="indication">NTanova lira l’échange, et il se termine tout de suite.</p>
            <button type="submit" value="retirer">Signaler et terminer</button>
        </form>
    </details>
@endif
