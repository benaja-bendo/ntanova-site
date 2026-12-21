@use(App\Actions\Messages\Formulaire)
@php
    $telephone = Formulaire::telephone((string) config('contributions.whatsapp'));
    $courriel = filter_var(config('contributions.courriel'), FILTER_VALIDATE_EMAIL);
    $sujet = 'Bonjour NTanova'.($fiche ? ', au sujet de la fiche nº '.$fiche['numero'] : '');
@endphp
@if($telephone || $courriel)
    <section class="panneau">
        <h2>{{ $ouvertes ? 'Autres moyens de contact' : 'Nous joindre' }}</h2>
        @if($telephone)
            <p><a class="lien-icone" href="https://wa.me/{{ $telephone }}?text={{ rawurlencode($sujet) }}" rel="noreferrer">Ouvrir WhatsApp</a></p>
        @endif
        @if($courriel)
            <p><a class="lien-icone" href="mailto:{{ $courriel }}?subject={{ rawurlencode($sujet) }}">{{ $courriel }}</a></p>
        @endif
        <p class="note">Vous choisissez ce que vous écrivez dans l’autre application. Le texte du formulaire ne l’accompagne pas.</p>
    </section>
@endif
