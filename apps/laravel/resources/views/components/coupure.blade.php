{{-- Montré par app.js à la place du dossier, quand l'accès ne peut pas être vérifié. --}}
<template id="coupure">
    <section class="coupure" role="alert">
        <p class="marque"><x-public.marque/>NTanova</p>
        <h2>Connexion lente ou coupée</h2>
        <p>Votre page est masquée le temps de vérifier votre accès. Regardez votre connexion, puis réessayez.</p>
        <p>Gardez cet onglet ouvert pour ne pas perdre un texte commencé.</p>
        <button type="button">Réessayer</button>
    </section>
</template>
