@use('App\Actions\Messages\Formulaire')
<details @if($revision==$message->current_revision) open @endif>
    <summary>Version {{ $revision }} @if($version['late'] ?? false) · Reçue en retard @endif</summary>
    <dl>
        @foreach($version['content'] as $champ=>$valeur)
            @if(filled($valeur) && (is_scalar($valeur) || is_array($valeur)))
                <dt><strong>{{ Formulaire::LIBELLES[$champ] ?? $champ }}</strong></dt>
                <dd class="whitespace-pre-wrap wrap-anywhere">{{ is_array($valeur) ? implode(', ',array_filter($valeur,'is_scalar')) : (is_bool($valeur) ? ($valeur?'Oui':'Non') : $valeur) }}</dd>
            @endif
        @endforeach
    </dl>
</details>
