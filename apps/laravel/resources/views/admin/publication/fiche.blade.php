<dl class="faits-releve">
    @foreach ($fiche as $champ => $texte)
        <div><dt>{{ $champ }}</dt><dd>@if ($texte === null)<span class="indication">Non renseigné</span>@else{{ $texte }}@endif</dd></div>
    @endforeach
</dl>
@if ($formationsAConfirmer)
    <p><a class="lien-compte" href="{{ route('admin.formations.site', $site) }}">Formations vues, à confirmer avec l’école</a></p>
@endif
