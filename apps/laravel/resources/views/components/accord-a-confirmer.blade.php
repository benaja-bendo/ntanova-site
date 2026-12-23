@props(['item', 'site', 'mandat'])
@use('App\Support\AdressesEcole')
{{-- NTanova a noté l'accord donné quand l'école n'avait pas de compte : l'école le reprend à son nom, ou le retire. --}}
<article class="dossier">
    <x-version-accord :item="$item" ecole/>
    <p>{{ $item->published_at ? 'Cette information est déjà sur votre page. Confirmez-la, ou retirez-la si elle n’est plus juste.' : 'Rien ne paraît sur votre page tant que vous n’avez pas confirmé.' }}</p>
    @if ($item->author_id === auth()->id())
        <p class="attention">Vous avez noté cet accord chez NTanova : une autre personne de l’école doit y répondre.</p>
    @else
        <form method="post" action="{{ AdressesEcole::accordsConfirmer($site, $item, $mandat) }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <button>Confirmer cet accord</button>
        </form>
    @endif
    <details class="reponse-refus">
        <summary>Retirer</summary>
        <form method="post" action="{{ AdressesEcole::accordsRetirer($site, $item->section, $item, $mandat) }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <label><input type="checkbox" name="retrait" value="1" required> Je retire cet accord{{ $item->published_at ? ' : cette information quittera la page' : '' }} (obligatoire).</label>
            <button class="secondaire">Retirer cet accord</button>
        </form>
    </details>
</article>
