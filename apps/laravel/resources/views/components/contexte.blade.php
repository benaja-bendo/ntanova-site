@props(['mandat', 'nom' => true, 'site' => null])
{{-- Qui agit, et sur quel lieu : « site » se dit partout où un geste ne touche que lui. --}}
<p class="contexte">@if($nom){{ $mandat->institution->name }} · @endif<strong>{{ $mandat->libelle() }}</strong> · {{ $site?->nomEtVille() ?? $mandat->campus?->displayName() ?? 'Tout l’établissement' }}</p>
@if ($site && $question = \App\Support\RetourQuestion::adresse(request(), $mandat, $site))<p><a class="lien-compte" href="{{ $question }}">Revenir à la question</a></p>@endif
<x-changer-ecole :ecole="$mandat->institution"/>
