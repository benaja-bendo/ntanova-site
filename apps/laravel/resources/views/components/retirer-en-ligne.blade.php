@props(['action', 'champ', 'valeur', 'ceci'])
<form method="post" action="{{ $action }}">
    @csrf
    <input type="hidden" name="{{ $champ }}" value="{{ $valeur }}">
    <x-ui.confirmation name="retrait" value="on">Je retire {{ $ceci }}. Ma page, elle, reste en ligne.</x-ui.confirmation>
    <button class="secondaire">Retirer {{ $ceci }}</button>
</form>
