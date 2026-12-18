<?php

declare(strict_types=1);

namespace App\Routing;

/**
 * Les portes vers NTanova (porte, lienWhatsApp et avecMessage dans src/modele) : Contact mène toujours à /contact/ ;
 * l'annuaire suit le réglage des formulaires et se replie sur WhatsApp quand ils sont fermés, ou rien sans numéro.
 */
final readonly class PortesVersNtanova
{
    public function __construct(
        private string $numeroWhatsApp,
        private bool $formulairesOuverts,
    ) {}

    /** Le lien WhatsApp, au format international (8 à 15 chiffres) ; rien si le numéro manque ou est mal formé. */
    public function whatsApp(string $message = 'Bonjour NTanova, '): ?string
    {
        $chiffres = preg_replace('/[\s.+()-]/', '', $this->numeroWhatsApp) ?? '';
        if (preg_match('/^[1-9]\d{7,14}$/', $chiffres) !== 1) {
            return null;
        }

        return 'https://wa.me/'.$chiffres.'?text='.rawurlencode($message);
    }

    public function contact(string $depuis): string
    {
        return PagesAstro::contact($depuis);
    }

    /**
     * Le formulaire où mène une porte (porte et adresseDArrivee, src/modele/liens-demandes.ts) : Contact toujours, l'annuaire
     * (une école manque, une erreur) seulement quand les formulaires sont ouverts.
     */
    public function arrivee(string $vers, string $depuis): ?string
    {
        if ($vers === 'contact') {
            return PagesAstro::contact($depuis);
        }

        return $this->formulairesOuverts ? PagesAstro::contribuer($vers, $depuis) : null;
    }

    /** Une école manque, une erreur : le formulaire s'il est ouvert, sinon la porte de repli (WhatsApp, une page), ou rien. */
    public function annuaire(string $type, string $depuis, ?string $sinon): ?string
    {
        return $this->arrivee($type, $depuis) ?? $sinon;
    }
}
