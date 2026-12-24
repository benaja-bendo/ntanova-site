@props(['second' => false])
{{-- Un seul bouton plein par bloc ; les autres sont « second ». Avec une adresse, c'est un lien. --}}
@if ($attributes->has('href'))
    <a {{ $attributes->class([$second ? 'action-secondaire' : 'action']) }}>{{ $slot }}</a>
@else
    <button {{ $attributes->class(['secondaire' => $second])->merge(['type' => 'submit']) }}>{{ $slot }}</button>
@endif
