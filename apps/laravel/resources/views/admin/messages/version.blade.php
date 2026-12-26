@use('App\Actions\Messages\MotsDesMessages')
{{-- Le texte d'abord, l'endroit d'où il vient en dernier. L'école trouvée est déjà nommée au-dessus. --}}
@php($ordre = ['aRetirer', 'information', 'correction', 'message', 'precision', 'nomEcole', 'ville', 'repere'])
<dl class="qui-ou">
    @foreach (collect($version['content'])->except(isset($site) ? ['fiche'] : [])->sortBy(fn ($valeur, string $champ): int => ($rang = array_search($champ, $ordre, true)) === false ? 90 + (int) ($champ === 'origine') : $rang) as $champ => $valeur)
        @if (filled($valeur) && (is_scalar($valeur) || is_array($valeur)))
            <div><dt>{{ MotsDesMessages::libelle($champ) }}</dt><dd class="whitespace-pre-wrap">{{ MotsDesMessages::lisible($champ, $valeur) }}</dd></div>
        @endif
    @endforeach
</dl>
