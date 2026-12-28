@props(['demarche'])
{{-- Une démarche du compte : son objet, son état, puis la suite. --}}
<li>
    <a class="lien-compte" href="{{ $demarche['lien'] }}">{{ $demarche['type'] }} · {{ $demarche['objet'] }}</a><br>
    <strong>{{ $demarche['etat'] }}</strong> · {{ $demarche['instant']?->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}<br>
    {{ $demarche['suite'] }}
</li>
