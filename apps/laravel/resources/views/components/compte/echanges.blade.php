{{-- Les échanges entre NTanova et l'école sur une proposition, dans l'ordre, commun à toutes les rubriques. Le texte est
     échappé et garde ses retours à la ligne ; aucun nom de personne, seulement « NTanova » ou « Votre école ». --}}
@props(['messages'])
<ol {{ $attributes->merge(['class' => 'espace-echanges']) }}>
    @foreach ($messages as $m)
        <li class="espace-message espace-message-{{ $m->auteur === 'ntanova' ? 'ntanova' : 'ecole' }}">
            <p class="espace-message-qui"><strong>{{ $m->qui() }}</strong> · {{ $m->moment() }}</p>
            <p class="espace-message-texte">{{ $m->texte }}</p>
        </li>
    @endforeach
</ol>
