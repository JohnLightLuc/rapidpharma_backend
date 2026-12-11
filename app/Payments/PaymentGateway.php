<?php

namespace App\Payments;

use App\Models\Payment;

/** Prestataire de mobile money. Le contrat suit celui de Jeko : une demande par tentative, puis une confirmation signée. */
interface PaymentGateway
{
    /**
     * Crée la demande de paiement. `payment->ref` sert de référence unique chez le prestataire.
     *
     * @return array{id: string, url: string} identifiant chez le prestataire, et page à ouvrir par le patient
     */
    public function start(Payment $payment): array;

    /**
     * État actuel de la demande.
     *
     * @return array{status: 'pending'|'success'|'error', reason: ?string, amount_cents: int, phone: ?string} `reason` : FAILED ou EXPIRED
     */
    public function find(Payment $payment): array;
}
