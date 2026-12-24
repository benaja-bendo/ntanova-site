@use('App\Actions\Messages\Formulaire')
<details @if($revision==$message->current_revision) open @endif>
    <summary>Version {{ $revision }} @if($version['late'] ?? false) · Reçue en retard @endif</summary>
    <dl>
        @foreach($version['content'] as $champ=>$valeur)
            @if(filled($valeur) && (is_scalar($valeur) || is_array($valeur)))
                <dt><strong>{{ Formulaire::LIBELLES[$champ] ?? $champ }}</strong></dt>
                <dd class="whitespace-pre-wrap wrap-anywhere">{{ Formulaire::lisible($champ, $valeur) }}</dd>
            @endif
        @endforeach
    </dl>
</details>
