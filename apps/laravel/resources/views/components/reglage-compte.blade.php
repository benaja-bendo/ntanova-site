@props(['titre', 'valeur' => null, 'action' => 'Modifier', 'icone' => null, 'ouvert' => false])
{{-- Le libellé et la valeur restent visibles pendant la modification, même sans script. --}}
<details {{ $attributes->class('co-reglage') }} @if ($ouvert) open @endif>
    <summary>
        @if (isset($avatar))
            {{ $avatar }}
        @else
            <span class="co-picto"><x-public.icone :nom="$icone"/></span>
        @endif
        <span class="co-valeur">
            <strong>{{ $titre }}</strong>
            @if ($valeur)<span>{{ $valeur }}</span>@endif
        </span>
        <span class="co-action"><span>{{ $action }}</span><span>Replier</span><x-public.icone nom="chevron"/></span>
    </summary>
    <div class="co-formulaire">{{ $slot }}</div>
</details>
